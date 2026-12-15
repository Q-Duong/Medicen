<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // $schedule->command('inspire')->hourly();
        $schedule->command('reports:remind')->dailyAt('10:00');
        $schedule->command('assistant:prune')->dailyAt('02:00');
        // MISA AMIS: lấy công nợ + kết quả phiếu thu đã đẩy (bỏ qua nếu chưa thiết lập)
        $schedule->command('misa:sync')->twiceDaily(7, 13)->withoutOverlapping(20);
        // Trợ lý học việc: quét chat tìm các lần trợ lý trả lời chưa được (18:30), thứ Hai gửi email tổng hợp
        $schedule->command('assistant:gaps')->dailyAt('18:30')->days([0, 2, 3, 4, 5, 6])->withoutOverlapping(30);
        $schedule->command('assistant:gaps --email')->mondays()->at('18:30')->withoutOverlapping(30);
        // Nhật ký hoạt động: lưu trữ tháng cũ ra Excel (gửi mail); không xóa trên web
        $schedule->command('activity:archive')->monthlyOn(1, '02:00')->withoutOverlapping(60);
        // Không tự xóa nhật ký hoạt động nữa: Admin yêu cầu giữ lại hết (dữ liệu thói quen làm việc, ~1 MB / tháng). Lệnh activity:prune vẫn còn để chạy tay nếu cần.
        // $schedule->command('activity:prune')->monthlyOn(1, '02:30');
        // Nhật ký hoạt động: báo ngay việc nặng (mỗi 5 phút) + tổng hợp việc đáng chú ý cuối ngày (người nhận ACTIVITY_ALERT_TO)
        $schedule->command('activity:alerts')->everyFiveMinutes()->withoutOverlapping(10);
        $schedule->command('activity:alerts --daily')->dailyAt(config('activity.alert_daily_at', '19:30'))->withoutOverlapping(30);
        // Nhắc người xếp lịch: đơn sắp chạy chưa xếp xe, giữ chỗ chưa lên đơn
        $schedule->command('schedule:remind')->dailyAt(config('schedule.remind_at', '16:00'));
        // Tài chính: cảnh báo sớm sáng thứ Hai, báo cáo CFO tự động ngày 3 hằng tháng (người nhận: config/finance.php)
        $schedule->command('finance:alerts')->weeklyOn(1, '07:30');
        // Nhật ký trao đổi khách: email nhắc việc cuối ngày (người nhận SALES_DIGEST_TO; ngày không có gì thì không gửi) + xóa ảnh chụp chat cũ
        $schedule->command('sales:digest')->dailyAt(config('sales_log.digest_at', '17:00'))->days([1, 2, 3, 4, 5, 6])->withoutOverlapping(30);
        $schedule->command('sales:prune-images')->dailyAt('02:15');
        // Tiền gấp: mỗi sáng, chỉ gửi khi số dư dự báo 14 ngày tới dưới ngưỡng
        $schedule->command('finance:cash-alert')->dailyAt('07:00');
        $schedule->command('finance:cfo-report')->monthlyOn(3, '08:00')->withoutOverlapping(60);
        // Thuế: học lại từ dữ liệu công ty, AI tìm quy định thuế mới, email cảnh báo thuế (chỉ khi có điều mới)
        // Chi phí AI: lấy chi phí theo ngày từ Anthropic (cần ANTHROPIC_ADMIN_KEY; không có thì bỏ qua)
        $schedule->command('ai:cost-sync')->dailyAt('06:40')->withoutOverlapping(20);
        // Lỗi hệ thống: email tổng hợp lỗi trong log từ lần gửi trước (không có lỗi thì không gửi)
        $schedule->command('logs:digest')->dailyAt('07:20')->withoutOverlapping(10);
        // File gửi qua Trợ lý Kế toán: quá 7 ngày chưa lưu vào trang nào thì xóa
        $schedule->command('assistant:clean-files')->dailyAt('03:30');
        // Tổng hợp nhật ký hoạt động: mỗi người mỗi ngày làm gì (thói quen công việc, gợi ý trợ lý)
        $schedule->command('activity:rollup --days=1')->dailyAt('00:20');
        // Sao lưu cơ sở dữ liệu mỗi đêm, gửi file qua email cho chủ hệ thống (OWNER_MAIL_TO); không xóa bản cũ
        $schedule->command('db:backup')->dailyAt('01:30')->withoutOverlapping(30);
        $schedule->command('tax:daily')->dailyAt(config('tax.daily_at', '07:00'))->withoutOverlapping(60);
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
