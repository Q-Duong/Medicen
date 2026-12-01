<?php

namespace App\Services\Sales;

use App\Models\SalesLogBooking;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Đối chiếu nhật ký trao đổi khách với đơn hàng: các đợt chụp AI đọc được mà
 *  - chưa lên đơn (pending),
 *  - đã lên đơn nhưng đơn đã bị xóa mà nhật ký chưa ghi hủy,
 *  - khách đổi lịch đơn cũ (change) chưa xử lý.
 * Hiện trên trang Nhật ký trao đổi khách, email 17h của Sales (sales:digest) và email tổng hợp 19:30 (activity:alerts --daily).
 * Chỉ xét nhật ký trong DAYS ngày gần đây.
 */
class SalesBookingGaps
{
    public const DAYS = 45;

    /** @return array<int, array{id:int, kind:string, text:string, log_id:int, day:string, customer:?string, user:?string, url:string}> */
    public function list(?int $userId = null): array
    {
        $rows = SalesLogBooking::with(['log:id,user_id,happened_on,customer', 'log.user:id,name'])
            ->whereIn('status', ['pending', 'change', 'created'])
            ->whereHas('log', fn ($q) => $q->where('happened_on', '>=', Carbon::today()->subDays(self::DAYS))
                ->when($userId, fn ($q) => $q->where('user_id', $userId)))
            ->orderBy('id')->get();
        $existing = DB::table('orders')->whereIn('id', $rows->pluck('order_id')->filter()->all() ?: [0])->pluck('id')->flip();
        $out = [];
        foreach ($rows as $b) {
            $kind = match (true) {
                $b->status === 'created' && $b->order_id && !isset($existing[$b->order_id]) => 'da_xoa',
                $b->status === 'pending' => 'chua_len',
                $b->status === 'change' => 'doi_lich',
                default => null,
            };
            if (!$kind) {
                continue;
            }
            $text = match ($kind) {
                'da_xoa' => 'Đơn #' . $b->order_id . ' (' . $b->label() . ') đã bị xóa nhưng nhật ký chưa ghi lý do hủy',
                'chua_len' => 'Chưa lên đơn: ' . $b->label(),
                'doi_lich' => 'Khách đổi lịch' . ($b->related_order_id ? ' đơn #' . $b->related_order_id : '') . ': ' . $b->label()
                    . (($b->data['change_detail'] ?? null) ? ' — ' . $b->data['change_detail'] : ''),
            };
            $out[] = [
                'id' => $b->id, 'kind' => $kind, 'text' => $text, 'log_id' => $b->sales_log_id,
                'day' => $b->log?->happened_on?->format('d/m'), 'customer' => $b->log?->customer, 'user' => $b->log?->user?->name,
                'url' => route('sales_logs.index', ['ngay' => $b->log?->happened_on?->toDateString()]) . '#log-' . $b->sales_log_id,
            ];
        }

        return $out;
    }

    /** Đơn vừa bị xóa: đợt nhật ký nối với đơn này → ghi hủy kèm lý do (Sales đồng ý) hoặc mở lại để nhắc lên đơn */
    public static function orderDeleted(int $orderId, string $reason, bool $updateLog): ?SalesLogBooking
    {
        $b = SalesLogBooking::where('order_id', $orderId)->first();
        if (!$b) {
            return null;
        }
        if ($updateLog) {
            $b->update(['status' => 'cancelled', 'note' => mb_substr('Đã xóa đơn #' . $orderId . ': ' . SalesLogReader::maskContacts($reason), 0, 500),
                'resolved_by' => auth()->id(), 'resolved_at' => now()]);
            // Ghi thêm vào tóm tắt của mục nhật ký (không làm mất bản tóm tắt ngày: cập nhật thẳng bảng)
            $log = DB::table('sales_logs')->where('id', $b->sales_log_id)->first(['summary']);
            if ($log) {
                DB::table('sales_logs')->where('id', $b->sales_log_id)->update(['summary' => mb_substr(trim(($log->summary ?? '') . "\n✕ " . now()->format('d/m')
                    . ': xóa đơn #' . $orderId . ' (' . $b->label() . ') — ' . SalesLogReader::maskContacts($reason)), 0, 3000), 'updated_at' => now()]);
            }
        } else {
            // Không cập nhật nhật ký: đợt quay về "chưa lên đơn" để nhắc
            $b->update(['status' => 'pending', 'order_id' => null, 'note' => 'Đơn #' . $orderId . ' đã bị xóa (' . mb_substr($reason, 0, 200) . ')']);
        }

        return $b;
    }
}
