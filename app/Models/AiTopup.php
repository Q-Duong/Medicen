<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Số dư đầu kỳ (dau_ky: số dư thật trên Console tại ngày đó) / lần nạp tiền (nap) Admin tự ghi */
class AiTopup extends Model
{
    public const KINDS = ['nap' => 'Nạp tiền', 'dau_ky' => 'Số dư thật (đối chiếu Console)'];

    protected $guarded = ['id'];

    protected $casts = ['paid_on' => 'date', 'amount_usd' => 'float', 'baseline_usd' => 'float'];
}
