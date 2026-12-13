<?php

namespace App\Console\Commands;

use App\Mail\FinanceMail;
use App\Models\AssistantGap;
use App\Models\User;
use App\Services\Claude\AssistantAccess;
use App\Services\Claude\GapFinder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Trợ lý học việc: quét chat mới của các trợ lý phòng ban, ghi các lần trợ lý trả lời chưa được (assistant_gaps).
 * --email: gửi email tổng hợp các tình huống mới chưa xử lý (lịch chạy thứ Hai).
 */
class AssistantGaps extends Command
{
    protected $signature = 'assistant:gaps {--email : Gửi email tổng hợp các tình huống chưa xử lý} {--no-scan : Không quét, chỉ gửi email} {--from-id= : Quét lại từ id tin nhắn này (không lưu vị trí)}';

    protected $description = 'Trợ lý học việc: tìm các lần trợ lý AI trả lời chưa được để Admin dạy thêm';

    public function handle(GapFinder $finder): int
    {
        if (!$this->option('no-scan')) {
            try {
                $r = $finder->scan(400, $this->option('from-id') !== null ? (int) $this->option('from-id') : null);
                $this->info("Đã quét {$r['scanned']} câu trả lời, tìm thấy {$r['found']} tình huống (tới tin nhắn #{$r['last_id']}).");
            } catch (Throwable $e) {
                $this->error('Quét lỗi: ' . $e->getMessage());

                return self::FAILURE;
            }
        }
        if (!$this->option('email')) {
            return self::SUCCESS;
        }

        $gaps = AssistantGap::with('user:id,name,profile_id', 'user.profile')->where('status', 'moi')->orderByDesc('id')->limit(60)->get();
        if ($gaps->isEmpty()) {
            $this->line('Không có tình huống mới: không gửi email.');

            return self::SUCCESS;
        }
        $to = config('claude.gaps_mail_to') ?: User::active()->whereIn('role', [0, 1])->get()
            ->filter(fn ($u) => AssistantAccess::isFullAdmin($u) && filter_var($u->email, FILTER_VALIDATE_EMAIL))->pluck('email')->unique()->values()->all();
        if (!$to) {
            $this->warn('Chưa có người nhận (ASSISTANT_GAPS_TO trống, không có email Admin).');

            return self::SUCCESS;
        }
        try {
            Mail::to($to)->send(new FinanceMail('🤖 Trợ lý học việc: ' . $gaps->count() . ' tình huống trợ lý chưa làm được', 'emails.assistant.gaps', [
                'gaps' => $gaps, 'url' => route('assistant_learning.index'),
            ]));
            $this->info('Đã gửi email: ' . implode(', ', $to));
        } catch (Throwable $e) {
            $this->error('Gửi email lỗi: ' . $e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
