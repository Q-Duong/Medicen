<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Chi phí Anthropic theo ngày (UTC) × model × sản phẩm × loại chi phí (Admin API, lệnh ai:cost-sync) */
class AiCostDay extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['day' => 'date', 'amount_usd' => 'float', 'list_usd' => 'float'];
}
