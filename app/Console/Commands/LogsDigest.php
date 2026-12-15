<?php

namespace App\Console\Commands;

use App\Mail\FinanceMail;
use App\Models\User;
use App\Services\Claude\AssistantAccess;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Email tổng hợp lỗi hệ thống mỗi sáng: đọc storage/logs/laravel*.log từ lần gửi trước (hoặc 24 giờ qua), gom các lỗi giống nhau
 * (ERROR trở lên: trang lỗi 500, việc chạy theo lịch hỏng, gọi AI / MISA / email lỗi…), kèm cảnh báo (WARNING) đếm gọn.
 * Không có lỗi thì không gửi. Người nhận: LOG_DIGEST_TO, trống thì email các tài khoản Admin.
 * Chỉ gửi dòng thông báo lỗi đã cắt ngắn (không gửi stack trace, không gửi dữ liệu kèm theo ngoài mô tả lỗi).
 */
class LogsDigest extends Command
{
    protected $signature = 'logs:digest {--hours= : Xem N giờ gần nhất (bỏ qua vị trí lần gửi trước, không lưu vị trí)} {--dry : In ra màn hình, không gửi email}';

    protected $description = 'Email tổng hợp lỗi hệ thống (log Laravel) từ lần gửi trước';

    private const CURSOR = 'logs/digest_at.txt';

    private const MAX_READ = 8 * 1024 * 1024; // mỗi tệp chỉ đọc 8MB cuối

    public function handle(): int
    {
        $now = now();
        $manual = $this->option('hours') !== null;
        $saved = Storage::disk('local')->get(self::CURSOR);
        $since = $manual ? $now->copy()->subHours(max(1, (int) $this->option('hours')))
            : ($saved ? Carbon::parse(trim($saved)) : $now->copy()->subDay());

        $errors = [];
        $warnings = [];
        foreach ($this->files($since) as $file) {
            foreach ($this->entries($file) as $e) {
                if ($e['at']->lte($since) || $e['at']->gt($now)) {
                    continue;
                }
                $bucket = in_array($e['level'], ['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'], true) ? 'errors' : ($e['level'] === 'WARNING' ? 'warnings' : null);
                if (!$bucket) {
                    continue;
                }
                $key = $e['key'];
                $g = ${$bucket}[$key] ?? ['count' => 0, 'first' => $e['at'], 'last' => $e['at'], 'level' => $e['level'],
                    'message' => $e['message'], 'where' => $e['where'], 'detail' => $e['detail']];
                $g['count']++;
                $g['first'] = $e['at']->lt($g['first']) ? $e['at'] : $g['first'];
                $g['last'] = $e['at']->gt($g['last']) ? $e['at'] : $g['last'];
                ${$bucket}[$key] = $g;
            }
        }
        $sort = fn ($a, $b) => [$b['count'], $b['last']] <=> [$a['count'], $a['last']];
        uasort($errors, $sort);
        uasort($warnings, $sort);

        $nErr = array_sum(array_column($errors, 'count'));
        $this->line('Từ ' . $since->format('d/m H:i') . ': ' . $nErr . ' lỗi (' . count($errors) . ' loại), '
            . array_sum(array_column($warnings, 'count')) . ' cảnh báo (' . count($warnings) . ' loại).');
        foreach ($errors as $g) {
            $this->line(' - ' . $g['count'] . '× ' . $g['message'] . ($g['where'] ? ' [' . $g['where'] . ']' : ''));
        }

        if (!$errors) {
            $this->line('Không có lỗi: không gửi email.');
            if (!$manual && !$this->option('dry')) {
                Storage::disk('local')->put(self::CURSOR, $now->toDateTimeString());
            }

            return self::SUCCESS;
        }
        if ($this->option('dry')) {
            return self::SUCCESS;
        }

        $to = array_filter(array_map('trim', explode(',', (string) config('logging.digest_to'))));
        if (!$to) {
            $to = User::active()->whereIn('role', [0, 1])->get()
                ->filter(fn ($u) => AssistantAccess::isFullAdmin($u) && filter_var($u->email, FILTER_VALIDATE_EMAIL))->pluck('email')->unique()->values()->all();
        }
        $to = \App\Support\OwnerMail::with($to);
        if (!$to) {
            $this->warn('Chưa có người nhận (LOG_DIGEST_TO trống, không có email Admin).');

            return self::SUCCESS;
        }
        try {
            Mail::to($to)->send(new FinanceMail('⚠️ Medicen: ' . $nErr . ' lỗi hệ thống từ ' . $since->format('d/m H:i'), 'emails.system.errors', [
                'errors' => array_slice($errors, 0, 40),
                'warnings' => array_slice($warnings, 0, 15),
                'since' => $since,
                'until' => $now,
                'total' => $nErr,
                'kinds' => count($errors),
            ]));
            $this->info('Đã gửi email: ' . implode(', ', $to));
            if (!$manual) {
                Storage::disk('local')->put(self::CURSOR, $now->toDateTimeString());
            }
        } catch (Throwable $e) {
            // Không lưu vị trí: lần sau gửi lại
            $this->error('Gửi email lỗi: ' . $e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** Các tệp log có thể chứa dòng sau $since (laravel.log và laravel-YYYY-MM-DD.log khi dùng kênh daily) */
    private function files(Carbon $since): array
    {
        return collect(glob(storage_path('logs/laravel*.log')) ?: [])
            ->filter(fn ($f) => @filemtime($f) >= $since->getTimestamp())->values()->all();
    }

    /** Tách log thành từng mục: thời gian, mức, dòng thông báo, chỗ lỗi (tệp:dòng), mô tả lỗi ngắn */
    private function entries(string $file): \Generator
    {
        $size = (int) @filesize($file);
        $fh = @fopen($file, 'r');
        if (!$fh) {
            return;
        }
        if ($size > self::MAX_READ) {
            fseek($fh, $size - self::MAX_READ);
            fgets($fh); // bỏ dòng cắt dở
        }
        while (($line = fgets($fh)) !== false) {
            if (!preg_match('/^\[(\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d)[^\]]*\] [\w-]+\.([A-Z]+): (.*)$/', rtrim($line), $m)) {
                continue;
            }
            yield $this->parse(Carbon::parse($m[1]), $m[2], $m[3]);
        }
        fclose($fh);
    }

    private function parse(Carbon $at, string $level, string $text): array
    {
        $where = null;
        $detail = null;
        // Lỗi chưa bắt (trang lỗi 500, lệnh hỏng): "... {"exception":"[object] (Lớp(code: 0): mô tả at /đường/dẫn.php:123)"
        if (preg_match('/"exception":"\[object\] \(([^(]+)\(code: [^)]*\): (.*) at (\/[^:"]+):(\d+)\)/', $text, $x)) {
            $where = str_replace(base_path() . '/', '', stripslashes($x[3])) . ':' . $x[4];
            $detail = class_basename(stripslashes($x[1]));
        } elseif (preg_match('/"error":"((?:[^"\\\\]|\\\\.)*)/u', $text, $x)) {
            // Lỗi ghi kèm mô tả (Log::error('…', ['error' => …])); mô tả nhiều dòng thì log chỉ có dòng đầu ở đây
            $detail = stripslashes($x[1]);
        }
        // Dòng thông báo: bỏ phần dữ liệu kèm theo ({…} / [stacktrace])
        $message = trim(preg_replace('/\s*(\{".*|\[\]|\{\})\s*$/su', '', $text));
        $message = mb_substr($message, 0, 300);
        $detail = $detail !== null ? mb_substr(preg_replace('/\s+/u', ' ', $detail), 0, 300) : null;
        // Gom lỗi giống nhau: bỏ số (mã đơn, id, giờ…) khỏi khóa
        $key = $level . '|' . preg_replace('/\d+/', '#', mb_substr($message, 0, 160)) . '|' . ($where ?? preg_replace('/\d+/', '#', mb_substr((string) $detail, 0, 80)));

        return compact('at', 'level', 'message', 'where', 'detail', 'key');
    }
}
