<?php

namespace App\Services\Accounting;

use App\Models\Accountant;
use Carbon\Carbon;

/**
 * Kiểm tra hóa đơn đầu ra (số / ngày hóa đơn kế toán ghi ở trang Công nợ) theo quy định thuế — cấu hình config('finance.invoice').
 *
 * Công ty chịu thuế GTGT (thường 8% đến hết 31/12/2026), hợp đồng có điều khoản nghiệm thu: hóa đơn phải lập khi hoàn thành
 * dịch vụ (nghiệm thu), dù đã thu tiền hay chưa (Điều 9 NĐ 123/2020, sửa bởi NĐ 70/2025). Web chưa lưu ngày nghiệm thu nên
 * tính từ ngày chụp xong + due_days.
 *
 * 4 loại cảnh báo:
 * 1. cho_xuat   — đơn đã chụp xong quá due_days ngày mà chưa có số hóa đơn (todo=invoice_pending trên trang Công nợ)
 * 2. bat_thuong — ngày hóa đơn trước ngày chụp, có số mà thiếu / sai ngày, số hóa đơn ghi "Không" (không xuất hóa đơn) (todo=invoice_check)
 * 3. xuat_tre   — theo tháng: hóa đơn lập sau ngày chụp xong quá due_days ngày, mức phạt tham khảo (NĐ 310/2025)
 * 4. cuoi_nam   — từ 15/12: đơn chụp tháng 12 chưa xuất hóa đơn, nên xuất trong năm (8% hết 31/12/2026)
 */
class InvoiceCheck
{
    public const TODOS = ['invoice_pending', 'invoice_check', 'invoice_year_end'];

    private const DATE_RX = '^[0-9]{4}-[0-9]{2}-[0-9]{2}$';

    // ------------------------------------------------------------------
    // Điều kiện lọc dùng chung cho trang Công nợ (AccountantBuilder, ?todo=…) và số đếm trên chuông
    // ------------------------------------------------------------------

    public static function applyTodo($query, string $todo): void
    {
        $cfg = config('finance.invoice');
        $today = Carbon::today();
        $query->where('orders.order_price', '>', 0)
            ->where('order_details.ord_start_day', '>=', $today->copy()->subDays((int) $cfg['lookback_days'])->toDateString());

        if ($todo === 'invoice_pending') {
            $query->whereIn('orders.status_id', [2, 3, 4])
                ->where(fn ($q) => $q->whereNull('accountants.accountant_number')->orWhereRaw("TRIM(accountants.accountant_number) = ''"))
                ->whereRaw('COALESCE(order_details.ord_end_day, order_details.ord_start_day) <= ?', [$today->copy()->subDays((int) $cfg['due_days'])->toDateString()]);
        } elseif ($todo === 'invoice_year_end') {
            // Đơn chụp tháng 12 năm nay chưa có số hóa đơn (không ghi "Không"): nên xuất trong năm
            [$noSql, $noBind] = self::noInvoiceSql();
            $query->where('orders.status_id', '!=', 5)
                ->whereBetween('order_details.ord_start_day', [$today->copy()->month(12)->startOfMonth()->toDateString(), $today->copy()->month(12)->endOfMonth()->toDateString()])
                ->where(fn ($q) => $q->whereNull('accountants.accountant_number')->orWhereRaw("TRIM(accountants.accountant_number) = ''"))
                ->whereRaw("NOT ({$noSql})", $noBind);
        } elseif ($todo === 'invoice_check') {
            [$noSql, $noBind] = self::noInvoiceSql();
            $query->where(function ($q) use ($noSql, $noBind) {
                // Ghi "Không": không xuất hóa đơn
                $q->whereRaw($noSql, $noBind)
                    // Có số mà thiếu / sai ngày
                    ->orWhere(fn ($w) => $w->whereRaw(self::hasNumberSql())->whereRaw("NOT ({$noSql})", $noBind)
                        ->where(fn ($d) => $d->whereNull('accountants.accountant_date')->orWhereRaw("accountants.accountant_date NOT REGEXP '" . self::DATE_RX . "'")))
                    // Ngày hóa đơn trước ngày chụp
                    ->orWhere(fn ($w) => $w->whereRaw(self::hasNumberSql())->whereRaw("NOT ({$noSql})", $noBind)
                        ->whereRaw("accountants.accountant_date REGEXP '" . self::DATE_RX . "'")
                        ->whereRaw('accountants.accountant_date < order_details.ord_start_day'));
            });
        }
    }

    private static function hasNumberSql(): string
    {
        return "accountants.accountant_number IS NOT NULL AND TRIM(accountants.accountant_number) <> ''";
    }

    /** @return array{0: string, 1: array} */
    private static function noInvoiceSql(): array
    {
        $words = array_values(config('finance.invoice.no_invoice_words', []));

        return ['LOWER(TRIM(COALESCE(accountants.accountant_number, \'\'))) IN (' . implode(',', array_fill(0, count($words), '?')) . ')', $words];
    }

    public static function isNoInvoice(?string $number): bool
    {
        return in_array(mb_strtolower(trim((string) $number)), config('finance.invoice.no_invoice_words', []), true);
    }

    // ------------------------------------------------------------------
    // Nhãn trên từng dòng trang Công nợ (cùng điều kiện với applyTodo)
    // ------------------------------------------------------------------

    /** @return array{text:string, level:string, hint:string}|null  level: bad | warn | muted */
    public static function rowTag($r): ?array
    {
        $cfg = config('finance.invoice');
        $today = Carbon::today();
        $start = (string) $r->ord_start_day;
        if ((int) $r->order_price <= 0 || $start === '' || $start < $today->copy()->subDays((int) $cfg['lookback_days'])->toDateString()) {
            return null;
        }
        $number = trim((string) $r->accountant_number);
        $date = trim((string) $r->accountant_date);
        $status = (int) $r->status_id;

        if (self::isNoInvoice($number)) {
            return ['text' => 'Không xuất HĐ', 'level' => 'muted',
                'hint' => 'Số hóa đơn ghi "Không": không xuất hóa đơn. Doanh thu vẫn phải kê khai thuế — kiểm tra lại cách xử lý.'];
        }
        if ($number !== '') {
            if (!preg_match('/' . self::DATE_RX . '/', $date)) {
                return ['text' => 'Thiếu / sai ngày HĐ', 'level' => 'warn', 'hint' => 'Có số hóa đơn nhưng chưa có ngày hóa đơn hợp lệ.'];
            }
            if ($date < substr($start, 0, 10)) {
                return ['text' => 'Ngày HĐ trước ngày chụp', 'level' => 'warn',
                    'hint' => 'Ngày hóa đơn trước ngày chụp: chỉ đúng khi đã thu tiền trước. Nếu không, kiểm tra lại ngày hóa đơn.'];
            }

            return null;
        }
        if ($status === 5) {
            return null;
        }
        $done = substr((string) ($r->ord_end_day ?: $start), 0, 10);
        $days = (int) Carbon::parse($done)->diffInDays($today, false);
        if (in_array($status, [2, 3, 4], true) && $days >= (int) $cfg['due_days']) {
            return ['text' => "Chưa xuất HĐ · {$days} ngày", 'level' => 'bad',
                'hint' => "Đã chụp xong {$days} ngày chưa có số hóa đơn. Hợp đồng có nghiệm thu: lập hóa đơn khi nghiệm thu, dù chưa thu tiền (NĐ 123/2020, sửa bởi NĐ 70/2025)."];
        }
        if ($today->month === 12 && $today->day >= (int) $cfg['year_end_from_day'] && substr($start, 0, 7) === $today->format('Y-m')) {
            return ['text' => 'Xuất trước 31/12', 'level' => 'bad',
                'hint' => 'Đơn chụp tháng 12 chưa có hóa đơn: nên xuất trong năm' . ($today->year === 2026 ? ' (thuế suất 8% hết 31/12/2026, từ 2027 là 10%).' : '.')];
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Số đếm cho chuông thông báo
    // ------------------------------------------------------------------

    /** @return array{pending:int, pending_amount:int, check:int, year_end:int} */
    public function counts(): array
    {
        $pending = Accountant::getAccountantByFilter(['todo' => 'invoice_pending']);

        return [
            'pending' => (clone $pending)->count(),
            'pending_amount' => (int) (clone $pending)->sum('orders.order_price'),
            'check' => Accountant::getAccountantByFilter(['todo' => 'invoice_check'])->count(),
            'year_end' => ($ye = $this->yearEndQuery()) ? $ye->count() : 0,
        ];
    }

    /** Từ ngày 15/12 (year_end_from_day): đơn chụp trong tháng 12 năm nay, có tiền, chưa có số hóa đơn (và không ghi "Không") */
    private function yearEndQuery()
    {
        $today = Carbon::today();
        if ($today->month !== 12 || $today->day < (int) config('finance.invoice.year_end_from_day', 15)) {
            return null;
        }

        return Accountant::getAccountantByFilter(['todo' => 'invoice_year_end']);
    }

    // ------------------------------------------------------------------
    // Trợ lý Kế toán (tool kiem_tra_hoa_don)
    // ------------------------------------------------------------------

    public function forAssistant(array $in): array
    {
        $cfg = config('finance.invoice');
        $loai = (string) ($in['loai'] ?? 'tong_quan');
        $year = (int) ($in['nam'] ?? now()->year);
        $limit = 60;

        $out = [
            'quy_tac' => [
                'thoi_diem_lap_hoa_don' => 'Lập khi hoàn thành dịch vụ (hợp đồng có nghiệm thu: ngày nghiệm thu), không phụ thuộc đã thu tiền; thu tiền trước thì lập khi thu tiền — Điều 9 NĐ 123/2020, sửa bởi NĐ 70/2025 (hiệu lực 01/06/2025).',
                'nguong_canh_bao' => "Web chưa lưu ngày nghiệm thu: cảnh báo khi chụp xong quá {$cfg['due_days']} ngày chưa có số hóa đơn.",
                'thue_suat' => "Công ty chịu thuế GTGT: {$cfg['vat_rate']['until_2026']}% đến hết 31/12/2026, từ 01/01/2027 về {$cfg['vat_rate']['from_2027']}% nếu không có quy định mới (NQ 204/2025/QH15, NĐ 174/2025).",
                'khong_xuat_hoa_don' => 'Đơn ghi "Không" ở số hóa đơn = không xuất hóa đơn. Bán hàng, cung cấp dịch vụ vẫn phải lập hóa đơn và kê khai doanh thu (NĐ 123/2020) — kế toán cần xác nhận cách xử lý (vd lập hóa đơn cho người mua không lấy hóa đơn).',
                'phat_lap_sai_thoi_diem' => $this->penaltyText(),
            ],
        ];

        if (in_array($loai, ['tong_quan', 'cho_xuat'], true)) {
            $rows = Accountant::getAccountantByFilter(['todo' => 'invoice_pending'])->select($this->cols())->orderBy('order_details.ord_start_day')->get()->unique('order_id');
            $out['cho_xuat'] = [
                'mo_ta' => "Đơn đã chụp xong quá {$cfg['due_days']} ngày, chưa có số hóa đơn (12 tháng gần đây).",
                'so_don' => $rows->count(),
                'tong_tien' => (int) $rows->sum('order_price'),
                'xem_tren_web' => route('accountant.index', ['todo' => 'invoice_pending']),
                'theo_don_vi' => $rows->groupBy('unit_abbreviation')->map(fn ($g, $u) => ['don_vi' => $u, 'so_don' => $g->count(), 'tong_tien' => (int) $g->sum('order_price'),
                    'chup_som_nhat' => date('d/m/Y', strtotime($g->min('ord_start_day')))])->sortByDesc('tong_tien')->values()->take(20)->all(),
            ];
            if ($loai === 'cho_xuat' || $rows->count() <= 15) {
                $out['cho_xuat']['don'] = $rows->take($limit)->map(fn ($r) => $this->row($r) + ['tre_ngay' => $this->daysSinceDone($r)])->values()->all();
            }
        }

        if (in_array($loai, ['tong_quan', 'bat_thuong'], true)) {
            $rows = Accountant::getAccountantByFilter(['todo' => 'invoice_check'])->select($this->cols())->orderBy('order_details.ord_start_day')->get()->unique('order_id');
            $groups = $rows->groupBy(fn ($r) => $this->anomaly($r));
            $out['bat_thuong'] = [
                'mo_ta' => 'Hóa đơn cần kiểm tra lại (12 tháng gần đây).',
                'xem_tren_web' => route('accountant.index', ['todo' => 'invoice_check']),
                'nhom' => $groups->map(fn ($g, $k) => array_filter([
                    'loai' => $k,
                    'so_don' => $g->count(),
                    'tong_tien' => (int) $g->sum('order_price'),
                    'don' => $loai === 'bat_thuong' || $g->count() <= 10 ? $g->take($limit)->map(fn ($r) => $this->row($r))->values()->all() : null,
                ], fn ($v) => $v !== null))->values()->all(),
            ];
        }

        if (in_array($loai, ['tong_quan', 'xuat_tre'], true)) {
            $out['xuat_tre'] = $this->lateByMonth($year);
        }

        if (in_array($loai, ['tong_quan', 'cuoi_nam'], true)) {
            $q = $this->yearEndQuery();
            $rows = $q ? $q->select($this->cols())->get()->unique('order_id') : collect();
            $out['cuoi_nam'] = $q
                ? [
                    'mo_ta' => 'Đơn chụp tháng 12 chưa xuất hóa đơn: nên xuất trong năm (hóa đơn lập từ 01/01/2027 dùng thuế suất ' . $cfg['vat_rate']['from_2027'] . '% nếu không có quy định mới, và doanh thu sang kỳ thuế khác).',
                    'so_don' => $rows->count(),
                    'tong_tien' => (int) $rows->sum('order_price'),
                    'don' => $rows->take($limit)->map(fn ($r) => $this->row($r))->values()->all(),
                    'xem_tren_web' => route('accountant.index', ['todo' => 'invoice_year_end']),
                ]
                : ['mo_ta' => 'Nhắc xuất hóa đơn cuối năm chỉ chạy từ ngày ' . $cfg['year_end_from_day'] . '/12.'];
        }

        return $out;
    }

    /** Hóa đơn lập trễ theo tháng lập hóa đơn của năm $year: số hóa đơn (theo số + ngày) có đơn chụp xong trước ngày hóa đơn quá due_days ngày */
    public function lateByMonth(int $year): array
    {
        $due = (int) config('finance.invoice.due_days');
        [$noSql, $noBind] = self::noInvoiceSql();
        $rows = Accountant::getAccountantByFilter(['type' => 'all'])
            ->whereRaw(self::hasNumberSql())->whereRaw("NOT ({$noSql})", $noBind)
            ->whereRaw("accountants.accountant_date REGEXP '" . self::DATE_RX . "'")
            ->whereRaw('YEAR(accountants.accountant_date) = ?', [$year])
            ->where('orders.order_price', '>', 0)
            ->select($this->cols())->get()->unique('order_id');

        $months = [];
        foreach ($rows->groupBy(fn ($r) => trim($r->accountant_number) . '|' . $r->accountant_date) as $inv) {
            $first = $inv->first();
            $lag = $inv->max(fn ($r) => $this->lag($r));
            $m = (int) substr($first->accountant_date, 5, 2);
            $months[$m] ??= ['thang' => sprintf('%02d/%d', $m, $year), 'so_hoa_don' => 0, 'so_hoa_don_tre' => 0, 'tre_nhieu_nhat_ngay' => 0, 'vi_du' => []];
            $months[$m]['so_hoa_don']++;
            if ($lag > $due) {
                $months[$m]['so_hoa_don_tre']++;
                $months[$m]['tre_nhieu_nhat_ngay'] = max($months[$m]['tre_nhieu_nhat_ngay'], $lag);
                if (count($months[$m]['vi_du']) < 5) {
                    $months[$m]['vi_du'][] = 'HĐ ' . trim($first->accountant_number) . ' ngày ' . date('d/m/Y', strtotime($first->accountant_date))
                        . ' — ' . ($first->unit_abbreviation ?? '') . ', chụp xong ' . date('d/m/Y', strtotime($this->doneDate($first))) . " (trễ {$lag} ngày)";
                }
            }
        }
        ksort($months);
        foreach ($months as &$r) {
            $r['muc_phat_tham_khao'] = $this->penaltyFor($r['so_hoa_don_tre']);
        }

        return [
            'nam' => $year,
            'mo_ta' => "Hóa đơn lập sau ngày chụp xong quá {$due} ngày (tính theo từng số hóa đơn; hóa đơn gom nhiều đơn lấy đơn trễ nhất). "
                . 'Hợp đồng có nghiệm thu thì ngày hoàn thành là ngày nghiệm thu — đơn có nghiệm thu muộn có thể không trễ.',
            'theo_thang' => array_values($months),
            'tong_so_hoa_don_tre' => array_sum(array_column($months, 'so_hoa_don_tre')),
        ];
    }

    private function penaltyFor(int $count): ?string
    {
        if ($count <= 0) {
            return null;
        }
        foreach (config('finance.invoice.late_penalties', []) as [$from, $to, $min, $max]) {
            if ($count >= $from && $count < $to) {
                return number_format($min, 0, ',', '.') . '–' . number_format($max, 0, ',', '.') . ' đ (nếu bị phạt theo số hóa đơn trễ trong kỳ kiểm tra)';
            }
        }

        return config('finance.invoice.late_penalty_note');
    }

    private function penaltyText(): string
    {
        $parts = array_map(fn ($p) => ($p[1] - $p[0] === 1 ? "{$p[0]} hóa đơn" : "{$p[0]} đến dưới {$p[1]} hóa đơn") . ': '
            . number_format($p[2], 0, ',', '.') . '–' . number_format($p[3], 0, ',', '.') . ' đ', config('finance.invoice.late_penalties', []));

        return 'Từ 16/01/2026 (Điều 24 NĐ 125/2020 sửa bởi NĐ 310/2025) phạt theo số hóa đơn lập sai thời điểm: ' . implode('; ', $parts) . '. '
            . config('finance.invoice.late_penalty_note');
    }

    // ------------------------------------------------------------------

    private function cols(): array
    {
        return ['orders.id as order_id', 'orders.order_price', 'orders.status_id', 'units.unit_abbreviation', 'order_details.ord_cty_name',
            'order_details.ord_start_day', 'order_details.ord_end_day', 'accountants.accountant_number', 'accountants.accountant_date'];
    }

    private function doneDate($r): string
    {
        return (string) ($r->ord_end_day ?: $r->ord_start_day);
    }

    private function daysSinceDone($r): int
    {
        return (int) Carbon::parse($this->doneDate($r))->diffInDays(Carbon::today());
    }

    private function lag($r): int
    {
        return (int) round((strtotime($r->accountant_date) - strtotime($this->doneDate($r))) / 86400);
    }

    private function anomaly($r): string
    {
        if (self::isNoInvoice($r->accountant_number)) {
            return 'Ghi "Không" — không xuất hóa đơn';
        }
        if (!preg_match('/' . self::DATE_RX . '/', (string) $r->accountant_date)) {
            return 'Có số hóa đơn nhưng thiếu / sai ngày hóa đơn';
        }

        return 'Ngày hóa đơn trước ngày chụp (chỉ đúng nếu đã thu tiền trước)';
    }

    private function row($r): array
    {
        $d = fn ($v) => $v && preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $v) ? date('d/m/Y', strtotime($v)) : ($v ?: null);

        return array_filter([
            'ma_don' => (int) $r->order_id,
            'don_vi' => $r->unit_abbreviation,
            'cong_ty' => $r->ord_cty_name ?: null,
            'ngay_chup' => $d($r->ord_start_day) . ($r->ord_end_day && $r->ord_end_day !== $r->ord_start_day ? ' → ' . $d($r->ord_end_day) : ''),
            'thanh_tien' => (int) $r->order_price,
            'so_hoa_don' => trim((string) $r->accountant_number) ?: null,
            'ngay_hoa_don' => $d($r->accountant_date),
        ], fn ($v) => $v !== null && $v !== '');
    }
}
