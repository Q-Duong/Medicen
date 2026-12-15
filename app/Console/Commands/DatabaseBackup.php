<?php

namespace App\Console\Commands;

use App\Mail\FinanceMail;
use App\Support\OwnerMail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Sao lưu toàn bộ cơ sở dữ liệu (mysqldump, nén gzip) vào storage/app/backups/db và gửi file qua email cho chủ hệ thống
 * (OWNER_MAIL_TO) để luôn có một bản nằm ngoài máy chủ. Không xóa bản sao lưu cũ trên máy chủ.
 * File quá lớn để đính kèm thì chỉ gửi mail báo (file vẫn nằm trên máy chủ).
 *
 * php artisan db:backup            → sao lưu + gửi mail
 * php artisan db:backup --no-mail  → chỉ sao lưu
 */
class DatabaseBackup extends Command
{
    protected $signature = 'db:backup {--no-mail : Không gửi email}';

    protected $description = 'Sao lưu cơ sở dữ liệu (nén) và gửi email cho chủ hệ thống';

    /** Gmail nhận tệp đính kèm tối đa 25 MB (tính cả mã hóa) */
    private const MAX_ATTACH = 18 * 1024 * 1024;

    public function handle(): int
    {
        $c = config('database.connections.' . config('database.default'));
        $dir = storage_path('app/backups/db');
        File::ensureDirectoryExists($dir);
        $file = $dir . '/medicen-' . now()->format('Ymd-His') . '.sql.gz';

        // Mật khẩu để trong file tạm (quyền 600) thay vì dòng lệnh, để không lộ qua danh sách tiến trình
        $cnf = tempnam(sys_get_temp_dir(), 'bk');
        file_put_contents($cnf, "[client]\nuser=\"{$c['username']}\"\npassword=\"" . str_replace('"', '\\"', (string) $c['password']) . "\"\nhost=\"{$c['host']}\"\nport=\"" . ($c['port'] ?? 3306) . "\"\n");
        chmod($cnf, 0600);
        // Web không dùng thủ tục / hàm lưu sẵn (stored routines) nên không sao lưu phần đó; thông báo lỗi ghi ra file riêng, không lẫn vào file sao lưu
        $err = tempnam(sys_get_temp_dir(), 'bke');
        $cmd = 'mysqldump --defaults-extra-file=' . escapeshellarg($cnf) . ' --single-transaction --quick --triggers --no-tablespaces --default-character-set=utf8mb4 '
            . escapeshellarg($c['database']) . ' 2>' . escapeshellarg($err) . ' | gzip -9 > ' . escapeshellarg($file) . '; echo "${PIPESTATUS[0]}"';

        $started = microtime(true);
        try {
            // Hosting tắt shell_exec; Process dùng proc_open (còn được phép)
            $status = trim(Process::timeout(600)->run(['bash', '-c', $cmd])->output());
            $stderr = trim((string) @file_get_contents($err));
        } finally {
            @unlink($cnf);
            @unlink($err);
        }

        $problem = null;
        if ($status !== '0') {
            $problem = 'mysqldump báo lỗi (mã ' . $status . ')' . ($stderr !== '' ? ': ' . mb_strimwidth($stderr, 0, 300, '…') : '');
        } elseif (!is_file($file) || filesize($file) < 1024) {
            $problem = 'file sao lưu rỗng';
        } else {
            $tail = Process::timeout(300)->run(['bash', '-c', 'gzip -dc ' . escapeshellarg($file) . ' | tail -c 300'])->output();
            if (!str_contains($tail, 'Dump completed')) {
                $problem = 'file sao lưu không trọn vẹn (thiếu dòng "Dump completed")';
            }
        }

        $size = is_file($file) ? filesize($file) : 0;
        $tables = DB::table('information_schema.tables')->where('table_schema', $c['database'])->count();
        $key = collect(['orders' => 'Đơn hàng', 'accountants' => 'Công nợ', 'units' => 'Đơn vị', 'activity_logs' => 'Nhật ký hoạt động', 'activity_daily_stats' => 'Thói quen làm việc'])
            ->map(fn ($label, $t) => ['label' => $label, 'rows' => rescue(fn () => DB::table($t)->count(), null, false)])->all();
        $kept = count(glob($dir . '/medicen-*.sql.gz') ?: []);
        $seconds = round(microtime(true) - $started, 1);

        if ($problem) {
            Log::error('Sao lưu cơ sở dữ liệu lỗi', ['problem' => $problem, 'file' => basename($file)]);
            $this->error('Sao lưu lỗi: ' . $problem);
        } else {
            $this->info('Đã sao lưu ' . basename($file) . ' (' . number_format($size / 1048576, 2) . ' MB, ' . $seconds . ' giây).');
        }

        $to = OwnerMail::with([]);
        if ($to && !$this->option('no-mail')) {
            $attach = !$problem && $size <= self::MAX_ATTACH;
            try {
                Mail::to($to)->send(new FinanceMail(
                    ($problem ? '❌ Sao lưu dữ liệu Medicen LỖI ' : '💾 Sao lưu dữ liệu Medicen ') . now()->format('d/m/Y'),
                    'emails.system.backup',
                    ['ok' => !$problem, 'problem' => $problem, 'name' => basename($file), 'size' => $size, 'tables' => $tables, 'key' => $key,
                        'kept' => $kept, 'seconds' => $seconds, 'attached' => $attach, 'path' => 'storage/app/backups/db'],
                    $attach ? [['data' => File::get($file), 'name' => basename($file), 'mime' => 'application/gzip']] : [],
                ));
                $this->line('Đã gửi mail cho ' . implode(', ', $to));
            } catch (Throwable $e) {
                Log::error('Không gửi được mail sao lưu', ['error' => $e->getMessage()]);
                $this->warn('Không gửi được mail: ' . $e->getMessage());
            }
        }

        return $problem ? self::FAILURE : self::SUCCESS;
    }
}
