<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Đề nghị sinh phiếu thu đẩy sang MISA AMIS (App\Services\Misa\MisaPaymentPush). */
class MisaVoucher extends Model
{
    public const STATUSES = [
        'da_gui' => ['Đã gửi, chờ MISA xử lý', 'tx-tag--pending'],
        'thanh_cong' => ['Đã vào MISA (chờ kế toán lập CT)', 'tx-tag--ok'],
        'loi' => ['Lỗi', 'tx-tag--high'],
        'da_xoa' => ['Đã rút lại', 'tx-tag--off'],
    ];

    protected $guarded = ['id'];

    protected $casts = ['payload' => 'array', 'pay_date' => 'date', 'result_at' => 'datetime'];

    public function lines()
    {
        return $this->hasMany(MisaVoucherLine::class);
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class);
    }

    public function pusher()
    {
        return $this->belongsTo(User::class, 'pushed_by');
    }
}
