<?php

namespace App\Console\Commands;

use App\Mail\FinanceMail;
use App\Models\Tax\TaxKnowledge;
use App\Models\Tax\TaxUpdateRun;
use App\Services\Tax\TaxAlerts;
use App\Services\Tax\TaxKnowledgeBase;
use App\Services\Tax\TaxResearcher;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Cập nhật thuế mỗi sáng (xem App\Console\Kernel, config tax.daily_at):
 *  1. Học lại từ dữ liệu công ty (TaxKnowledgeBase::learnFromData)
 *  2. AI tìm web quy định thuế mới → Kiến thức thuế (chờ kế toán xác nhận)
 *  3. Email tổng hợp cho kế toán: chỉ gửi khi có điều mới (quy định mới, đơn mới quá hạn xuất HĐ / HĐ mới cần kiểm tra, hạn nộp trong 7 ngày, …)
 */
class TaxDaily extends Command
{
    protected $signature = 'tax:daily {--no-web : Không tìm web} {--no-mail : Không gửi email} {--dry-run : In nội dung email, không gửi, không lưu lần chạy}';

    protected $description = 'Cập nhật thuế hằng ngày: học từ dữ liệu, AI tìm quy định mới, email cảnh báo thuế cho kế toán';

    public function handle(TaxKnowledgeBase $kb, TaxAlerts $alerts, TaxResearcher $researcher): int
    {
        $run = new TaxUpdateRun(['kind' => 'daily', 'status' => 'ok']);
        $notes = [];

        // 1. Dữ liệu công ty
        try {
            $d = $kb->learnFromData();
            $run->updated_items = $d['new'] + $d['updated'];
            $notes[] = "Học từ dữ liệu: {$d['new']} mới, {$d['updated']} cập nhật.";
        } catch (Throwable $e) {
            $notes[] = 'Học từ dữ liệu lỗi: ' . $e->getMessage();
            Log::error('tax:daily learnFromData', ['error' => $e->getMessage()]);
        }

        // 2. Tìm web
        $newItems = collect();
        if (!$this->option('no-web') && config('tax.research.enabled') && config('claude.api_key')) {
            try {
                $r = $researcher->daily($kb->knownTitles());
                foreach ($r['items'] as $it) {
                    if ($k = $kb->add($it, 'web')) {
                        $newItems->push($k);
                    }
                }
                $run->fill(['new_items' => $newItems->count(), 'searches' => $r['searches'], 'input_tokens' => $r['input_tokens'], 'output_tokens' => $r['output_tokens']]);
                $notes[] = 'Tìm web: ' . count($r['items']) . " mục, {$newItems->count()} mới ({$r['searches']} lượt tìm).";
                if ($r['summary'] !== '') {
                    $notes[] = $r['summary'];
                }
            } catch (Throwable $e) {
                $run->status = 'error';
                $run->error = 'Tìm web: ' . mb_substr($e->getMessage(), 0, 1000);
                $notes[] = 'Tìm web lỗi: ' . mb_substr($e->getMessage(), 0, 300);
                Log::error('tax:daily research', ['error' => $e->getMessage()]);
            }
        } else {
            $notes[] = 'Không tìm web (tắt hoặc chưa có API key).';
        }

        // 3. Cảnh báo + so với lần chạy trước
        $ov = $alerts->overview();
        $prev = TaxUpdateRun::where('kind', 'daily')->whereNotNull('snapshot')->latest('id')->first()?->snapshot ?? [];
        $fresh = fn (string $k) => array_values(array_diff($ov['ids'][$k] ?? [], $prev[$k] ?? []));
        $news = [
            'invoice_pending' => $fresh('invoice_pending'),
            'invoice_check' => $fresh('invoice_check'),
            'adjust' => $fresh('adjust'),
        ];
        $dueSoon = $alerts->dueSoon();
        $pendingKnowledge = TaxKnowledge::where('status', 'pending')->count();
        $run->snapshot = $ov['ids'];
        $run->summary = mb_substr(implode("\n", $notes), 0, 5000);

        $hasNews = $newItems->isNotEmpty() || $dueSoon || array_filter($news) || (int) ($ov['hoa_don']['cuoi_nam']['so_don'] ?? 0) > 0;
        $this->info(implode("\n", $notes));
        $this->line('Mới so với lần trước: ' . json_encode(array_map('count', $news)) . ' · hạn trong 7 ngày: ' . count($dueSoon) . ' · quy định mới: ' . $newItems->count());

        if ($this->option('dry-run')) {
            $this->line(json_encode(['news' => $news, 'due' => $dueSoon], JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }
        $run->save();

        if ($this->option('no-mail') || !$hasNews) {
            $this->line($hasNews ? 'Không gửi email (--no-mail).' : 'Không có gì mới: không gửi email.');

            return self::SUCCESS;
        }
        $to = config('tax.digest_to') ?: FinanceAlerts::recipients();
        if (!$to) {
            $this->warn('Chưa có người nhận (TAX_DIGEST_TO / FINANCE_REPORT_TO trống).');

            return self::SUCCESS;
        }
        $subject = '🧾 Thuế ' . Carbon::today()->format('d/m') . ': '
            . implode(' · ', array_filter([
                $newItems->count() ? $newItems->count() . ' quy định mới' : null,
                $dueSoon ? count($dueSoon) . ' hạn nộp sắp tới' : null,
                count($news['invoice_pending']) ? count($news['invoice_pending']) . ' đơn mới quá hạn xuất HĐ' : null,
                count($news['invoice_check']) ? count($news['invoice_check']) . ' HĐ mới cần kiểm tra' : null,
                count($news['adjust']) ? count($news['adjust']) . ' đơn cần HĐ điều chỉnh' : null,
            ]) ?: ['nhắc xuất hóa đơn cuối năm']);
        try {
            Mail::to($to)->send(new FinanceMail($subject, 'emails.tax.daily', [
                'ov' => $ov, 'news' => $news, 'dueSoon' => $dueSoon, 'newItems' => $newItems, 'pendingKnowledge' => $pendingKnowledge,
                'url' => route('tax.index'),
            ]));
            $this->info('Đã gửi email: ' . implode(', ', $to));
        } catch (Throwable $e) {
            Log::error('Gửi email thuế hằng ngày lỗi', ['error' => $e->getMessage()]);
            $this->error('Gửi email lỗi: ' . $e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
