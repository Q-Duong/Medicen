<?php

namespace App\Services\Claude\Tools;

use App\Models\Accountant;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Tool "doi_chieu_so_ca" (Trợ lý Sales + Kế toán): vì sao tổng số ca của một tháng trên Lịch Kết quả lệch với trang Công nợ.
 *
 * Hai tổng tính khác nhau:
 * - Lịch Kết quả (ScheduleController::calculateStatistics trên Accountant::getStatistics): đơn có ngày bắt đầu VÀ kết thúc trong tháng,
 *   trạng thái 2 / 3 / 4, bỏ siêu âm, bỏ đơn phụ thu.
 * - Công nợ (Accountant::getAccountantByFilter, lọc ngày chụp trong tháng): đơn đang có lịch xe hoặc đơn phụ thu, MỌI trạng thái, cả siêu âm.
 * Tool so từng đơn giữa hai bên và nêu lý do (vd đơn đã điền kết quả nhưng còn "chưa cập nhật số ca" vì bị hủy rồi xếp lại xe — đơn #3487, 11/2026).
 */
class CaseCountCheckTool
{
    /** Giống ScheduleController::calculateStatistics: siêu âm không cộng vào tổng số ca của lịch */
    private const ULTRASOUND = ['Siêu âm Bụng, Giáp, Vú, Tử Cung, Buồng trứng', 'Siêu âm Tim', 'Siêu âm ĐMC, Mạch Máu Chi Dưới'];

    private const LIMIT = 80;

    public static function definition(): array
    {
        return [
            'name' => 'doi_chieu_so_ca',
            'description' => 'Đối chiếu TỔNG SỐ CA của một tháng giữa Lịch Kết quả (lịch Sales / Kết quả) và trang Công nợ, chỉ ra TỪNG ĐƠN làm lệch và lý do: '
                . 'đơn chưa cập nhật số ca (trạng thái 1 — kèm dấu hiệu đã điền kết quả nhưng bị hủy / xếp lại xe làm trạng thái về 1), siêu âm (lịch không cộng), '
                . 'đơn phụ thu (lịch không cộng), đơn kéo dài sang tháng khác, đơn chưa có lịch xe (không hiện ở Công nợ). '
                . 'Gọi khi người dùng hỏi "sao tổng số ca công nợ lệch với lịch kết quả", "đơn nào làm lệch số ca tháng…". Hỏi "chỉ tính X-quang, không tính siêu âm" thì ghi chi_x_quang = true.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'thang' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12, 'description' => 'Tháng cần đối chiếu (mặc định tháng trước nếu hôm nay ≤ ngày 10, còn lại tháng này)'],
                    'nam' => ['type' => 'integer', 'description' => 'Năm (mặc định năm của tháng đó)'],
                    'chi_x_quang' => ['type' => 'boolean', 'description' => "true khi người dùng muốn chỉ tính đơn X-quang, không tính siêu âm (\"chỉ X-quang\", \"bỏ siêu âm\"): tổng Công nợ cũng bỏ siêu âm để so cùng phạm vi với Lịch Kết quả"],
                ],
                'additionalProperties' => false,
            ],
        ];
    }

    /** @param bool $orderLinks false = không kèm link sửa đơn (Trợ lý Kết quả không vào được trang đơn hàng) */
    public function call(array $in, bool $orderLinks = true): array
    {
        $ref = now()->day <= 10 ? now()->subMonthNoOverflow() : now();
        $month = (int) ($in['thang'] ?? $ref->month);
        $year = (int) ($in['nam'] ?? $ref->year);
        if ($month < 1 || $month > 12 || $year < 2020 || $year > 2100) {
            throw new \InvalidArgumentException('Tháng / năm không hợp lệ.');
        }
        $from = Carbon::create($year, $month, 1)->toDateString();
        $to = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();
        $xrayOnly = !empty($in["chi_x_quang"]);

        // Lịch Kết quả: đúng cách trang lịch cộng tổng số ca
        $schedule = Accountant::getStatistics($from, $to);
        $scheduleIds = Accountant::join('orders', 'orders.id', '=', 'accountants.order_id')
            ->join('order_details', 'order_details.id', '=', 'orders.order_detail_id')
            ->whereBetween('order_details.ord_start_day', [$from, $to])
            ->whereBetween('order_details.ord_end_day', [$from, $to])
            ->where(fn ($q) => $q->where('orders.order_surcharge', 0)->orWhereNull('orders.order_surcharge'))
            ->whereIn('orders.status_id', [2, 3, 4])
            ->whereNotIn('order_details.ord_select', self::ULTRASOUND)
            ->pluck('orders.order_quantity', 'orders.id');
        $scheduleTotal = $schedule->filter(fn ($s) => in_array((int) $s->status_id, [2, 3, 4], true) && !in_array($s->ord_select, self::ULTRASOUND, true))
            ->sum('order_quantity');

        // Công nợ: đơn hiện trên trang Công nợ, ngày chụp (bắt đầu) trong tháng
        $debt = Accountant::getAccountantByFilter(['year' => $year, 'type' => 'all'])
            ->whereBetween('order_details.ord_start_day', [$from, $to])
            ->select('orders.id', 'orders.order_quantity', 'orders.order_quantity_draft', 'orders.status_id', 'orders.order_surcharge', 'orders.order_updated',
                'order_details.ord_select', 'order_details.ord_start_day', 'order_details.ord_end_day', 'order_details.ord_cty_name',
                'units.unit_abbreviation', 'units.unit_name', 'car_ktvs.car_name')
            ->get()->unique('id')->keyBy('id');
        $debtAll = (int) $debt->sum('order_quantity');
        if ($xrayOnly) {
            // Chỉ X-quang: bỏ siêu âm khỏi tổng Công nợ (Lịch Kết quả vốn không cộng siêu âm)
            $debt = $debt->reject(fn ($o) => in_array($o->ord_select, self::ULTRASOUND, true));
        }
        $debtTotal = (int) $debt->sum('order_quantity');

        $status = DB::table('status')->pluck('status_name', 'id');
        $groups = [];
        $add = function (string $key, string $reason, $o, int $qty) use (&$groups, $status) {
            if ($qty === 0) {
                return;   // đơn 0 ca không làm lệch tổng
            }
            $groups[$key]['ly_do'] ??= $reason;
            $groups[$key]['so_ca'] = ($groups[$key]['so_ca'] ?? 0) + $qty;
            $groups[$key]['so_don'] = ($groups[$key]['so_don'] ?? 0) + 1;
            $groups[$key]['_orders'][] = [$o, $qty, $status[$o->status_id] ?? (string) $o->status_id];
        };

        // Có ở Công nợ, lịch không cộng
        foreach ($debt as $id => $o) {
            if ($scheduleIds->has($id)) {
                continue;
            }
            $q = (int) $o->order_quantity;
            if ((int) $o->order_surcharge === 1) {
                $add('phu_thu', 'Đơn phụ thu: Công nợ có, lịch không cộng (đơn phụ thu không hiện trên lịch).', $o, $q);
            } elseif (in_array($o->ord_select, self::ULTRASOUND, true)) {
                $add('sieu_am', 'Siêu âm: Công nợ cộng, tổng số ca của lịch không cộng siêu âm.', $o, $q);
            } elseif ($o->ord_end_day && $o->ord_end_day > $to) {
                $add('keo_dai', 'Đơn kéo dài sang tháng sau: Công nợ tính theo ngày bắt đầu, lịch chỉ cộng đơn bắt đầu và kết thúc trong tháng.', $o, $q);
            } elseif (!in_array((int) $o->status_id, [2, 3, 4], true)) {
                $add('chua_cap_nhat', 'Đơn chưa ở trạng thái Đã cập nhật số ca (2) / chốt (3) / doanh thu (4): Công nợ có, lịch chưa cộng. '
                    . 'Kết quả bấm Cập nhật ở Lịch Kết quả thì đơn lên trạng thái 2.', $o, $q);
            } else {
                $add('khac', 'Lý do khác (xem từng đơn).', $o, $q);
            }
        }

        // Lịch có cộng, Công nợ không có (thường do đơn chưa có / bị hủy lịch xe)
        $missing = $scheduleIds->keys()->diff($debt->keys());
        if ($missing->isNotEmpty()) {
            $rows = DB::table('orders')->join('order_details', 'order_details.id', '=', 'orders.order_detail_id')
                ->leftJoin('units', 'units.id', '=', 'orders.unit_id')
                ->whereIn('orders.id', $missing)
                ->get(['orders.id', 'orders.order_quantity', 'orders.order_quantity_draft', 'orders.status_id', 'orders.order_surcharge', 'orders.order_updated',
                    'order_details.ord_select', 'order_details.ord_start_day', 'order_details.ord_end_day', 'order_details.ord_cty_name',
                    'units.unit_abbreviation', 'units.unit_name', DB::raw('NULL as car_name')]);
            foreach ($rows as $o) {
                $add('khong_co_xe', 'Lịch có cộng nhưng Công nợ không hiện: đơn không có lịch xe đang dùng (chưa xếp hoặc đã hủy lịch xe).', $o, -(int) $o->order_quantity);
            }
        }

        // Lịch sử chỉnh sửa của đơn chưa cập nhật số ca: đã điền kết quả chưa, có bị hủy / xếp lại xe sau đó không
        $pendingIds = collect($groups['chua_cap_nhat']['_orders'] ?? [])->map(fn ($r) => $r[0]->id)->all();
        $history = $pendingIds ? DB::table('history_edits')->whereIn('order_id', $pendingIds)->orderBy('id')
            ->get(['order_id', 'user_name', 'history_action', 'created_at'])->groupBy('order_id') : collect();

        $d = fn ($v) => $v ? date('d/m/Y', strtotime($v)) : null;
        $out = [];
        foreach ($groups as $key => $g) {
            usort($g['_orders'], fn ($a, $b) => strcmp((string) $a[0]->ord_start_day, (string) $b[0]->ord_start_day));
            $orders = array_map(function ($r) use ($d, $history, $key, $orderLinks) {
                [$o, $qty, $st] = $r;
                $row = array_filter([
                    'ma_don' => (int) $o->id,
                    'don_vi' => trim(($o->unit_abbreviation ?? '') . ' — ' . ($o->unit_name ?? ''), ' —'),
                    'cong_ty' => $o->ord_cty_name ?: null,
                    'ngay_chup' => $d($o->ord_start_day) . ($o->ord_end_day && $o->ord_end_day !== $o->ord_start_day ? ' → ' . $d($o->ord_end_day) : ''),
                    'dich_vu' => $o->ord_select,
                    'trang_thai' => $st,
                    'so_ca' => (int) $o->order_quantity,
                    'so_ca_ktv_bao' => (int) $o->order_quantity_draft ?: null,
                    'xe' => $o->car_name ?: null,
                    'xem_tren_web' => $orderLinks ? route('order.edit', $o->id) : null,
                ], fn ($v) => $v !== null && $v !== '');
                if ($key === 'chua_cap_nhat') {
                    $h = collect($history->get($o->id, []));
                    $filled = $h->filter(fn ($x) => str_contains((string) $x->history_action, 'Chỉnh sửa lịch chi tiết'))->last();
                    $resched = $h->filter(fn ($x) => preg_match('/Hủy lịch|Xếp lịch/u', (string) $x->history_action))
                        ->filter(fn ($x) => $filled && $x->created_at > $filled->created_at)->values();
                    if ((int) $o->order_updated === 1 || $filled) {
                        $row['dau_hieu'] = 'ĐÃ điền kết quả ở Lịch Kết quả'
                            . ($filled ? ' (' . $d($filled->created_at) . ' ' . substr((string) $filled->created_at, 11, 5) . ', ' . $filled->user_name . ')' : '')
                            . ($resched->isNotEmpty()
                                ? ' nhưng SAU ĐÓ lịch xe bị hủy / xếp lại (' . $resched->map(fn ($x) => $d($x->created_at) . ' ' . substr((string) $x->created_at, 11, 5) . ' ' . $x->user_name . ': ' . mb_strimwidth($x->history_action, 0, 70, '…'))->implode('; ')
                                    . ') làm trạng thái về 1 (lỗi đã sửa 07/12/2026). Chỉ cần mở đơn ở Lịch Kết quả bấm Cập nhật lại.'
                                : ' mà trạng thái vẫn 1. Mở đơn ở Lịch Kết quả bấm Cập nhật lại.');
                    } else {
                        $row['dau_hieu'] = 'Chưa điền kết quả ở Lịch Kết quả (chưa bấm Cập nhật).';
                    }
                    $row['lich_su_gan_nhat'] = $h->take(-4)->map(fn ($x) => $d($x->created_at) . ' ' . substr((string) $x->created_at, 11, 5) . ' ' . $x->user_name . ': ' . mb_strimwidth($x->history_action, 0, 80, '…'))->values()->all() ?: null;
                    $row = array_filter($row, fn ($v) => $v !== null);
                }

                return $row;
            }, array_slice($g['_orders'], 0, self::LIMIT));
            $out[$key] = array_filter([
                'ly_do' => $g['ly_do'],
                'so_don' => $g['so_don'],
                'so_ca_lech' => $g['so_ca'],
                'don' => $orders,
                'con_nua' => $g['so_don'] > self::LIMIT ? ($g['so_don'] - self::LIMIT) . ' đơn nữa không liệt kê' : null,
            ], fn ($v) => $v !== null);
        }

        $explained = array_sum(array_column($out, 'so_ca_lech'));
        $nonUltrasound = $explained - ($out['sieu_am']['so_ca_lech'] ?? 0);

        return array_filter([
            'thang' => sprintf('%02d/%d', $month, $year),
            'pham_vi' => $xrayOnly ? 'Chỉ X-quang (cả hai tổng đều không tính siêu âm)' : 'Tổng Công nợ có cả siêu âm, Lịch Kết quả không tính siêu âm',
            'tong_lich_ket_qua' => (int) $scheduleTotal,
            'tong_cong_no' => $debtTotal,
            'tong_cong_no_co_sieu_am' => $xrayOnly ? (int) $debtAll : null,
            'chenh_lech' => $debtTotal - (int) $scheduleTotal,
            'chenh_lech_khong_tinh_sieu_am' => $xrayOnly ? null : $nonUltrasound,
            'chenh_lech_giai_thich_duoc' => $explained,
            'cach_tinh' => [
                'lich_ket_qua' => 'Đơn có ngày bắt đầu và kết thúc trong tháng, trạng thái 2 / 3 / 4, không tính siêu âm, không tính đơn phụ thu.',
                'cong_no' => 'Đơn đang có lịch xe hoặc đơn phụ thu, ngày bắt đầu trong tháng, mọi trạng thái'
                    . ($xrayOnly ? ', đã bỏ các đơn siêu âm.' : ', có cả siêu âm (cột Số ca trên trang Công nợ, lọc theo ngày chụp).'),
            ],
            'nhom_lech' => $out ?: null,
            'mo_lich_ket_qua' => route('schedules.results.index'),
            'ghi_chu' => $out ? null : 'Hai tổng khớp, không có đơn lệch.',
        ], fn ($v) => $v !== null);
    }
}
