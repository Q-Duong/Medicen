<?php

namespace App\Services\Activity;

use App\Models\ActivityLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Báo việc đáng chú ý trong nhật ký hoạt động qua email (lệnh activity:alerts, người nhận config('activity.alert_to')):
 *  - Báo ngay (mỗi 5 phút, chỉ dòng mới): xóa đơn, sửa tiền lớn, sửa tiền đơn đã xuất hóa đơn, đăng nhập sai liên tiếp.
 *  - Tổng hợp cuối ngày: mọi việc "đáng chú ý" trong ngày (xóa, sửa tiền lớn, đơn đã xuất HĐ, ngoài giờ, đăng nhập sai,
 *    IP mới, thao tác lỗi, việc qua trợ lý AI) theo từng người.
 */
class ActivityAlerts
{
    /** Ô tiền ảnh hưởng tới hóa đơn đã xuất */
    public const INVOICE_MONEY = ['Đơn giá', 'Thành tiền', 'Chiết khấu', 'VAT', '% chiết khấu', 'Thành tiền CK', 'Trọn gói'];

    /** Nhãn thay đổi bỏ tiền tố "Đơn #… · " và hậu tố " (công nợ)" */
    public static function baseLabel(string $field): string
    {
        $l = trim(preg_replace('/^.*· /u', '', $field));

        return trim(preg_replace('/ \(.*\)$/u', '', $l));
    }

    /** Dòng sửa tiền (không phải thêm mới) của đơn đã có số hóa đơn: trả về các mã đơn, rỗng nếu không */
    public static function invoicedMoneyEdit(ActivityLog $log): array
    {
        if ($log->action !== 'sua' || !$log->changes) {
            return [];
        }
        $money = false;
        foreach ((array) $log->changes as $field => $pair) {
            [$old, $new] = array_pad((array) $pair, 2, null);
            if (in_array(self::baseLabel((string) $field), self::INVOICE_MONEY, true) && (string) $old !== '' && (string) $old !== (string) $new) {
                $money = true;
                break;
            }
        }
        if (!$money) {
            return [];
        }
        preg_match_all('/#(\d+)/u', $log->summary . ' ' . implode(' ', array_keys((array) $log->changes)), $m);
        $ids = array_values(array_unique(array_map('intval', $m[1] ?? [])));
        if (!$ids) {
            return [];
        }

        return DB::table('accountants')->whereIn('order_id', $ids)->whereNotNull('accountant_number')->where('accountant_number', '!=', '')
            ->pluck('order_id')->map(fn ($v) => (int) $v)->all();
    }

    /** Sửa tiền từ big_money trở lên (cùng cách tính "Sửa tiền lớn" của nhật ký) */
    public static function bigMoney(ActivityLog $log): ?string
    {
        $limit = (int) config('activity.big_money', 5000000);
        foreach ((array) $log->changes as $field => $pair) {
            $label = self::baseLabel((string) $field);
            [$old, $new] = array_pad((array) $pair, 2, null);
            $o = str_replace('.', '', (string) $old);
            $n = str_replace('.', '', (string) $new);
            if (in_array($label, ['Đơn giá', 'Thành tiền', 'Chiết khấu', 'Đã thanh toán', 'Còn nợ', 'Thành tiền CK', 'Lợi nhuận'], true)
                && is_numeric($o) && is_numeric($n) && abs((float) $n - (float) $o) >= $limit) {
                return $label;
            }
        }

        return null;
    }

    /** Lý do phải báo ngay của một dòng nhật ký (rỗng = không khẩn) */
    public function urgentReasons(ActivityLog $log): array
    {
        $out = [];
        if ($log->action === 'xoa' && in_array($log->route, ['order.destroy'], true)) {
            $out[] = 'Xóa đơn hàng';
        }
        if ($log->action === 'sua' && ($label = self::bigMoney($log))) {
            $out[] = 'Sửa tiền lớn (' . $label . ')';
        }
        if ($ids = self::invoicedMoneyEdit($log)) {
            $out[] = 'Sửa tiền đơn đã xuất hóa đơn (#' . implode(', #', $ids) . ')';
        }

        return $out;
    }

    /**
     * Các dòng mới (id > $afterId) cần báo ngay, kèm đăng nhập sai từ 3 lần / 15 phút của cùng một tài khoản.
     *
     * @return array{items: array, last_id: int}
     */
    public function urgentSince(int $afterId): array
    {
        $logs = ActivityLog::where('id', '>', $afterId)->orderBy('id')->limit(2000)->get();
        $items = [];
        $failGroups = [];
        foreach ($logs as $log) {
            if ($log->action === 'dang_nhap_sai') {
                $failGroups[mb_strtolower((string) $log->summary)][] = $log;
                continue;
            }
            if ($reasons = $this->urgentReasons($log)) {
                $items[] = $this->item($log, $reasons);
            }
        }
        foreach ($failGroups as $group) {
            $last = end($group);
            $count = ActivityLog::where('action', 'dang_nhap_sai')->where('summary', $last->summary)
                ->where('created_at', '>=', $last->created_at->copy()->subMinutes(15))->where('created_at', '<=', $last->created_at)->count();
            if ($count >= 3) {
                $items[] = $this->item($last, ['Đăng nhập sai ' . $count . ' lần trong 15 phút' . ($last->ip ? ' (IP ' . $last->ip . ')' : '')]);
            }
        }

        return ['items' => $items, 'last_id' => (int) ($logs->last()?->id ?? $afterId)];
    }

    /** Việc đáng chú ý trong một ngày, theo người (từ ActivityTimeline, loại "bat_thuong") */
    public function daily(Carbon $day): array
    {
        $viewer = User::active()->where('role', 0)->orderBy('id')->first();
        $timeline = app(ActivityTimeline::class);
        $r = $timeline->build($viewer, $day->copy()->startOfDay(), $day->copy()->endOfDay(), ['loai' => 'bat_thuong'], 300);
        $people = collect($r['nguoi'])->filter(fn ($p) => !empty($p['dong_thoi_gian']))->map(fn ($p) => [
            'nguoi' => $p['nguoi'],
            'viec' => array_map(fn ($it) => [
                'luc' => substr((string) ($it['luc'] ?? ''), -5),
                'trang' => $it['trang'] ?? '',
                'viec' => $it['viec'] ?? '',
                'chu_y' => $it['chu_y'] ?? [],
                'thay_doi' => array_slice($it['thay_doi'] ?? [], 0, 8),
            ], $p['dong_thoi_gian']),
        ])->values();
        $counts = [];
        foreach ($people as $p) {
            foreach ($p['viec'] as $v) {
                foreach ($v['chu_y'] as $c) {
                    $k = preg_replace('/ \(.*$/u', '', $c);
                    $counts[$k] = ($counts[$k] ?? 0) + 1;
                }
            }
        }
        arsort($counts);

        // Nhật ký trao đổi khách ↔ đơn hàng còn lệch tới cuối ngày
        $gaps = app(\App\Services\Sales\SalesBookingGaps::class)->list();

        return ['people' => $people->all(), 'counts' => $counts, 'gaps' => $gaps];
    }

    private function item(ActivityLog $log, array $reasons): array
    {
        return [
            'luc' => $log->created_at->format('H:i d/m'),
            'nguoi' => $log->user_name ?: 'Không rõ',
            'trang' => $log->areaLabel(),
            'viec' => $log->summary,
            'ly_do' => $reasons,
            'thay_doi' => array_slice($log->changeLines(), 0, 12),
        ];
    }
}
