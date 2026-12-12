<?php

namespace App\Services\Claude;

use App\Models\AssistantLesson;

/**
 * Bài học Admin duyệt cho trợ lý (trang Trợ lý học việc): gửi kèm tin nhắn đầu tiên của mỗi cuộc trò chuyện mới,
 * nên có tác dụng ngay, không cần chạy lại claude:setup. Bài học nào dùng mãi thì nên chép vào resources/claude/agents/*.md.
 */
class Lessons
{
    private const MAX_CHARS = 8000;

    public function noteFor(string $department): ?string
    {
        $rows = AssistantLesson::where('department', $department)->where('active', true)->orderByDesc('updated_at')->get(['situation', 'lesson']);
        if ($rows->isEmpty()) {
            return null;
        }
        $out = '';
        foreach ($rows as $r) {
            $line = '- Khi ' . trim($r->situation) . ': ' . trim(preg_replace('/\s+/u', ' ', $r->lesson)) . "\n";
            if (mb_strlen($out) + mb_strlen($line) > self::MAX_CHARS) {
                break;
            }
            $out .= $line;
        }

        return "Bài học từ các lần trước (Admin đã duyệt, làm theo; ưu tiên hơn hướng dẫn chung nếu khác):\n" . rtrim($out);
    }
}
