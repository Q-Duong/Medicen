<?php

namespace App\Services\Sales;

use App\Models\SalesLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ghi một mục Nhật ký trao đổi khách: AI đọc đoạn chat / ảnh → tóm tắt, việc cần làm, các đợt chụp khách chốt (để Lên đơn).
 * Dùng chung cho trang Nhật ký trao đổi khách và Trợ lý Sales (thả ảnh chat vào khung chat).
 */
class SalesLogWriter
{
    public function __construct(private SalesLogReader $reader, private OrderDraftBuilder $builder)
    {
    }

    /**
     * @param array<int, string> $images tên file ảnh đã lưu trong SalesLogController::IMG_DIR
     * @return array{log: SalesLog, ok: bool, followups: int, bookings: int, message: string}
     */
    public function create(int $userId, string $kind, string $text, array $images, ?int $unitId, Carbon $day): array
    {
        $dir = \App\Http\Controllers\SalesLogController::IMG_DIR;
        $log = new SalesLog(['user_id' => $userId, 'happened_on' => $day, 'kind' => $kind, 'unit_id' => $unitId,
            'raw_text' => $text !== '' ? SalesLogReader::maskContacts($text) : null, 'images' => $images ?: null,
            // SĐT trong đoạn chat: lấy ở máy chủ (không gửi AI) để điền đơn khi lên đơn từ nhật ký
            'phones' => mb_substr(implode(',', OrderDraftBuilder::phonesIn($text)), 0, 191) ?: null]);
        $ai = null;
        try {
            $ai = $this->reader->read($text, array_map(fn ($n) => \Illuminate\Support\Facades\Storage::disk('local')->path($dir . '/' . $n), $images), $kind, $day);
        } catch (Throwable $e) {
            Log::warning('AI đọc nhật ký trao đổi khách lỗi', ['error' => $e->getMessage()]);
            $log->ai_status = 'failed';
            $log->ai_error = mb_substr($e->getMessage(), 0, 250);
        }
        if ($ai) {
            $log->fill(['kind' => $ai['kind'], 'customer' => $ai['customer'], 'unit_id' => $log->unit_id ?: $ai['unit_id'], 'summary' => $ai['summary'],
                'important' => $ai['important'], 'ai_status' => $ai['readable'] ? 'done' : 'failed', 'ai_error' => $ai['readable'] ? null : 'AI không đọc rõ nội dung']);
            if ($ai['important'] && $ai['important_reason']) {
                $log->summary = trim($log->summary . "\n⚠ " . $ai['important_reason']);
            }
        }
        $log->save();
        foreach ($ai['followups'] ?? [] as $f) {
            $log->followups()->create(['user_id' => $userId, 'unit_id' => $log->unit_id, 'customer' => $log->customer, 'title' => $f['title'], 'due_on' => $f['due_on']]);
        }
        $nb = $ai ? $this->saveBookings($log, $ai['bookings'] ?? []) : 0;
        if ($ai) {
            DB::table('sales_logs')->where('id', $log->id)->update(['bookings_read_at' => now()]);
        }
        $n = count($ai['followups'] ?? []);
        $ok = $log->ai_status === 'done';
        $msg = $ok ? 'Đã lưu nhật ký' . ($n ? ", AI tách {$n} việc cần làm" : '') . ($nb ? ", đọc được {$nb} đợt chụp — bấm \"Lên đơn\" để tạo đơn" : '') . '.'
            : 'Đã lưu nhật ký, nhưng AI chưa đọc được: ' . $log->ai_error . '. Có thể tự ghi tóm tắt / thêm việc.';

        return ['log' => $log, 'ok' => $ok, 'followups' => $n, 'bookings' => $nb, 'message' => $msg];
    }

    /** Lưu các đợt chụp AI đọc được (bỏ đợt trùng ngày + công ty) */
    public function saveBookings(SalesLog $log, array $bookings): int
    {
        // Chưa nhận ra đơn vị: dò tên công ty được chụp trong các đơn cũ (đơn vị thuê có thể là bệnh viện / phòng khám khác)
        if (!$log->unit_id && $bookings) {
            foreach ($bookings as $b) {
                if ($unit = $this->builder->unitForCompany($b['company'] ?? null)) {
                    DB::table('sales_logs')->where('id', $log->id)->update(['unit_id' => $unit]);
                    $log->unit_id = $unit;
                    // Đánh dấu đơn vị là web tự đoán (form tô vàng ô Đơn vị để Sales xác nhận)
                    $bookings = array_map(fn ($x) => $x + ['unit_guessed' => true], $bookings);
                    break;
                }
            }
        }
        $n = 0;
        $seen = [];
        foreach ($bookings as $b) {
            $key = ($b['date'] ?? '') . '|' . mb_strtolower((string) ($b['company'] ?? '')) . '|' . ($b['session'] ?? '');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $booking = $log->bookings()->create(['position' => ++$n, 'data' => $b, 'status' => !empty($b['is_change']) ? 'change' : 'pending']);
            // Khách đổi lịch đơn cũ: ghi đơn có thể liên quan để mở sửa
            if (!empty($b['is_change'])) {
                $rel = $this->builder->related($booking);
                $booking->update(['related_order_id' => $rel[0]['id'] ?? null]);
            }
        }

        return $n;
    }
}
