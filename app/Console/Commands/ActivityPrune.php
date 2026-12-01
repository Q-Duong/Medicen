<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Xóa nhật ký hoạt động cũ hơn config('activity.keep_months') tháng (chạy hằng tháng, xem Console\Kernel).
 * Chỉ xóa tháng đã có file lưu trữ Excel (activity:archive); tháng nào chưa có thì xuất file trước rồi mới xóa.
 */
class ActivityPrune extends Command
{
    protected $signature = 'activity:prune';

    protected $description = 'Lưu trữ rồi xóa nhật ký hoạt động và lượt mở trang cũ hơn số tháng cấu hình (mặc định 24)';

    public function handle(): int
    {
        $before = now()->subMonths((int) config('activity.keep_months', 24))->startOfMonth();
        $first = collect([DB::table('activity_logs')->min('created_at'), DB::table('activity_visits')->min('created_at')])->filter()->min();
        if (!$first || Carbon::parse($first)->gte($before)) {
            $this->info('Không có nhật ký nào cũ hơn ' . $before->format('m/Y') . '.');

            return self::SUCCESS;
        }
        $logs = $visits = 0;
        for ($m = Carbon::parse($first)->startOfMonth(); $m->lt($before); $m->addMonth()) {
            if (!Storage::disk('local')->exists(ActivityArchive::path($m))) {
                ActivityArchive::archive($m->copy());
            }
            if (!Storage::disk('local')->exists(ActivityArchive::path($m))
                && DB::table('activity_logs')->whereBetween('created_at', [$m, $m->copy()->endOfMonth()])->exists()) {
                $this->error('Chưa lưu trữ được tháng ' . $m->format('m/Y') . ', không xóa.');
                continue;
            }
            $range = [$m->copy(), $m->copy()->endOfMonth()];
            $logs += DB::table('activity_logs')->whereBetween('created_at', $range)->delete();
            $visits += DB::table('activity_visits')->whereBetween('created_at', $range)->delete();
        }
        $this->info("Đã xóa {$logs} dòng nhật ký và {$visits} lượt mở trang trước " . $before->format('m/Y') . ' (đã có file lưu trữ).');

        return self::SUCCESS;
    }
}
