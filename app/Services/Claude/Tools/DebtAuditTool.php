<?php

namespace App\Services\Claude\Tools;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tool "soat_lech_cong_no" (Trợ lý Kế toán + Sales): kế toán thấy THIẾU ĐƠN, LỆCH TIỀN, LỆCH SỐ CA trên trang Công nợ
 * (vd lọc HĐ 509, 510 thấy đã thanh toán hết mà tổng còn nợ 1.312.000) — tool soát mọi nguyên nhân đã gặp:
 *
 * A. Đơn có trong phạm vi nhưng KHÔNG HIỆN trên trang: chưa có / đã hủy lịch xe (đơn thường chỉ hiện khi có xe), trang đang lọc
 *    năm khác năm chụp, chưa cuộn tải hết (trang tải 30 dòng / lần), lỗi tải thiếu dòng trùng ngày chụp (đã sửa 10/12/2026),
 *    số HĐ ghi khác (có số 0 đầu, nhiều số trong một ô "076;82", khoảng trắng) nên chọn ở bộ lọc không ra.
 * B. Sai sót từng đơn: chưa nhập thanh toán trong khi các đơn cùng HĐ đã nhập, trả một phần, trả thừa, đánh dấu "đã TT" mà còn nợ,
 *    trả đủ mà chưa đánh dấu, Còn nợ ≠ Thành tiền − Đã TT, Thành tiền 0 / ≠ SL × ĐG, số ca đổi sau khi cập nhật doanh thu,
 *    có số HĐ mà đơn chưa cập nhật số ca, ngày TT / tiền TT thiếu một bên, đơn cùng đơn vị cùng đợt chưa ghi số HĐ.
 * C. Số HĐ dùng lại ở năm khác / đơn vị khác (MISA đánh số lại mỗi năm) làm lọc theo số bị lẫn.
 * D. So với con số kế toán tự tính: tìm đơn / cặp đơn / nhóm (ẩn, VAT, chiết khấu) có số tiền đúng bằng phần chênh.
 * E. So tổng tiền hóa đơn trên web với sổ MISA (131 → 511 / 3331) khi sổ MISA trên web đã có tháng đó.
 */
class DebtAuditTool
{
    private const LIMIT = 60;
    private const PAGE_SIZE = 30;
    /** Ngày sửa lỗi trang Công nợ tải thiếu dòng (commit 2361e29) */
    private const PAGING_FIX = '2026-12-10';

    public static function definition(): array
    {
        return [
            'name' => 'soat_lech_cong_no',
            'description' => 'Soát sai sót trang Công nợ XQ khi kế toán / sales thấy THIẾU ĐƠN, LỆCH TIỀN (thành tiền, đã thanh toán, còn nợ) hoặc LỆCH SỐ CA '
                . 'theo số hóa đơn, đơn vị, tháng hoặc mã đơn. Trả về: tổng của phạm vi, đơn KHÔNG HIỆN trên trang và lý do (chưa / hủy lịch xe, lọc năm khác, '
                . 'chưa cuộn tải hết, số HĐ ghi khác), sai sót từng đơn (chưa nhập thanh toán khi đơn cùng HĐ đã nhập, trả một phần / thừa, trạng thái TT ngược '
                . 'với còn nợ, còn nợ sai công thức, thành tiền 0 hoặc ≠ SL × ĐG, số ca đổi sau khi cập nhật doanh thu…), số HĐ trùng ở năm / đơn vị khác, '
                . 'đơn cùng đợt chưa ghi số HĐ, so với sổ MISA, và nếu có con_so_ke_toan thì chỉ ra đơn / nhóm đơn đúng bằng phần chênh. '
                . 'Gọi NGAY khi người dùng hỏi kiểu "lọc HĐ X sao còn nợ", "thiếu đơn", "sao tổng lệch", "tôi tính ra … mà web ra …", "sao không thấy đơn…".',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'so_hoa_don' => ['type' => 'string', 'description' => 'Một hoặc nhiều số hóa đơn, vd "509, 510" (không cần số 0 đầu)'],
                    'don_vi' => ['type' => 'string', 'description' => 'Tên viết tắt / tên / mã đơn vị, vd "Quốc Ánh"'],
                    'thang' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12, 'description' => 'Tháng chụp (cần nam)'],
                    'nam' => ['type' => 'integer', 'description' => 'Năm: với so_hoa_don là năm xuất hóa đơn; không có so_hoa_don là năm chụp'],
                    'tu_ngay' => ['type' => 'string', 'description' => 'Ngày chụp từ (Y-m-d hoặc d/m/Y)'],
                    'den_ngay' => ['type' => 'string', 'description' => 'Ngày chụp đến'],
                    'ma_don' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Mã đơn cụ thể'],
                    'nam_dang_loc' => ['type' => 'integer', 'description' => 'Năm người dùng đang chọn trên trang Công nợ, nếu biết'],
                    'con_so_ke_toan' => ['type' => 'integer', 'description' => 'Con số người dùng tự tính / thấy ở chỗ khác (MISA, sao kê, file Excel) để so'],
                    'con_so_tren_trang' => ['type' => 'integer', 'description' => 'Con số người dùng đang thấy trên trang Công nợ, nếu khác số tool tính'],
                    'loai_so' => ['type' => 'string', 'enum' => ['con_no', 'thanh_tien', 'da_thanh_toan', 'so_ca', 'so_don'],
                        'description' => 'con_so_ke_toan / con_so_tren_trang là loại số nào (mặc định con_no)'],
                ],
                'additionalProperties' => false,
            ],
        ];
    }

    public function call(array $in, bool $orderLinks = true): array
    {
        $numbers = $this->parseNumbers((string) ($in['so_hoa_don'] ?? ''));
        $ids = array_values(array_filter(array_map('intval', (array) ($in['ma_don'] ?? []))));
        $unitKw = trim((string) ($in['don_vi'] ?? ''));
        $year = isset($in['nam']) ? (int) $in['nam'] : null;
        [$from, $to] = $this->period($in, $year, (bool) $numbers);
        if (!$numbers && !$ids && $unitKw === '' && !$from) {
            throw new \InvalidArgumentException('Cần ít nhất số hóa đơn, đơn vị, tháng / khoảng ngày hoặc mã đơn.');
        }

        $units = $unitKw !== '' ? $this->units($unitKw) : null;
        if ($units !== null && $units->isEmpty()) {
            return ['loi' => "Không tìm thấy đơn vị \"$unitKw\"."];
        }

        // ---- Lấy đơn trong phạm vi -------------------------------------------------------
        $q = $this->base();
        if ($ids) {
            $q->whereIn('o.id', $ids);
        }
        if ($units !== null) {
            $q->whereIn('o.unit_id', $units->keys());
        }
        if ($from) {
            $q->whereBetween('d.ord_start_day', [$from, $to]);
        }
        $otherYears = collect();
        $notes = [];
        if ($numbers) {
            $q->where(function ($w) use ($numbers) {
                foreach ($numbers as $n) {
                    $w->orWhere('a.accountant_number', 'like', '%' . $n . '%');
                }
            });
            $rows = $q->get()->filter(fn ($r) => array_intersect($numbers, $this->tokens($r->hd)))->values();
            // MISA đánh số hóa đơn lại từ đầu mỗi năm: cùng số có thể là hóa đơn khác năm / khác đơn vị
            $invYear = fn ($r) => (int) substr((string) ($r->ngay_hd ?: $r->ngay), 0, 4);
            $years = $rows->map($invYear)->unique()->sortDesc()->values();
            if ($year === null && $years->count() > 1) {
                $year = $years->first();
                $notes[] = 'Số HĐ này có ở nhiều năm (' . $years->implode(', ') . '): MISA đánh số lại mỗi năm. Đang soát hóa đơn năm ' . $year
                    . '; nếu người dùng hỏi năm khác thì gọi lại với nam.';
            }
            if ($year !== null) {
                $otherYears = $rows->reject(fn ($r) => $invYear($r) === $year);
                $rows = $rows->filter(fn ($r) => $invYear($r) === $year)->values();
            }
        } else {
            if ($year !== null && !$from) {
                $q->whereYear('d.ord_start_day', $year);
            }
            $rows = $q->get();
        }
        if ($rows->isEmpty()) {
            return array_filter([
                'ket_qua' => 'Không có đơn nào trong phạm vi này.',
                'cung_so_hd_nam_khac' => $otherYears->isNotEmpty() ? $this->brief($otherYears, $orderLinks) : null,
                'goi_y' => $numbers ? 'Kiểm tra lại số HĐ / năm. Số HĐ trên web có thể chưa được ghi cho đơn, hoặc ghi khác (có số 0 đầu, nhiều số trong một ô).' : null,
            ]);
        }

        $status = DB::table('status')->pluck('status_name', 'id');
        $multiUnit = $numbers && $rows->pluck('unit_id')->unique()->count() > 1;
        if ($multiUnit) {
            $notes[] = 'Cùng số HĐ nhưng thuộc nhiều đơn vị (' . $rows->pluck('dv')->unique()->implode(', ') . '): có thể kế toán ghi nhầm số HĐ, hoặc hóa đơn gộp nhiều đơn vị. Xem nhom_theo_don_vi.';
        }

        // ---- A. Đơn không hiện trên trang -----------------------------------------------
        $hidden = [];
        $pageYear = isset($in['nam_dang_loc']) ? (int) $in['nam_dang_loc'] : null;
        $shootYears = $rows->map(fn ($r) => (int) substr($r->ngay, 0, 4))->unique()->sort()->values();
        foreach ($rows as $r) {
            $why = [];
            if (!$r->co_xe && (int) $r->phu_thu !== 1) {
                $why[] = 'không có lịch xe đang dùng (chưa xếp xe hoặc lịch xe đã bị hủy) — trang Công nợ chỉ hiện đơn có xe (trừ đơn phụ thu); vào Xếp lịch xếp lại xe thì đơn hiện lại';
            }
            if ($pageYear && (int) substr($r->ngay, 0, 4) !== $pageYear) {
                $why[] = 'trang đang lọc năm ' . $pageYear . ' nhưng đơn chụp năm ' . substr($r->ngay, 0, 4) . ' — chọn năm ' . substr($r->ngay, 0, 4) . ' hoặc "Tất cả"';
            }
            if ($why) {
                $hidden[$r->id] = $why;
            }
        }
        $visible = $rows->reject(fn ($r) => isset($hidden[$r->id]));
        if (!$pageYear && $shootYears->count() > 1) {
            $notes[] = 'Các đơn chụp ở ' . $shootYears->count() . ' năm (' . $shootYears->implode(', ') . '): trang Công nợ lọc theo NĂM CHỤP, nên đang chọn một năm thì chỉ thấy đơn chụp năm đó. '
                . 'Chọn "Tất cả" để thấy đủ (' . $rows->groupBy(fn ($r) => substr($r->ngay, 0, 4))->map->count()->map(fn ($c, $y) => "$y: $c đơn")->implode(', ') . ').';
        }
        if ($visible->count() > self::PAGE_SIZE) {
            $notes[] = 'Có ' . $visible->count() . ' đơn: trang tải ' . self::PAGE_SIZE . ' dòng mỗi lần, phải cuộn xuống cuối bảng cho tải hết rồi mới đếm / dò từng dòng (ô tổng thì luôn tính đủ).';
            $notes[] = 'Trước ngày ' . date('d/m/Y', strtotime(self::PAGING_FIX)) . ' trang có lỗi tải thêm bị SÓT dòng khi nhiều đơn trùng ngày chụp (tổng vẫn tính đủ nên thấy "lệch"). Đã sửa; nếu còn thấy thiếu thì tải lại trang (F5).';
        }
        $dupCars = DB::table('car_ktvs')->whereIn('order_id', $rows->pluck('id'))->where('car_active', 1)
            ->groupBy('order_id')->havingRaw('COUNT(*) > 1')->pluck('order_id');
        if ($dupCars->isNotEmpty()) {
            $notes[] = 'Đơn ' . $dupCars->map(fn ($i) => "#$i")->implode(', ') . ' có HAI lịch xe đang dùng nên hiện 2 dòng trên trang và bị cộng 2 lần vào tổng — báo điều phối hủy bớt một lịch xe.';
        }

        // ---- B. Sai sót từng đơn ---------------------------------------------------------
        $issues = [];
        $add = function ($r, string $code, string $msg) use (&$issues) {
            $issues[$r->id][$code] = $msg;
        };
        $byInvoice = $rows->groupBy(fn ($r) => implode(',', $this->tokens($r->hd)) ?: '-');
        // Cách ghi số HĐ phổ biến nhất của từng hóa đơn (để bắt đơn ghi khác: "0509", "509 ", "509;510")
        $usualRaw = $byInvoice->map(fn ($g) => $g->countBy(fn ($r) => (string) $r->hd)->sortDesc()->keys()->first());
        foreach ($rows as $r) {
            $price = (int) $r->tt;
            $paid = (int) $r->paid;
            $owe = (int) $r->owe;
            $qty = (float) $r->ca;
            $cost = (float) $r->dg;
            $hasInv = $this->tokens($r->hd) || $this->isNone($r->hd);
            $invKey = implode(',', $this->tokens($r->hd));
            $siblingsPaid = $invKey === '' ? 0 : $byInvoice->get($invKey, collect())
                ->filter(fn ($s) => $s->id !== $r->id && ((int) $s->paid > 0 || (int) $s->ast === 1))->count();

            if ($owe !== $price - $paid) {
                $add($r, 'con_no_sai', 'Còn nợ ' . $this->vnd($owe) . ' ≠ Thành tiền − Đã TT = ' . $this->vnd($price - $paid) . '. Sửa lại ô Đã thanh toán (hoặc Thành tiền) cho máy tính lại.');
            }
            if ($price > 0 && $paid === 0 && $siblingsPaid > 0) {
                $add($r, 'chua_nhap_tt', 'CHƯA NHẬP THANH TOÁN trong khi ' . $siblingsPaid . ' đơn cùng hóa đơn đã nhập — nhiều khả năng bị sót khi nhập. Còn nợ ' . $this->vnd($owe) . '.');
            } elseif ($paid > 0 && $paid < $price) {
                $add($r, 'tra_mot_phan', 'Mới trả một phần: ' . $this->vnd($paid) . ' / ' . $this->vnd($price) . ', còn ' . $this->vnd($price - $paid) . '. Nếu khách đã trả đủ thì sửa ô Đã thanh toán (có thể nhập thiếu / gõ nhầm số).');
            }
            if ($paid > $price) {
                $add($r, 'tra_thua', 'Đã TT ' . $this->vnd($paid) . ' LỚN HƠN Thành tiền ' . $this->vnd($price) . ' (thừa ' . $this->vnd($paid - $price) . '): gõ nhầm số, hoặc nhập tiền cả hóa đơn vào một đơn.');
            }
            if ((int) $r->ast === 1 && $owe > 0) {
                $add($r, 'danh_dau_tt_con_no', 'Trạng thái "Đã thanh toán" nhưng còn nợ ' . $this->vnd($owe) . ': lọc theo trạng thái sẽ tưởng đã thu đủ. Nhập đúng số đã trả hoặc chuyển về "Chưa thanh toán".');
            }
            if ((int) $r->ast === 0 && $price > 0 && $paid >= $price) {
                $add($r, 'tra_du_chua_danh_dau', 'Đã trả đủ nhưng trạng thái vẫn "Chưa thanh toán": nhập Ngày TT + Hình thức TT (hoặc chọn trạng thái) cho đúng.');
            }
            if ($paid > 0 && trim((string) $r->ngay_tt) === '') {
                $add($r, 'thieu_ngay_tt', 'Có tiền đã TT nhưng chưa ghi Ngày thanh toán.');
            }
            if ($paid === 0 && trim((string) $r->ngay_tt) !== '' && $price > 0) {
                $add($r, 'ngay_tt_khong_tien', 'Có Ngày thanh toán ' . $r->ngay_tt . ' nhưng ô Đã thanh toán = 0: quên nhập số tiền.');
            }
            if ($qty > 0 && $price === 0 && (int) $r->ast !== 1 && in_array((int) $r->st, [2, 3, 4], true)) {
                $add($r, 'thanh_tien_0', 'Thành tiền = 0 dù có ' . (int) $qty . ' ca' . ($cost > 0 ? ' (ĐG ' . $this->vnd((int) $cost) . ' → đúng ra ' . $this->vnd((int) round($qty * $cost)) . ')' : ' (chưa có đơn giá)') . ': đơn chưa được tính tiền, tổng doanh thu / công nợ bị THIẾU.');
            } elseif (!(int) $r->tron_goi && $cost > 0 && $price > 0 && abs($price - (int) round($qty * $cost)) >= 1000) {
                $add($r, 'thanh_tien_khac', 'Thành tiền ' . $this->vnd($price) . ' ≠ SL × ĐG = ' . (int) $qty . ' × ' . $this->vnd((int) $cost) . ' = ' . $this->vnd((int) round($qty * $cost))
                    . ' (lệch ' . $this->vnd($price - (int) round($qty * $cost)) . '). Có thể giá thỏa thuận / sửa tay; nếu không thì sửa lại.');
            }
            if ($r->qty_from !== null) {
                $add($r, 'so_ca_doi', 'Số ca đổi SAU khi cập nhật doanh thu: tiền vẫn tính theo ' . (int) $r->qty_from . ' ca, số ca thực tế giờ là ' . (int) $qty
                    . '. Bấm biểu tượng cảnh báo ở dòng đơn để "Tính lại tiền" hoặc "Giữ tiền cũ".');
            }
            if ($hasInv && in_array((int) $r->st, [0, 1, 5], true) && !(int) $r->phu_thu) {
                $add($r, 'hd_truoc_so_ca', 'Đã có số HĐ nhưng đơn còn "' . ($status[$r->st] ?? $r->st) . '" (chưa cập nhật số ca thực tế): số ca / tiền có thể chưa phải số cuối.');
            }
            $raw = (string) $r->hd;
            $multi = count($this->tokens($raw)) > 1;
            $odd = $invKey !== '' && $raw !== (string) ($usualRaw[$invKey] ?? $raw);
            if ($multi || $odd || ($numbers && $raw !== trim($raw))) {
                $add($r, 'so_hd_ghi_khac', 'Số HĐ ghi là "' . $raw . '"'
                    . ($multi ? ' (nhiều số trong một ô)' : ($odd ? ' — khác cách ghi của các đơn cùng hóa đơn ("' . $usualRaw[$invKey] . '")' : ' (có khoảng trắng thừa)'))
                    . ': bộ lọc Số HĐ so đúng từng chữ, chọn "' . ($multi ? implode('" hoặc "', $this->tokens($raw)) : ($usualRaw[$invKey] ?? trim($raw))) . '" sẽ KHÔNG ra đơn này. Sửa ô Số HĐ cho giống các đơn khác'
                    . ($multi ? ' (nếu đơn thật sự thuộc 2 hóa đơn thì ghi chú lại để lọc theo từng số)' : '') . '.');
            }
        }

        // Đơn cùng đơn vị, chụp trong cùng đợt với hóa đơn nhưng chưa ghi số HĐ (có thể thuộc hóa đơn này mà quên ghi)
        $maybe = collect();
        if ($numbers) {
            foreach ($rows->groupBy('unit_id') as $unitId => $g) {
                $maybe = $maybe->merge($this->base()->where('o.unit_id', $unitId)
                    ->whereBetween('d.ord_start_day', [$g->min('ngay'), $g->max('ngay')])
                    ->where(fn ($w) => $w->whereNull('a.accountant_number')->orWhere('a.accountant_number', ''))
                    ->whereIn('o.status_id', [2, 3, 4])->where('o.order_price', '>', 0)
                    ->whereNotIn('o.id', $rows->pluck('id'))->get());
            }
        }

        // ---- Tổng --------------------------------------------------------------------------
        $sum = fn (Collection $c) => [
            'so_don' => $c->count(),
            'so_ca' => (int) $c->sum('ca'),
            'thanh_tien' => (int) $c->sum('tt'),
            'da_thanh_toan' => (int) $c->sum('paid'),
            'con_no' => (int) $c->sum('owe'),
            'chiet_khau' => (int) $c->sum('ck'),
        ];
        $total = $sum($rows);
        $field = ['con_no' => 'owe', 'thanh_tien' => 'tt', 'da_thanh_toan' => 'paid', 'so_ca' => 'ca', 'so_don' => null][$in['loai_so'] ?? 'con_no'] ?? 'owe';
        $kind = $in['loai_so'] ?? 'con_no';

        // ---- D. So với con số người dùng --------------------------------------------------
        $compare = [];
        foreach (['con_so_ke_toan' => 'so_nguoi_dung_tinh', 'con_so_tren_trang' => 'so_tren_trang'] as $key => $label) {
            if (!isset($in[$key])) {
                continue;
            }
            $expected = (int) $in[$key];
            $web = $kind === 'so_don' ? $rows->count() : (int) $total[$kind];
            $diff = $web - $expected;
            $compare[$label] = array_filter([
                'loai_so' => $kind,
                'nguoi_dung' => $expected,
                'tool_tinh' => $web,
                'chenh' => $diff,
                'giai_thich' => $diff === 0 ? ['Khớp.'] : $this->explain($diff, $rows, $visible, $hidden, $field, $kind, $total, array_keys($issues)),
            ], fn ($v) => $v !== null);
        }

        // ---- E. So với sổ MISA -----------------------------------------------------------
        $misa = $numbers ? $this->misa($numbers, $rows) : null;

        // ---- Lịch sử sửa gần nhất của đơn có vấn đề -----------------------------------
        $logIds = array_slice(array_keys($issues + $hidden), 0, 15);
        $logs = $this->logs($logIds);

        // ---- Kết quả ----------------------------------------------------------------------
        $orderRow = function ($r) use ($status, $issues, $hidden, $logs, $orderLinks) {
            return array_filter([
                'ma_don' => (int) $r->id,
                'don_vi' => $r->dv,
                'ngay_chup' => date('d/m/Y', strtotime($r->ngay)),
                'so_hd' => $r->hd ?: null,
                'trang_thai_don' => $status[$r->st] ?? (string) $r->st,
                'so_ca' => (int) $r->ca,
                'don_gia' => (int) $r->dg ?: null,
                'thanh_tien' => (int) $r->tt,
                'da_thanh_toan' => (int) $r->paid,
                'con_no' => (int) $r->owe,
                'trang_thai_tt' => (int) $r->ast === 1 ? 'Đã thanh toán' : 'Chưa thanh toán',
                'ngay_tt' => $r->ngay_tt ?: null,
                'hinh_thuc_tt' => $r->ht_tt ?: null,
                'khong_hien_tren_trang' => $hidden[$r->id] ?? null,
                'van_de' => isset($issues[$r->id]) ? array_values($issues[$r->id]) : null,
                'lan_sua_gan_nhat' => $logs[$r->id] ?? null,
                'xem_tren_web' => $orderLinks ? route('order.edit', $r->id) : null,
            ], fn ($v) => $v !== null && $v !== []);
        };
        $problem = $rows->filter(fn ($r) => isset($issues[$r->id]) || isset($hidden[$r->id]))
            ->sortByDesc(fn ($r) => (isset($issues[$r->id]['chua_nhap_tt']) ? 4 : 0) + (isset($hidden[$r->id]) ? 2 : 0) + ((int) $r->owe > 0 ? 1 : 0));
        $counts = collect($issues)->flatMap(fn ($v) => array_keys($v))->countBy()->all();
        if ($hidden) {
            $counts = ['khong_hien_tren_trang' => count($hidden)] + $counts;
        }

        return array_filter([
            'pham_vi' => array_filter([
                'so_hoa_don' => $numbers ? implode(', ', $numbers) . ($year ? " (năm $year)" : '') : null,
                'don_vi' => $units?->implode(', '),
                'ngay_chup' => $from ? date('d/m/Y', strtotime($from)) . ' → ' . date('d/m/Y', strtotime($to)) : null,
                'ma_don' => $ids ?: null,
            ]),
            'tong' => $total,
            'tong_dang_hien_tren_trang' => $hidden ? $sum($visible) : null,
            'nhom_theo_so_hd' => $numbers && $byInvoice->count() > 1 ? $byInvoice->map($sum)->all() : null,
            'nhom_theo_don_vi' => $multiUnit ? $rows->groupBy('dv')->map($sum)->all() : null,
            'so_sanh' => $compare ?: null,
            'dem_van_de' => $counts ?: null,
            'don_co_van_de' => $problem->take(self::LIMIT)->map($orderRow)->values()->all() ?: null,
            'con_nua' => $problem->count() > self::LIMIT ? ($problem->count() - self::LIMIT) . ' đơn có vấn đề nữa không liệt kê' : null,
            'don_cung_dot_chua_ghi_so_hd' => $maybe->isNotEmpty() ? [
                'giai_thich' => 'Cùng đơn vị, chụp trong khoảng ngày của hóa đơn này nhưng ô Số HĐ còn trống — nếu thuộc hóa đơn này thì ghi số HĐ vào (không thì tổng hóa đơn trên web thiếu các đơn này).',
                'don' => $this->brief($maybe, $orderLinks),
                'tong_thanh_tien' => (int) $maybe->sum('tt'),
            ] : null,
            'cung_so_hd_nam_khac' => $otherYears->isNotEmpty() ? [
                'giai_thich' => 'Các đơn này cũng ghi số HĐ trên nhưng là hóa đơn năm khác: KHÔNG tính vào phạm vi. Lọc Số HĐ mà để năm "Tất cả" sẽ thấy lẫn các đơn này.',
                'don' => $this->brief($otherYears, $orderLinks),
            ] : null,
            'so_misa' => $misa,
            'ghi_chu' => $notes ?: null,
            'ket_luan' => !$issues && !$hidden && !$compare ? 'Không thấy sai sót: các đơn trong phạm vi đều hiện trên trang, số liệu đúng công thức.' : null,
            'cach_tinh_tren_trang' => 'Thành tiền đã gồm VAT. Còn nợ = Thành tiền − Đã thanh toán (KHÔNG trừ chiết khấu; chiết khấu là tiền hoa hồng, tính riêng). '
                . 'Trang chỉ hiện đơn có lịch xe đang dùng (hoặc đơn phụ thu), lọc theo năm chụp; ô tổng cộng mọi đơn khớp bộ lọc, kể cả dòng chưa cuộn tới.',
        ], fn ($v) => $v !== null && $v !== []);
    }

    // =====================================================================================

    private function base()
    {
        return DB::table('accountants as a')
            ->join('orders as o', 'o.id', '=', 'a.order_id')
            ->join('order_details as d', 'd.id', '=', 'o.order_detail_id')
            ->join('units as u', 'u.id', '=', 'o.unit_id')
            ->select('o.id', 'o.unit_id', 'u.unit_abbreviation as dv', 'd.ord_start_day as ngay', 'o.status_id as st',
                'o.order_quantity as ca', 'o.order_cost as dg', 'o.order_price as tt', 'o.order_discount as ck', 'o.order_all_in_one as tron_goi',
                'o.order_surcharge as phu_thu', 'o.qty_changed_from as qty_from',
                'a.accountant_number as hd', 'a.accountant_date as ngay_hd', 'a.accountant_amount_paid as paid', 'a.accountant_owe as owe',
                'a.accountant_status as ast', 'a.accountant_day_payment as ngay_tt', 'a.accountant_method as ht_tt',
                DB::raw('EXISTS(SELECT 1 FROM car_ktvs c WHERE c.order_id = o.id AND c.car_active = 1) as co_xe'))
            ->orderBy('d.ord_start_day')->orderBy('o.id');
    }

    /** "509, 510" / "0509;510" → ['509', '510'] */
    private function parseNumbers(string $s): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($t) => ltrim(preg_replace('/\D/', '', $t), '0'),
            preg_split('/[,;\/\s]+/', $s)
        ))));
    }

    /** Các số HĐ trong một ô (bỏ số 0 đầu): "076;82" → ['76', '82'] */
    private function tokens($raw): array
    {
        return $this->parseNumbers((string) $raw);
    }

    private function isNone($raw): bool
    {
        return mb_strtolower(trim((string) $raw), 'UTF-8') === 'không';
    }

    private function units(string $kw): Collection
    {
        return DB::table('units')->where(fn ($w) => $w->where('unit_abbreviation', 'like', "%$kw%")
            ->orWhere('unit_name', 'like', "%$kw%")->orWhere('unit_code', $kw))->pluck('unit_abbreviation', 'id');
    }

    private function period(array $in, ?int $year, bool $byInvoice): array
    {
        $parse = function ($v) {
            $v = trim((string) $v);
            if ($v === '') {
                return null;
            }
            return preg_match('#^\d{1,2}/\d{1,2}/\d{4}$#', $v) ? Carbon::createFromFormat('d/m/Y', $v)->toDateString() : Carbon::parse($v)->toDateString();
        };
        if (!empty($in['tu_ngay']) || !empty($in['den_ngay'])) {
            return [$parse($in['tu_ngay'] ?? '2020-01-01') ?? '2020-01-01', $parse($in['den_ngay'] ?? '') ?? now()->toDateString()];
        }
        if (!empty($in['thang'])) {
            $y = $year ?? now()->year;
            $m = Carbon::create($y, (int) $in['thang'], 1);
            return [$m->toDateString(), $m->copy()->endOfMonth()->toDateString()];
        }

        return [null, null];
    }

    /** Tìm đơn / cặp đơn / nhóm đơn có số đúng bằng phần chênh */
    private function explain(int $diff, Collection $rows, Collection $visible, array $hidden, ?string $field, string $kind, array $total, array $issueIds = []): array
    {
        $abs = abs($diff);
        $out = [];
        $fmt = fn ($v) => $kind === 'so_ca' || $kind === 'so_don' ? number_format($v, 0, ',', '.') : $this->vnd($v);
        $label = ['con_no' => 'Còn nợ', 'thanh_tien' => 'Thành tiền', 'da_thanh_toan' => 'Đã thanh toán', 'so_ca' => 'số ca', 'so_don' => 'số đơn'][$kind] ?? $kind;
        $out[] = 'Web ' . ($diff > 0 ? 'nhiều hơn' : 'ít hơn') . ' số người dùng ' . $fmt($abs) . '.';

        if ($kind === 'so_don') {
            if ($hidden && count($hidden) === $abs) {
                $out[] = 'Đúng bằng số đơn KHÔNG HIỆN trên trang (' . implode(', ', array_map(fn ($i) => "#$i", array_keys($hidden))) . ') — xem khong_hien_tren_trang.';
            }
            $out[] = 'Nếu đếm trên trang: cuộn xuống cuối bảng cho tải hết (30 dòng / lần) rồi đếm lại; đơn có 2 số HĐ trong một ô chỉ ra khi chọn đúng chuỗi đó.';
            return $out;
        }
        $vals = $rows->map(fn ($r) => ['id' => (int) $r->id, 'v' => (int) $r->{$field}])->filter(fn ($x) => $x['v'] !== 0)->values();

        $single = $vals->filter(fn ($x) => abs($x['v']) === $abs);
        foreach ($single as $x) {
            $out[] = 'Đúng bằng ' . $label . ' của đơn #' . $x['id'] . ' (' . $fmt($x['v']) . ')' . (isset($hidden[$x['id']]) ? ' — đơn này KHÔNG HIỆN trên trang' : '') . '.';
        }
        if ($single->isEmpty() && $vals->count() <= 300) {
            $found = 0;
            for ($i = 0; $i < $vals->count() && $found < 3; $i++) {
                for ($j = $i + 1; $j < $vals->count() && $found < 3; $j++) {
                    if (abs($vals[$i]['v'] + $vals[$j]['v']) === $abs) {
                        $out[] = 'Đúng bằng tổng hai đơn #' . $vals[$i]['id'] . ' + #' . $vals[$j]['id'] . ' (' . $fmt($vals[$i]['v']) . ' + ' . $fmt($vals[$j]['v']) . ').';
                        $found++;
                    }
                }
            }
        }
        // Nhiều lỗi cộng lại: phần chênh = tổng của đúng các đơn có vấn đề / các đơn còn giá trị ≠ 0
        $sumList = function (Collection $c) use ($fmt) {
            return $c->map(fn ($x) => '#' . $x['id'] . ' ' . $fmt($x['v']))->implode(' + ');
        };
        if ($single->isEmpty()) {
            $bad = $vals->filter(fn ($x) => in_array($x['id'], $issueIds, true) || isset($hidden[$x['id']]));
            if ($bad->count() > 1 && abs($bad->sum('v')) === $abs) {
                $out[] = 'Phần chênh = tổng ' . $label . ' của các đơn có vấn đề: ' . $sumList($bad) . ' — xử lý từng đơn trong don_co_van_de là hết lệch.';
            } elseif ($vals->count() > 1 && $vals->count() <= 15 && abs($vals->sum('v')) === $abs) {
                $out[] = 'Phần chênh = tổng ' . $label . ' của ' . $vals->count() . ' đơn còn số: ' . $sumList($vals) . '.';
            }
        }
        if ($hidden) {
            $h = (int) $rows->filter(fn ($r) => isset($hidden[$r->id]))->sum($field);
            if ($h !== 0 && abs($h - $abs) <= 1000) {
                $out[] = 'Đúng bằng tổng các đơn KHÔNG HIỆN trên trang (' . $fmt($h) . ').';
            }
        }
        if (in_array($kind, ['thanh_tien', 'con_no', 'da_thanh_toan'], true)) {
            $base = (int) $total[$kind];
            $vat = $base - (int) round($base / 1.1);
            if ($vat > 0 && abs($vat - $abs) <= 1000) {
                $out[] = 'Gần đúng bằng tiền VAT 10% của tổng (' . $this->vnd($vat) . '): một bên tính CÓ VAT, một bên CHƯA VAT (Thành tiền trên web đã gồm VAT).';
            }
            if ($total['chiet_khau'] > 0 && abs($total['chiet_khau'] - $abs) <= 1000) {
                $out[] = 'Gần đúng bằng tổng chiết khấu (' . $this->vnd($total['chiet_khau']) . '): Còn nợ trên web KHÔNG trừ chiết khấu; khách chuyển khoản đã trừ chiết khấu thì phải ghi nhận khác.';
            }
            $flagged = $rows->filter(fn ($r) => $r->qty_from !== null);
            $qtyDiff = (int) $flagged->sum(fn ($r) => ((float) $r->ca - (float) $r->qty_from) * (float) $r->dg);
            if ($qtyDiff !== 0 && abs(abs($qtyDiff) - $abs) <= 1000) {
                $out[] = 'Đúng bằng phần tiền của số ca đổi sau khi cập nhật doanh thu (' . $this->vnd($qtyDiff) . ').';
            }
        }
        if ($kind === 'so_ca') {
            $flagged = $rows->filter(fn ($r) => $r->qty_from !== null);
            $d = (int) $flagged->sum(fn ($r) => (float) $r->ca - (float) $r->qty_from);
            if ($d !== 0 && abs($d) === $abs) {
                $out[] = 'Đúng bằng số ca đổi sau khi cập nhật doanh thu (' . $d . ' ca) ở các đơn ' . $flagged->pluck('id')->map(fn ($i) => "#$i")->implode(', ') . '.';
            }
            $out[] = 'Lệch tổng số ca theo THÁNG giữa Lịch Kết quả và Công nợ thì dùng doi_chieu_so_ca.';
        }
        if (count($out) === 1) {
            $out[] = 'Không tìm thấy đơn / cặp đơn nào đúng bằng phần chênh. Xem don_co_van_de; hỏi người dùng con số của họ lấy từ đâu (MISA, sao kê, Excel) và phạm vi (năm, đơn vị, có tính đơn phụ thu / siêu âm không).';
        }

        return $out;
    }

    /** Tổng tiền hóa đơn trên sổ MISA (131 → 511x + 3331x) so với tổng Thành tiền trên web */
    private function misa(array $numbers, Collection $rows): ?array
    {
        if (!\Schema::hasTable('acc_journal_entries')) {
            return null;
        }
        $end = DB::table('acc_journal_entries')->max(DB::raw('COALESCE(doc_date, posted_on)'));
        $out = [];
        foreach ($numbers as $n) {
            $web = $rows->filter(fn ($r) => in_array($n, $this->tokens($r->hd), true));
            if ($web->isEmpty()) {
                continue;
            }
            $date = $web->pluck('ngay_hd')->filter()->min();
            $y = (int) substr((string) ($date ?: $web->min('ngay')), 0, 4);
            if (!$end || ($date && $date > $end)) {
                $out[$n] = 'Sổ MISA trên web mới đến ' . ($end ? date('d/m/Y', strtotime($end)) : '—') . ', chưa có hóa đơn này để so.';
                continue;
            }
            $m = DB::table('acc_journal_entries')->where('debit_account', 'like', '131%')
                ->where(fn ($w) => $w->where('credit_account', 'like', '511%')->orWhere('credit_account', 'like', '3331%'))
                ->whereYear(DB::raw('COALESCE(doc_date, posted_on)'), $y)
                ->whereRaw("TRIM(LEADING '0' FROM invoice_no) = ?", [$n])->get(['amount', 'description']);
            $webSum = (int) $web->sum('tt');
            $shared = $web->filter(fn ($r) => count($this->tokens($r->hd)) > 1)->pluck('id');
            $misaSum = (int) round($m->sum('amount'));
            $out[$n] = $m->isEmpty()
                ? 'Không thấy hóa đơn ' . $n . '/' . $y . ' trên sổ MISA (chưa hạch toán, hoặc số / năm trên web ghi sai).'
                : array_filter([
                    'web' => $webSum, 'misa' => $misaSum, 'chenh' => $webSum - $misaSum,
                    'dien_giai_misa' => mb_strimwidth((string) $m->first()->description, 0, 120, '…'),
                    'ghi_chu' => $shared->isNotEmpty()
                        ? 'Đơn ' . $shared->map(fn ($i) => "#$i")->implode(', ') . ' ghi nhiều số HĐ trong một ô nên cả Thành tiền bị tính vào hóa đơn này — so với MISA không chính xác.'
                        : (abs($webSum - $misaSum) > 1000 ? 'Tổng Thành tiền trên web khác số tiền hóa đơn trên MISA: thiếu / thừa đơn gắn số HĐ này, hoặc giá trên web khác hóa đơn (kiểm tra don_cung_dot_chua_ghi_so_hd).' : null),
                ]);
        }

        return $out ?: null;
    }

    /** 3 lần sửa gần nhất của mỗi đơn (nhật ký thao tác) */
    private function logs(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $rows = DB::table('activity_logs')->whereRaw('summary REGEXP ?', ['#' . (int) $id . '([^0-9]|$)'])
                ->whereIn('area', ['cong_no', 'don_hang', 'ket_qua', 'lich_xe', 'tro_ly_ai'])->whereIn('action', ['sua', 'them', 'xoa'])->orderByDesc('id')->limit(3)->get(['created_at', 'user_name', 'summary', 'changes']);
            if ($rows->isNotEmpty()) {
                $out[$id] = $rows->map(fn ($r) => date('d/m/Y H:i', strtotime($r->created_at)) . ' ' . $r->user_name . ': '
                    . mb_strimwidth(preg_replace('/\s+/', ' ', (string) $r->changes) ?: (string) $r->summary, 0, 140, '…'))->all();
            }
        }

        return $out;
    }

    private function brief(Collection $rows, bool $orderLinks): array
    {
        return $rows->take(20)->map(fn ($r) => array_filter([
            'ma_don' => (int) $r->id, 'don_vi' => $r->dv, 'ngay_chup' => date('d/m/Y', strtotime($r->ngay)), 'so_hd' => $r->hd ?: null,
            'ngay_hd' => $r->ngay_hd ? date('d/m/Y', strtotime($r->ngay_hd)) : null,
            'thanh_tien' => (int) $r->tt, 'con_no' => (int) $r->owe,
            'xem_tren_web' => $orderLinks ? route('order.edit', $r->id) : null,
        ], fn ($v) => $v !== null))->values()->all();
    }

    private function vnd(int $v): string
    {
        return number_format($v, 0, ',', '.') . ' đ';
    }
}
