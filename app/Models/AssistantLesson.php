<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Bài học Admin duyệt cho trợ lý một phòng: gửi kèm đầu mỗi cuộc trò chuyện mới (App\Services\Claude\Lessons). */
class AssistantLesson extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['active' => 'boolean'];
}
