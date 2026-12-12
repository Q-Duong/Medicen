<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Việc trợ lý soạn sẵn, chờ người bấm xác nhận mới ghi vào web (App\Services\Accounting\PaymentDraft). */
class AssistantAction extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['payload' => 'array', 'result' => 'array', 'decided_at' => 'datetime', 'expires_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
