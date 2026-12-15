<?php

namespace App\Console\Commands;

use App\Mail\FinanceMail;
use App\Services\Activity\ActivityAlerts;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Email việc đáng chú ý trong nhật ký hoạt động (người nhận config('activity.alert_to')).
 *  activity:alerts          báo ngay các dòng mới từ lần chạy trước (xóa đơn, sửa tiền lớn, sửa tiền đơn đã xuất HĐ, đăng nhập sai liên tiếp)
 *  activity:alerts --daily  tổng hợp cuối ngày (ngày hôm nay, hoặc --day=YYYY-MM-DD); ngày không có gì thì không gửi
 */
class ActivityAlertsCommand extends Command
{
    protected $signature = 'activity:alerts {--daily : Tổng hợp cả ngày} {--day= : Ngày tổng hợp (YYYY-MM-DD)} {--dry : Chỉ in ra, không gửi}';

    protected $description = 'Email báo việc đáng chú ý trong nhật ký hoạt động (báo ngay / tổng hợp cuối ngày)';

    private const LAST_ID = 'activity:alerts:last_id';

    public function handle(ActivityAlerts $alerts): int
    {
        $to = \App\Support\OwnerMail::with(config('activity.alert_to', []));
        if (!$to && !$this->option('dry')) {
            $this->info('Chưa cấu hình ACTIVITY_ALERT_TO, không gửi.');

            return self::SUCCESS;
        }

        return $this->option('daily') ? $this->daily($alerts, $to) : $this->urgent($alerts, $to);
    }

    private function urgent(ActivityAlerts $alerts, array $to): int
    {
        $last = Cache::get(self::LAST_ID);
        if ($last === null) {
            // Lần chạy đầu: chỉ đánh dấu mốc, không báo lại nhật ký cũ
            Cache::forever(self::LAST_ID, (int) DB::table('activity_logs')->max('id'));
            $this->info('Đã đặt mốc nhật ký, lần sau mới báo.');

            return self::SUCCESS;
        }
        $r = $alerts->urgentSince((int) $last);
        // Đăng nhập sai: mỗi tài khoản chỉ báo một lần mỗi giờ
        $items = array_values(array_filter($r['items'], fn ($it) => !str_starts_with($it['ly_do'][0] ?? '', 'Đăng nhập sai')
            || Cache::add('activity:alerts:login:' . md5($it['viec']), 1, 3600)));
        if ($items) {
            $subject = '⚠️ Nhật ký: ' . implode(', ', array_unique(array_map(fn ($it) => preg_replace('/ \(.*$/u', '', $it['ly_do'][0]), $items)))
                . ' — ' . count($items) . ' việc';
            if (!$this->send($to, $subject, ['mode' => 'urgent', 'items' => $items, 'day' => now()])) {
                return self::FAILURE; // không lưu mốc: lần sau gửi lại
            }
        }
        Cache::forever(self::LAST_ID, $r['last_id']);
        $this->info('Báo ngay: ' . count($items) . ' việc.');

        return self::SUCCESS;
    }

    private function daily(ActivityAlerts $alerts, array $to): int
    {
        $day = $this->option('day') ? Carbon::parse($this->option('day')) : Carbon::today();
        $r = $alerts->daily($day);
        if (!$r['people'] && !$r['gaps']) {
            $this->info('Ngày ' . $day->format('d/m/Y') . ' không có việc đáng chú ý.');

            return self::SUCCESS;
        }
        $total = array_sum(array_map(fn ($p) => count($p['viec']), $r['people']));
        $subject = '📒 Nhật ký ngày ' . $day->format('d/m') . ': ' . $total . ' việc đáng chú ý' . ($r['gaps'] ? ' · ' . count($r['gaps']) . ' đợt chụp chưa khớp đơn' : '');

        return $this->send($to, $subject, ['mode' => 'daily', 'people' => $r['people'], 'counts' => $r['counts'], 'gaps' => $r['gaps'], 'day' => $day]) ? self::SUCCESS : self::FAILURE;
    }

    private function send(array $to, string $subject, array $payload): bool
    {
        $payload['url'] = route('activity.index', ['tu' => $payload['day']->toDateString(), 'den' => $payload['day']->toDateString(), 'loai' => 'bat_thuong']);
        if ($this->option('dry')) {
            $this->line($subject);
            $this->line(json_encode($payload['items'] ?? $payload['people'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return true;
        }
        try {
            Mail::to($to)->send(new FinanceMail($subject, 'emails.activity.alert', $payload));
            $this->info('Đã gửi: ' . $subject);

            return true;
        } catch (Throwable $e) {
            $this->error('Gửi mail lỗi: ' . $e->getMessage());
            report($e);

            return false;
        }
    }
}
