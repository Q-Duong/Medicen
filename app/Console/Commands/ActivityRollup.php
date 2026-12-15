<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Tổng hợp nhật ký hoạt động thành bảng "mỗi người mỗi ngày làm gì" (activity_daily_stats).
 * Không xóa / sửa nhật ký gốc, không xóa dòng tổng hợp nào. Chạy lại một ngày thì cập nhật số của ngày đó.
 *
 * php artisan activity:rollup            → hôm qua và hôm nay
 * php artisan activity:rollup --days=90  → 90 ngày gần nhất (lần đầu)
 */
class ActivityRollup extends Command
{
    protected $signature = 'activity:rollup {--days=1 : Số ngày trước hôm nay cần tổng hợp lại}';

    protected $description = 'Tổng hợp nhật ký hoạt động theo người / ngày / việc (activity_daily_stats)';

    public function handle(): int
    {
        $days = max(0, (int) $this->option('days'));
        $total = 0;
        for ($i = $days; $i >= 0; $i--) {
            $total += $this->rollDay(now()->subDays($i)->startOfDay());
        }
        $this->info("Đã tổng hợp {$total} dòng cho " . ($days + 1) . ' ngày.');

        return self::SUCCESS;
    }

    private function rollDay(Carbon $day): int
    {
        $rows = DB::table('activity_logs')
            ->whereBetween('created_at', [$day, $day->copy()->endOfDay()])
            ->orderBy('id')
            ->get(['user_id', 'user_name', 'area', 'action', 'subject_id', 'summary', 'created_at']);

        $out = [];
        foreach ($rows->groupBy(fn ($r) => $r->user_id . '|' . $r->area . '|' . $r->action) as $group) {
            $first = $group->first();
            $times = $group->map(fn ($r) => Carbon::parse($r->created_at));
            $windows = $times->countBy(fn (Carbon $t) => intdiv($t->hour * 60 + $t->minute, 15));
            $subjects = $group->map(fn ($r) => $r->subject_id ?: (preg_match('/#(\d+)/', (string) $r->summary, $m) ? $m[1] : null))->filter()->unique();
            $out[] = [
                'day' => $day->toDateString(),
                'user_id' => $first->user_id ?? 0, // 0 = không rõ người (vd đăng nhập sai) — để cập nhật không bị nhân đôi
                'user_name' => mb_substr((string) $group->pluck('user_name')->filter()->last(), 0, 120) ?: null,
                'area' => mb_substr((string) $first->area, 0, 40),
                'action' => mb_substr((string) $first->action, 0, 20),
                'events' => $group->count(),
                'subjects' => $subjects->count(),
                'first_at' => $times->min()->format('H:i:s'),
                'last_at' => $times->max()->format('H:i:s'),
                'active_minutes' => $times->map(fn (Carbon $t) => intdiv($t->hour * 60 + $t->minute, 5))->unique()->count() * 5,
                'peak_15m' => (int) $windows->max(),
                'via_assistant' => $group->filter(fn ($r) => str_contains((string) $r->summary, 'qua trợ lý AI'))->count(),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        // Chỉ thêm / cập nhật, KHÔNG xóa dòng nào (Admin yêu cầu giữ lại toàn bộ dữ liệu thói quen làm việc)
        foreach (array_chunk($out, 200) as $chunk) {
            DB::table('activity_daily_stats')->upsert($chunk, ['day', 'user_id', 'area', 'action'],
                ['user_name', 'events', 'subjects', 'first_at', 'last_at', 'active_minutes', 'peak_15m', 'via_assistant', 'updated_at']);
        }

        return count($out);
    }
}
