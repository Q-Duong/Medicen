<?php

namespace App\Console\Commands;

use App\Mail\FinanceMail;
use App\Models\ActivityLog;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

/**
 * Lưu trữ nhật ký hoạt động một tháng ra file Excel (storage/app/activity-archive/nhat-ky-YYYY-MM.xlsx)
 * và gửi mail đính kèm cho config('activity.alert_to'). Chạy ngày 1 hằng tháng cho tháng trước (Console\Kernel);
 * activity:prune chỉ xóa tháng đã có file lưu trữ.
 */
class ActivityArchive extends Command
{
    protected $signature = 'activity:archive {--month= : Tháng YYYY-MM (mặc định tháng trước)} {--no-mail : Không gửi mail}';

    protected $description = 'Xuất nhật ký hoạt động một tháng ra Excel, lưu trên hosting và gửi mail';

    public const DIR = 'activity-archive';

    public static function path(Carbon $month): string
    {
        return self::DIR . '/nhat-ky-' . $month->format('Y-m') . '.xlsx';
    }

    public function handle(): int
    {
        $month = $this->option('month') ? Carbon::createFromFormat('Y-m', $this->option('month'))->startOfMonth() : now()->subMonthNoOverflow()->startOfMonth();
        $path = self::archive($month);
        if ($path === null) {
            $this->info('Tháng ' . $month->format('m/Y') . ' không có nhật ký.');

            return self::SUCCESS;
        }
        $this->info('Đã lưu ' . $path);

        $to = \App\Support\OwnerMail::with(config('activity.alert_to', []));
        if ($to && !$this->option('no-mail')) {
            try {
                Mail::to($to)->send(new FinanceMail('🗄️ Lưu trữ nhật ký hoạt động tháng ' . $month->format('m/Y'), 'emails.activity.archive', [
                    'month' => $month, 'logs' => ActivityLog::whereBetween('created_at', [$month, $month->copy()->endOfMonth()])->count(),
                    'keep' => (int) config('activity.keep_months', 24),
                ], [['data' => Storage::disk('local')->get($path), 'name' => basename($path),
                    'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']]));
                $this->info('Đã gửi mail.');
            } catch (Throwable $e) {
                $this->error('Gửi mail lỗi: ' . $e->getMessage());
                report($e);
            }
        }

        return self::SUCCESS;
    }

    /** Xuất một tháng ra Excel; trả về đường dẫn (disk local), null nếu tháng đó không có nhật ký */
    public static function archive(Carbon $month): ?string
    {
        $from = $month->copy()->startOfMonth();
        $to = $month->copy()->endOfMonth();
        $logs = ActivityLog::whereBetween('created_at', [$from, $to])->orderBy('id')->get();
        $visits = DB::table('activity_visits')->whereBetween('created_at', [$from, $to])->orderBy('id')->get();
        if ($logs->isEmpty() && $visits->isEmpty()) {
            return null;
        }
        $users = DB::table('users')->get(['id', 'name', 'email'])->keyBy('id');

        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('Thao tác');
        $sheet->fromArray(['Thời gian', 'Người', 'Trang', 'Loại', 'Việc', 'Thay đổi', 'IP', 'Route'], null, 'A1');
        $r = 2;
        foreach ($logs as $log) {
            $sheet->fromArray([
                $log->created_at->format('d/m/Y H:i:s'), (string) $log->user_name, $log->areaLabel(), $log->actionLabel(),
                (string) $log->summary, implode("\n", $log->changeLines()), (string) $log->ip, (string) $log->route,
            ], null, 'A' . $r++, true);
        }
        self::style($sheet, [20, 26, 22, 14, 70, 80, 16, 28]);

        $vs = $book->createSheet()->setTitle('Lượt mở trang');
        $vs->fromArray(['Thời gian', 'Người', 'Route', 'Đường dẫn', 'IP'], null, 'A1');
        $r = 2;
        foreach ($visits as $v) {
            $u = $users[$v->user_id] ?? null;
            $vs->fromArray([Carbon::parse($v->created_at)->format('d/m/Y H:i:s'), $u ? ($u->email ?: $u->name) : ('#' . $v->user_id),
                (string) $v->route, (string) $v->path, (string) $v->ip], null, 'A' . $r++, true);
        }
        self::style($vs, [20, 30, 30, 50, 16]);
        $book->setActiveSheetIndex(0);

        $path = self::path($month);
        $tmp = tempnam(sys_get_temp_dir(), 'actlog');
        (new Xlsx($book))->save($tmp);
        Storage::disk('local')->put($path, file_get_contents($tmp));
        @unlink($tmp);

        return $path;
    }

    private static function style($sheet, array $widths): void
    {
        foreach ($widths as $i => $w) {
            $sheet->getColumnDimensionByColumn($i + 1)->setWidth($w);
        }
        $sheet->getStyle('1:1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        $sheet->getStyle('A:' . $sheet->getHighestColumn())->getAlignment()->setWrapText(true)->setVertical('top');
    }
}
