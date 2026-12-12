<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tình huống trợ lý AI trả lời chưa được (App\Services\Claude\GapFinder). */
class AssistantGap extends Model
{
    public const KINDS = [
        'tu_choi' => 'Trợ lý nói không làm được',
        'thieu_cong_cu' => 'Thiếu công cụ / chưa có chức năng',
        'tra_loi_sai' => 'Trả lời sai / hướng dẫn sai',
        'hoi_lai' => 'Người dùng phải hỏi lại, chưa vừa ý',
        'thieu_du_lieu' => 'Thiếu dữ liệu trên web',
        'loi' => 'Lỗi / quá giờ',
    ];

    public const STATUSES = [
        'moi' => 'Mới',
        'da_hoc' => 'Đã dạy trợ lý',
        'can_lam_cong_cu' => 'Cần làm thêm công cụ',
        'bo_qua' => 'Bỏ qua',
    ];

    protected $guarded = ['id'];

    protected $casts = ['handled_at' => 'datetime', 'asked_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    public function lesson()
    {
        return $this->hasOne(AssistantLesson::class, 'gap_id');
    }
}
