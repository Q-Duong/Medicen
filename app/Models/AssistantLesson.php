<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Bài học Admin duyệt cho trợ lý một phòng: gửi kèm đầu mỗi cuộc trò chuyện mới (App\Services\Claude\Lessons). */
class AssistantLesson extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['active' => 'boolean', 'last_used_at' => 'datetime', 'version_at' => 'datetime'];

    protected static function booted(): void
    {
        // Duyệt mới / sửa nội dung = bài học mới: đếm lại hiệu quả từ đầu (lần quét chỉ tính lượt hỏi sau version_at)
        static::saving(function (self $l) {
            if (!$l->exists || $l->isDirty(['situation', 'lesson'])) {
                $l->version_at = now();
                $l->ok_count = 0;
                $l->fail_count = 0;
            }
        });
    }

    /** Chưa hiệu quả: từ lần duyệt / sửa gần nhất trợ lý vẫn làm chưa đạt (≥ 2 lần, hoặc chưa đạt nhiều hơn đạt) */
    public function isIneffective(): bool
    {
        return $this->fail_count >= 2 || ($this->fail_count > 0 && $this->fail_count >= $this->ok_count);
    }
}
