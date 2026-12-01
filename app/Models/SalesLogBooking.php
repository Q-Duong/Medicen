<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Một đợt chụp AI đọc được trong nhật ký trao đổi khách (migration 2026_12_01_100000). Sales bấm "Lên đơn" → đơn nối vào order_id.
 * status: pending (chưa lên đơn) | created (đã lên đơn) | cancelled (khách không chụp / bỏ qua, có lý do) | change (là đổi lịch đơn cũ)
 */
class SalesLogBooking extends Model
{
    public const STATUSES = ['pending' => 'Chưa lên đơn', 'created' => 'Đã lên đơn', 'cancelled' => 'Đã bỏ / khách hủy', 'change' => 'Đổi lịch đơn cũ'];

    protected $fillable = ['sales_log_id', 'position', 'data', 'status', 'order_id', 'related_order_id', 'note', 'resolved_by', 'resolved_at'];

    protected $casts = ['data' => 'array', 'resolved_at' => 'datetime'];

    public function log(): BelongsTo
    {
        return $this->belongsTo(SalesLog::class, 'sales_log_id');
    }

    /** "Thứ 3 08/12/2026 · Sáng · CTY X · 120 ca" */
    public function label(): string
    {
        $d = (array) $this->data;
        $wd = ['CN', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7'];
        $date = !empty($d['date']) ? (fn ($c) => $wd[$c->dayOfWeek] . ' ' . $c->format('d/m/Y'))(\Carbon\Carbon::parse($d['date'])) : 'chưa rõ ngày';

        return implode(' · ', array_filter([$date, $d['session'] ?? null, $d['company'] ?? null, !empty($d['quantity']) ? $d['quantity'] . ' ca' : null]));
    }
}
