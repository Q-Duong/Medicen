<?php

namespace App\Services\Accounting;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tiền X-quang đã thu theo THÁNG CỦA Ô "NGÀY THANH TOÁN" trên trang Công nợ (kế toán chốt 10/12/2026:
 * "lấy gốc là ngày thu tiền, tháng nào thì nhập vào tháng đó") — cho dòng XQ của Báo cáo thu chi.
 *
 * - Số tiền = ô "Đã thanh toán" của đơn, cả HDB / AGRI / VCB chú Lộc / tiền mặt.
 * - Nhóm: 'yd' = BV ĐHYD CS1 + CS2, 'le' = mọi đơn vị còn lại.
 * - Ô ngày TT gõ không đúng ngày (vd "21/10/026", "2025-08-21+30", "cấn trong CK") thì không xếp được vào tháng nào:
 *   trả về trong unreadable() để báo kế toán sửa.
 */
class XqCollections
{
    public const GROUPS = ['yd' => 'BV ĐHYD CS1 + CS2', 'le' => 'Khách lẻ (mọi đơn vị khác)'];

    private ?Collection $rows = null;

    /** Ngày trong ô Ngày TT: "2026-12-09" hoặc "9/12/2026"; chuỗi khác (thiếu số, kèm chữ) thì null */
    public static function parseDate($v): ?Carbon
    {
        $v = trim((string) $v);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $v, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $v, $m)) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }

        return $y >= 2000 && checkdate($mo, $d, $y) ? Carbon::create($y, $mo, $d)->startOfDay() : null;
    }

    /** Các đơn đã thu tiền trong tháng (theo ngày TT), mới nhất trước */
    public function forMonth(int $year, int $month, ?string $group = null): Collection
    {
        return $this->rows()->filter(fn ($r) => $r->ngay && $r->ngay->year === $year && $r->ngay->month === $month
            && ($group === null || $r->nhom === $group))->sortByDesc('ngay')->values();
    }

    /** Tổng tiền + ngày thu gần nhất trong tháng */
    public function total(int $year, int $month, string $group): array
    {
        $rows = $this->forMonth($year, $month, $group);

        return ['amount' => (int) $rows->sum('paid'), 'last' => $rows->max('ngay'), 'count' => $rows->count()];
    }

    /** Đơn có tiền đã thanh toán nhưng ô Ngày TT trống / gõ sai, không xếp được vào tháng */
    public function unreadable(): Collection
    {
        return $this->rows()->filter(fn ($r) => !$r->ngay)->values();
    }

    private function rows(): Collection
    {
        return $this->rows ??= DB::table('accountants as a')
            ->join('orders as o', 'o.id', '=', 'a.order_id')
            ->join('units as u', 'u.id', '=', 'o.unit_id')
            ->join('order_details as d', 'd.id', '=', 'o.order_detail_id')
            ->where('a.accountant_amount_paid', '>', 0)
            ->get(['o.id', 'u.unit_abbreviation as dv', 'd.ord_start_day as ngay_chup', 'a.accountant_number as hd',
                'a.accountant_amount_paid as paid', 'a.accountant_day_payment as ngay_raw', 'a.accountant_method as ht'])
            ->map(function ($r) {
                $r->paid = (int) $r->paid;
                $r->ngay = self::parseDate($r->ngay_raw);
                $r->nhom = str_contains(mb_strtoupper((string) $r->dv, 'UTF-8'), 'ĐHYD') ? 'yd' : 'le';
                return $r;
            });
    }
}
