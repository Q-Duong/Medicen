<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Một lần đọc bảng kê thanh toán (xem PaymentListReader / PaymentListController). */
class PaymentListRead extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'counts' => 'array',
        'order_ids' => 'array',
        'result' => 'array',
        'list_date' => 'date',
        'rematched_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
