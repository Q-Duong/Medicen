<?php

namespace App\Services\Tax;

use App\Models\Accountant;
use App\Services\Accounting\InvoiceCheck;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cảnh báo thuế tính trực tiếp từ dữ liệu (đơn hàng / Công nợ, sổ MISA đã tải lên, Sổ VCB chú Lộc). Không lưu gì.
 * Dùng cho: chuông thông báo, email tổng hợp thuế hằng ngày (tax:daily), Trợ lý Kế toán (tool canh_bao_thue), hồ sơ thuế công ty.
 *
 * Sổ MISA trên web có thể trễ vài tháng (xem misaEnd()): cảnh báo lấy từ MISA luôn ghi rõ "sổ MISA đến ngày …".
 */
class TaxAlerts
{
    // ------------------------------------------------------------------
    // Hạn khai / nộp
    // ------------------------------------------------------------------

    /**
     * Các hạn khai / nộp thuế trong $days ngày tới (công ty khai GTGT theo quý — config tax.vat_period).
     *
     * @return list<array{key:string, viec:string, han:string, con_ngay:int, can_cu:string}>
     */
    public function deadlines(?Carbon $today = null, int $days = 45): array
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $out = [];
        // Kỳ quý: hạn GTGT = ngày cuối tháng đầu quý sau; tạm nộp TNDN = ngày 30 tháng đầu quý sau (Q4: 30/01)
        for ($i = -1; $i <= 2; $i++) {
            $qStart = $today->copy()->firstOfQuarter()->addQuarters($i);
            $q = (int) ceil($qStart->month / 3);
            $nextMonth = $qStart->copy()->addQuarter()->startOfMonth();
            $label = "Q{$q}/{$qStart->year}";
            if (config('tax.vat_period') === 'quarter') {
                $out[] = ['key' => "vat_{$qStart->year}_q{$q}", 'viec' => "Khai và nộp thuế GTGT {$label}", 'han' => $nextMonth->copy()->endOfMonth(),
                    'can_cu' => 'Luật QLT 38/2019 Điều 44, 55'];
            }
            $out[] = ['key' => "cit_{$qStart->year}_q{$q}", 'viec' => "Tạm nộp thuế TNDN {$label}" . ($q === 4 ? ' — tổng 4 quý phải ≥ 80% số quyết toán năm' : ''),
                'han' => $nextMonth->copy()->day(min(30, $nextMonth->daysInMonth)), 'can_cu' => 'NĐ 126/2020 Điều 8 (sửa bởi NĐ 91/2022)'];
        }
        if (config('tax.vat_period') === 'month') {
            for ($i = -1; $i <= 1; $i++) {
                $m = $today->copy()->startOfMonth()->addMonths($i);
                $out[] = ['key' => 'vat_' . $m->format('Y_m'), 'viec' => 'Khai và nộp thuế GTGT tháng ' . $m->format('m/Y'),
                    'han' => $m->copy()->addMonth()->day(20), 'can_cu' => 'Luật QLT 38/2019 Điều 44'];
            }
        }
        foreach ([$today->year, $today->year + 1] as $y) {
            $out[] = ['key' => "settle_{$y}", 'viec' => 'Quyết toán thuế TNDN và TNCN năm ' . ($y - 1) . ' (mẫu TT 89/2026); nên nộp sớm 2–3 tuần',
                'han' => Carbon::create($y, 3, 31), 'can_cu' => 'Luật QLT 38/2019 Điều 44'];
            $out[] = ['key' => "salary_{$y}", 'viec' => 'Hạn thực chi lương, thưởng năm ' . ($y - 1) . ' để được tính chi phí TNDN năm ' . ($y - 1),
                'han' => Carbon::create($y, 3, 31), 'can_cu' => 'Hội thảo MISA 05/12/2026'];
        }
        if ($today->year === 2026) {
            $out[] = ['key' => 'vat8_end_2026', 'viec' => 'Thuế suất GTGT 8% hết hiệu lực: xuất hóa đơn các đơn năm 2026 trước 31/12', 'han' => Carbon::create(2026, 12, 31),
                'can_cu' => 'NQ 204/2025/QH15'];
        }

        return collect($out)
            ->map(fn ($d) => $d + ['con_ngay' => (int) $today->diffInDays($d['han'], false)])
            ->filter(fn ($d) => $d['con_ngay'] >= 0 && $d['con_ngay'] <= $days)
            ->sortBy('con_ngay')->values()
            ->map(fn ($d) => ['han' => $d['han']->format('d/m/Y')] + $d)
            ->all();
    }

    /** Hạn trong config tax.remind_days_before ngày tới (cho chuông) */
    public function dueSoon(?Carbon $today = null): array
    {
        return array_values(array_filter($this->deadlines($today), fn ($d) => $d['con_ngay'] <= (int) config('tax.remind_days_before', 7)));
    }

    // ------------------------------------------------------------------
    // Hóa đơn (bổ sung cho App\Services\Accounting\InvoiceCheck)
    // ------------------------------------------------------------------

    /** Đơn đã xuất hóa đơn nhưng số ca đổi sau khi cập nhật doanh thu (chờ kế toán) → có thể cần hóa đơn điều chỉnh */
    public function invoiceAdjustQuery()
    {
        return Accountant::getAccountantByFilter(['qty_changed' => 1])
            ->whereNotNull('accountants.accountant_number')->whereRaw("TRIM(accountants.accountant_number) <> ''")
            ->whereRaw('LOWER(TRIM(accountants.accountant_number)) NOT IN (' . implode(',', array_fill(0, count(config('finance.invoice.no_invoice_words')), '?')) . ')',
                config('finance.invoice.no_invoice_words'));
    }

    /** Đơn có số hóa đơn (12 tháng gần đây) mà ô VAT trên đơn để trống */
    public function vatEmptyCount(): int
    {
        return (int) Accountant::getAccountantByFilter(['type' => 'all'])
            ->where('order_details.ord_start_day', '>=', Carbon::today()->subDays((int) config('finance.invoice.lookback_days'))->toDateString())
            ->whereNotNull('accountants.accountant_number')->whereRaw("TRIM(accountants.accountant_number) <> ''")
            ->where(fn ($q) => $q->whereNull('orders.order_vat')->orWhereRaw("TRIM(orders.order_vat) = ''"))
            ->distinct()->count('orders.id');
    }

    // ------------------------------------------------------------------
    // Từ sổ MISA đã tải lên (acc_journal_entries)
    // ------------------------------------------------------------------

    public function misaEnd(): ?string
    {
        return DB::table('acc_journal_entries')->max('posted_on');
    }

    /**
     * Lịch sử nộp thuế GTGT theo quý (từ diễn giải "Nộp thuế GTGT Qx/yyyy" trong sổ MISA): hạn, ngày nộp, số ngày trễ,
     * tiền chậm nộp ước tính 0,03%/ngày trên từng lần nộp sau hạn.
     */
    public function vatPayments(): array
    {
        $rate = (float) config('tax.late_interest_per_day');
        $rows = DB::table('acc_journal_entries')->where('debit_account', 'like', '3331%')->where('credit_account', 'like', '11%')
            ->orderBy('posted_on')->get(['posted_on', 'amount', 'description']);
        $byQ = [];
        foreach ($rows as $r) {
            if (!preg_match('/Q\s*([1-4])\s*\/\s*(\d{4})/u', (string) $r->description, $m)) {
                continue;
            }
            $k = $m[2] . '-Q' . $m[1];
            $due = Carbon::create((int) $m[2], (int) $m[1] * 3, 1)->addMonth()->endOfMonth()->startOfDay();
            $paid = Carbon::parse($r->posted_on);
            $late = max(0, (int) $due->diffInDays($paid, false));
            $byQ[$k] ??= ['ky' => 'Q' . $m[1] . '/' . $m[2], 'han' => $due->format('d/m/Y'), 'da_nop' => 0, 'lan_nop' => [], 'tien_cham_nop_uoc_tinh' => 0, 'tre_nhieu_nhat_ngay' => 0];
            $byQ[$k]['da_nop'] += (int) $r->amount;
            $byQ[$k]['lan_nop'][] = $paid->format('d/m/Y') . ': ' . number_format((float) $r->amount, 0, ',', '.') . ' đ' . ($late ? " (trễ {$late} ngày)" : '');
            $byQ[$k]['tien_cham_nop_uoc_tinh'] += (int) round((float) $r->amount * $rate * $late);
            $byQ[$k]['tre_nhieu_nhat_ngay'] = max($byQ[$k]['tre_nhieu_nhat_ngay'], $late);
        }
        // Quý đã tới hạn (theo sổ MISA hiện có) mà không thấy lần nộp nào: chưa nộp, hoặc diễn giải không ghi "Qx/yyyy", hoặc số phải nộp = 0
        if ($byQ && ($end = $this->misaEnd())) {
            $endC = Carbon::parse($end);
            $misaStart = (string) DB::table('acc_journal_entries')->min('posted_on'); // sổ MISA tải lên từ ngày này: quý có hạn trước đó không xét
            $first = Carbon::create((int) substr(array_key_first($byQ), 0, 4), 1, 1);
            for ($q = $first->copy(); $q->copy()->addQuarter()->endOfMonth()->lte($endC); $q->addQuarter()) {
                $qq = (int) ceil($q->month / 3);
                $k = $q->year . '-Q' . $qq;
                $due = $q->copy()->addQuarter()->endOfMonth();
                if (!isset($byQ[$k]) && $due->toDateString() >= $misaStart) {
                    $byQ[$k] = ['ky' => "Q{$qq}/{$q->year}", 'han' => $due->format('d/m/Y'), 'da_nop' => 0, 'lan_nop' => [],
                        'tien_cham_nop_uoc_tinh' => 0, 'tre_nhieu_nhat_ngay' => 0,
                        'chua_thay_nop' => 'Sổ MISA (đến ' . $endC->format('d/m/Y') . ') chưa thấy lần nộp nào — chưa nộp, số phải nộp bằng 0, hoặc diễn giải không ghi "Q' . $qq . '/' . $q->year . '"'];
                }
            }
        }
        ksort($byQ);

        return array_values($byQ);
    }

    /** Thuế TNDN đã nộp theo năm tính thuế (diễn giải "Nộp thuế TNDN yyyy"), hạn quyết toán 31/03 năm sau */
    public function citPayments(): array
    {
        $rows = DB::table('acc_journal_entries')->where('debit_account', 'like', '3334%')->where('credit_account', 'like', '11%')
            ->orderBy('posted_on')->get(['posted_on', 'amount', 'description']);
        $out = [];
        foreach ($rows as $r) {
            if (!preg_match('/TNDN\D*(\d{4})/u', (string) $r->description, $m)) {
                continue;
            }
            $y = (int) $m[1];
            $due = Carbon::create($y + 1, 3, 31);
            $late = max(0, (int) $due->diffInDays(Carbon::parse($r->posted_on), false));
            $out[$y] ??= ['nam' => $y, 'han_quyet_toan' => $due->format('d/m/Y'), 'da_nop' => 0, 'lan_nop' => []];
            $out[$y]['da_nop'] += (int) $r->amount;
            $out[$y]['lan_nop'][] = Carbon::parse($r->posted_on)->format('d/m/Y') . ': ' . number_format((float) $r->amount, 0, ',', '.') . ' đ'
                . ($late ? " (sau hạn quyết toán {$late} ngày)" : '') . ' — ' . mb_substr((string) $r->description, 0, 60);
        }
        ksort($out);

        return array_values($out);
    }

    /** Chi tiền mặt (Có 111) từ 5 triệu trở lên kể từ 15/12/2025: rủi ro bị loại chi phí / không được khấu trừ VAT (trừ nộp tiền vào ngân hàng) */
    public function cashPayments(?int $year = null): array
    {
        $min = (int) config('tax.cash_threshold');
        $q = DB::table('acc_journal_entries')->where('credit_account', 'like', '111%')->where('amount', '>=', $min)
            ->where('posted_on', '>=', config('tax.cash_threshold_from'))
            ->where('debit_account', 'not like', '11%'); // 111 → 112: nộp tiền vào ngân hàng, không phải khoản chi
        if ($year) {
            $q->whereYear('posted_on', $year);
        }
        $rows = $q->orderBy('posted_on')->get(['posted_on', 'debit_account', 'amount', 'description', 'party_code']);
        $label = fn ($a) => match (true) {
            str_starts_with($a, '141') => 'Tạm ứng tiền mặt (kiểm tra các khoản chi bằng tiền tạm ứng ≥ 5 triệu)',
            str_starts_with($a, '334') => 'Trả lương / thưởng tiền mặt',
            str_starts_with($a, '331') => 'Trả nhà cung cấp tiền mặt',
            str_starts_with($a, '6'), str_starts_with($a, '8') => 'Chi phí trả tiền mặt',
            str_starts_with($a, '2') => 'Mua tài sản / trả trước tiền mặt',
            default => 'Khác (TK ' . $a . ')',
        };

        return [
            'so_misa_den' => $this->misaEnd(),
            'nguong' => $min,
            'so_khoan' => $rows->count(),
            'tong_tien' => (int) $rows->sum('amount'),
            'theo_loai' => $rows->groupBy(fn ($r) => $label((string) $r->debit_account))
                ->map(fn ($g, $k) => ['loai' => $k, 'so_khoan' => $g->count(), 'tong_tien' => (int) $g->sum('amount')])->values()->all(),
            'khoan' => $rows->take(40)->map(fn ($r) => ['ngay' => Carbon::parse($r->posted_on)->format('d/m/Y'), 'tk_no' => $r->debit_account,
                'so_tien' => (int) $r->amount, 'dien_giai' => mb_substr((string) $r->description, 0, 90)])->all(),
        ];
    }

    /**
     * Khoản trả cho KTV / tài xế / bác sĩ / cộng tác viên thuê ngoài (sổ MISA, năm $year) từ 2 triệu / lần: nhắc khấu trừ 10% TNCN
     * (cá nhân không ký HĐLĐ) và chuyển khoản nếu từ 5 triệu.
     */
    public function outsourcedPayments(int $year): array
    {
        $min = (int) config('tax.pit_withhold_threshold');
        $rows = DB::table('acc_journal_entries')->whereYear('posted_on', $year)->where('amount', '>=', $min)
            ->where(fn ($w) => $w->where('debit_account', 'like', '6%')->orWhere('debit_account', 'like', '334%'))
            ->where(fn ($w) => $w->where('description', 'like', '%thuê KTV%')->orWhere('description', 'like', '%thuê tài xế%')
                ->orWhere('description', 'like', '%thuê ngoài%')->orWhere('description', 'like', '%đọc phim%')->orWhere('description', 'like', '%bác sĩ đọc%')
                ->orWhere('description', 'like', '%cộng tác viên%'))
            ->orderBy('posted_on')->get(['posted_on', 'debit_account', 'credit_account', 'amount', 'description']);
        $withheld = (int) DB::table('acc_journal_entries')->whereYear('posted_on', $year)->where('credit_account', 'like', '3335%')->sum('amount');

        return [
            'so_misa_den' => $this->misaEnd(),
            'so_khoan' => $rows->count(),
            'tong_tien' => (int) $rows->sum('amount'),
            'tu_5_trieu' => $rows->where('amount', '>=', (int) config('tax.cash_threshold'))->count(),
            'tncn_da_khau_tru_trong_so' => $withheld,
            'khoan' => $rows->take(30)->map(fn ($r) => ['ngay' => Carbon::parse($r->posted_on)->format('d/m/Y'), 'so_tien' => (int) $r->amount,
                'tk' => $r->debit_account . '/' . $r->credit_account, 'dien_giai' => mb_substr((string) $r->description, 0, 90)])->all(),
        ];
    }

    /**
     * Đối chiếu số hóa đơn trên web (trang Công nợ, theo ngày hóa đơn) với sổ MISA (Có 511 có số hóa đơn) theo tháng,
     * chỉ các tháng sổ MISA đã có. Số hóa đơn so sau khi bỏ số 0 ở đầu (MISA "00000173" = web "173").
     */
    public function misaReconcile(int $months = 6): array
    {
        $end = $this->misaEnd();
        if (!$end) {
            return ['loi' => 'Chưa có sổ MISA trên web.'];
        }
        $endC = Carbon::parse($end);
        $norm = fn ($n) => ($s = ltrim(preg_replace('/\D/', '', (string) $n), '0')) === '' ? null : $s;
        $out = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $m = $endC->copy()->startOfMonth()->subMonths($i);
            if ($m->copy()->endOfMonth()->gt($endC) && $endC->day < $endC->daysInMonth) {
                continue; // tháng sổ MISA chưa đủ
            }
            [$from, $to] = [$m->toDateString(), $m->copy()->endOfMonth()->toDateString()];
            $web = DB::table('accountants')->join('orders', 'orders.id', '=', 'accountants.order_id')
                ->whereBetween('accountants.accountant_date', [$from, $to])
                ->whereNotNull('accountants.accountant_number')->get(['accountants.accountant_number', 'orders.order_price']);
            $webNums = $web->flatMap(fn ($r) => preg_split('/[,;\/\s]+/', (string) $r->accountant_number))->map($norm)->filter()->unique();
            $misa = DB::table('acc_journal_entries')->where('credit_account', 'like', '511%')->whereNotNull('invoice_no')
                ->whereBetween(DB::raw('COALESCE(doc_date, posted_on)'), [$from, $to])->get(['invoice_no', 'amount']);
            $misaNums = $misa->pluck('invoice_no')->map($norm)->filter()->unique();
            $onlyWeb = $webNums->diff($misaNums)->sort(SORT_NATURAL)->values();
            $onlyMisa = $misaNums->diff($webNums)->sort(SORT_NATURAL)->values();
            // Số chỉ có trên web mà MISA có ở tháng khác cùng năm (số HĐ đánh lại từ 1 mỗi năm): ngày HĐ trên web hoặc MISA ghi lệch tháng
            $otherMonth = $onlyWeb->isEmpty() ? collect() : DB::table('acc_journal_entries')->where('credit_account', 'like', '511%')->whereNotNull('invoice_no')
                ->whereYear(DB::raw('COALESCE(doc_date, posted_on)'), $m->year)
                ->whereNotBetween(DB::raw('COALESCE(doc_date, posted_on)'), [$from, $to])
                ->get(['invoice_no', DB::raw('COALESCE(doc_date, posted_on) d')])
                ->mapWithKeys(fn ($r) => [$norm($r->invoice_no) => Carbon::parse($r->d)->format('d/m/Y')])
                ->only($onlyWeb->all());
            $out[] = [
                'thang' => $m->format('m/Y'),
                'so_hd_web' => $webNums->count(), 'so_hd_misa' => $misaNums->count(),
                'doanh_thu_misa_511' => (int) $misa->sum('amount'),
                'chi_co_tren_web' => $onlyWeb->take(15)->all(), 'so_chi_co_tren_web' => $onlyWeb->count(),
                'lech_thang' => $otherMonth->map(fn ($d, $n) => $n . ' (MISA ngày ' . $d . ')')->values()->all(),
                'chi_co_tren_misa' => $onlyMisa->take(15)->all(), 'so_chi_co_tren_misa' => $onlyMisa->count(),
            ];
        }

        return ['so_misa_den' => $endC->format('d/m/Y'), 'ghi_chu' => 'Số HĐ chỉ có trên web: có thể chưa hạch toán MISA hoặc ghi sai số / ngày trên web ("lệch tháng": MISA có số này ở tháng khác). Chỉ có trên MISA: web chưa ghi số HĐ cho đơn (hoặc HĐ không gắn đơn, vd CT).',
            'so_chi_co_tren_web' => array_sum(array_column($out, 'so_chi_co_tren_web')),
            'so_chi_co_tren_misa' => array_sum(array_column($out, 'so_chi_co_tren_misa')), 'thang' => $out];
    }

    // ------------------------------------------------------------------
    // Sổ VCB chú Lộc: tiền công ty qua tài khoản cá nhân
    // ------------------------------------------------------------------

    public function personalAccount(int $year): array
    {
        $rows = DB::table('vcb_entries')->whereYear('entry_date', $year)->where('thu', '>', 0)->where('source', '!=', 'opening')
            ->get(['entry_date', 'description', 'thu']);
        $byMonth = $rows->groupBy(fn ($r) => Carbon::parse($r->entry_date)->format('m/Y'))
            ->map(fn ($g, $m) => ['thang' => $m, 'tien_vao' => (int) $g->sum('thu'), 'so_khoan' => $g->count(),
                'lon_nhat' => $g->sortByDesc('thu')->take(3)->map(fn ($r) => mb_substr((string) $r->description, 0, 50) . ': ' . number_format((int) $r->thu, 0, ',', '.') . ' đ')->values()->all()])
            ->values();

        return ['nam' => $year, 'tong_tien_vao' => (int) $rows->sum('thu'), 'theo_thang' => $byMonth->all()];
    }

    // ------------------------------------------------------------------
    // Tổng hợp
    // ------------------------------------------------------------------

    /** Số đếm cho chuông thông báo */
    public function counts(): array
    {
        return [
            'adjust' => (clone $this->invoiceAdjustQuery())->distinct()->count('orders.id'),
            'due_soon' => count($this->dueSoon()),
            'cash' => $this->cashPayments((int) now()->year)['so_khoan'],
        ];
    }

    /** Toàn bộ cảnh báo thuế hiện tại (email hằng ngày, trợ lý). Khóa 'ids' dùng để so với hôm trước. */
    public function overview(): array
    {
        $year = (int) now()->year;
        $inv = app(InvoiceCheck::class);
        $invCounts = $inv->counts();
        $pendingIds = Accountant::getAccountantByFilter(['todo' => 'invoice_pending'])->pluck('orders.id')->unique()->values()->all();
        $checkIds = Accountant::getAccountantByFilter(['todo' => 'invoice_check'])->pluck('orders.id')->unique()->values()->all();
        $adjust = (clone $this->invoiceAdjustQuery())->select('orders.id', 'units.unit_abbreviation', 'accountants.accountant_number', 'orders.order_price', 'orders.qty_changed_from', 'orders.order_quantity')
            ->get()->unique('id')->values();

        return [
            'hoa_don' => [
                'chua_xuat_qua_han' => ['so_don' => $invCounts['pending'], 'tong_tien' => $invCounts['pending_amount'], 'link' => route('accountant.index', ['todo' => 'invoice_pending'])],
                'can_kiem_tra' => ['so_don' => $invCounts['check'], 'link' => route('accountant.index', ['todo' => 'invoice_check'])],
                'cuoi_nam' => ['so_don' => $invCounts['year_end'], 'link' => route('accountant.index', ['todo' => 'invoice_year_end'])],
                'can_dieu_chinh' => ['so_don' => $adjust->count(), 'link' => route('accountant.index', ['qty_changed' => 1]),
                    'don' => $adjust->take(20)->map(fn ($r) => ['ma_don' => (int) $r->id, 'don_vi' => $r->unit_abbreviation, 'so_hd' => $r->accountant_number,
                        'so_ca_cu' => $r->qty_changed_from, 'so_ca_moi' => $r->order_quantity])->all()],
                'o_vat_trong' => $this->vatEmptyCount(),
            ],
            'han_nop' => $this->deadlines(),
            'chi_tien_mat_tu_5tr' => $this->cashPayments($year),
            'thue_ngoai_tncn' => $this->outsourcedPayments($year),
            'tien_qua_tk_ca_nhan' => $this->personalAccount($year),
            'ids' => [
                'invoice_pending' => $pendingIds,
                'invoice_check' => $checkIds,
                'adjust' => $adjust->pluck('id')->map(fn ($v) => (int) $v)->all(),
            ],
        ];
    }
}
