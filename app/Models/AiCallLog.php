<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Một lần web gọi AI (hoặc một lượt trợ lý): chức năng, model, token, chi phí ước tính. Không lưu nội dung. */
class AiCallLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['cost_usd' => 'float'];
}
