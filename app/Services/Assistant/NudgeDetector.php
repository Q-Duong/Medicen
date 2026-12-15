<?php

namespace App\Services\Assistant;

use App\Models\User;
use App\Services\Claude\AssistantAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Thấy người dùng lặp đi lặp lại một việc mà trợ lý làm giúp được → gợi ý "nhờ trợ lý".
 * Chỉ đọc nhật ký hoạt động 15 phút gần nhất của chính người đó, không gọi AI.
 * Mỗi kiểu gợi ý nhắc tối đa 1 lần / ngày; bấm "Không nhắc việc này" thì thôi hẳn.
 */
class NudgeDetector
{
    public const WINDOW_MINUTES = 15;

    /** Kiểu việc lặp lại => cách nhận ra và việc trợ lý làm giúp */
    public const PATTERNS = [
        'nhap_thu_tien' => [
            'label' => 'Nhập thu tiền từng đơn trên trang Công nợ',
            'assistant' => 'ke_toan',
            'area' => 'cong_no', 'action' => 'sua',
            'changes' => ['Ngày thanh toán', 'Đã thanh toán', 'Hình thức TT', 'accountant_status'],
            'min_subjects' => 5,
        ],
        'do_lich_xe' => [
            'label' => 'Dò lịch xe nhiều lần để tìm xe trống',
            'assistant' => 'sales',
            'area' => 'lich_xe', 'action' => 'xem',
            'route_prefix' => 'schedules.sales.', // chỉ Lịch xe Sales (KTV xem lịch của mình không tính)
            'min_events' => 5,
        ],
    ];

    public function check(User $user): ?array
    {
        $allowed = AssistantAccess::assistantsFor($user);
        $patterns = array_filter(self::PATTERNS, fn ($p) => isset($allowed[$p['assistant']]));
        if (!$patterns) {
            return null;
        }

        $done = DB::table('assistant_nudges')->where('user_id', $user->id)
            ->where(fn ($q) => $q->where('muted', true)->orWhere('shown_at', '>=', today()))
            ->pluck('pattern')->unique()->all();
        $patterns = array_diff_key($patterns, array_flip($done));
        if (!$patterns) {
            return null;
        }

        $logs = DB::table('activity_logs')->where('user_id', $user->id)
            ->where('created_at', '>=', now()->subMinutes(self::WINDOW_MINUTES))
            ->whereIn('area', array_unique(array_column($patterns, 'area')))
            ->orderByDesc('id')->limit(500)
            ->get(['area', 'action', 'route', 'subject_id', 'summary', 'changes']);

        foreach ($patterns as $key => $p) {
            $rows = $logs->where('area', $p['area'])->where('action', $p['action']);
            if (!empty($p['route_prefix'])) {
                $rows = $rows->filter(fn ($r) => str_starts_with((string) $r->route, $p['route_prefix']));
            }
            if (!empty($p['changes'])) {
                $rows = $rows->filter(fn ($r) => collect($p['changes'])->contains(fn ($c) => str_contains((string) $r->changes, $c)));
            }
            $subjects = $rows->map(fn ($r) => $r->subject_id ?: (preg_match('/#(\d+)/', (string) $r->summary, $m) ? $m[1] : null))->filter()->unique();
            if ($rows->count() < ($p['min_events'] ?? 1) || $subjects->count() < ($p['min_subjects'] ?? 0)) {
                continue;
            }

            return $this->build($key, $p, $user, $rows, $subjects->count(), $allowed[$p['assistant']]);
        }

        return null;
    }

    private function build(string $key, array $p, User $user, Collection $rows, int $subjects, string $assistantTitle): array
    {
        // Đơn vị hay gặp nhất trong các dòng (tên trong ngoặc ở cuối tóm tắt: "Sửa công nợ đơn #2979 (BV QUỐC ÁNH)")
        $unit = $rows->map(fn ($r) => preg_match('/\(([^()]+)\)\s*$/u', (string) $r->summary, $m) ? trim($m[1]) : null)
            ->filter()->countBy()->sortDesc()->keys()->first();

        [$text, $prompt] = match ($key) {
            'nhap_thu_tien' => [
                "Anh/chị vừa nhập thu tiền cho {$subjects} đơn" . ($unit ? " của {$unit}" : '') . ' trong ' . self::WINDOW_MINUTES . ' phút. '
                    . 'Lần sau anh/chị dán tin báo tiền về hoặc danh sách số HĐ cho trợ lý: trợ lý tìm đúng các đơn, cộng cho khớp số tiền và soạn nhập thu cả loạt, anh/chị chỉ kiểm tra rồi bấm Đồng ý một lần.',
                'Nhờ bạn soạn nhập thu tiền' . ($unit ? " cho {$unit}" : '') . ". Tin báo tiền về / danh sách số HĐ:\n",
            ],
            'do_lich_xe' => [
                'Anh/chị đang dò lịch xe nhiều lần. Hỏi trợ lý "ngày … còn xe trống không" là có ngay xe, tài xế, KTV còn trống và lịch giữ chỗ của cả khoảng ngày trong một lần.',
                'Từ ngày … đến ngày … còn xe trống không?',
            ],
        };

        $id = DB::table('assistant_nudges')->insertGetId([
            'user_id' => $user->id,
            'pattern' => $key,
            'context' => json_encode(['so_muc' => $subjects, 'so_lan' => $rows->count(), 'don_vi' => $unit], JSON_UNESCAPED_UNICODE),
            'shown_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'id' => $id,
            'pattern' => $key,
            'title' => $assistantTitle . ' làm giúp được việc này',
            'text' => $text,
            'assistant' => $p['assistant'],
            'prompt' => $prompt,
            'url' => route('assistant.show', ['department' => $p['assistant'], 'hoi' => $prompt]),
        ];
    }
}
