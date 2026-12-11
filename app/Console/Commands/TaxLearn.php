<?php

namespace App\Console\Commands;

use App\Models\Tax\TaxUpdateRun;
use App\Services\Tax\TaxKnowledgeBase;
use App\Services\Tax\TaxResearcher;
use Illuminate\Console\Command;
use Throwable;

/**
 * Nạp / học Kiến thức thuế:
 *   tax:learn --seed            nạp kiến thức ban đầu (hội thảo MISA 05/12/2026 + điều Giám đốc đã xác nhận)
 *   tax:learn --data            học từ dữ liệu công ty (sổ MISA, Công nợ, Sổ VCB)
 *   tax:learn --full [--topic=] AI tìm web học lại toàn bộ từng chủ đề (tốn phí API, chạy tay khi cần)
 */
class TaxLearn extends Command
{
    protected $signature = 'tax:learn {--seed} {--data} {--full : AI tìm web theo từng chủ đề} {--topic=* : Chỉ các chủ đề này (khóa trong config tax.topics)}';

    protected $description = 'Nạp / học Kiến thức thuế (ban đầu, từ dữ liệu công ty, hoặc tìm web toàn bộ)';

    public function handle(TaxKnowledgeBase $kb, TaxResearcher $researcher): int
    {
        if (!$this->option('seed') && !$this->option('data') && !$this->option('full')) {
            $this->warn('Chọn --seed, --data hoặc --full.');

            return self::INVALID;
        }
        if ($this->option('seed')) {
            $r = $kb->seed();
            TaxUpdateRun::create(['kind' => 'seed', 'new_items' => $r['new'], 'summary' => "Nạp ban đầu: {$r['new']} mục mới, {$r['skipped']} đã có."]);
            $this->info("Nạp ban đầu: {$r['new']} mục mới, {$r['skipped']} đã có.");
        }
        if ($this->option('data')) {
            $r = $kb->learnFromData();
            TaxUpdateRun::create(['kind' => 'data', 'new_items' => $r['new'], 'updated_items' => $r['updated'], 'summary' => "Học từ dữ liệu: {$r['new']} mới, {$r['updated']} cập nhật."]);
            $this->info("Học từ dữ liệu công ty: {$r['new']} mục mới, {$r['updated']} mục cập nhật.");
        }
        if ($this->option('full')) {
            $topics = $this->option('topic') ?: array_diff(array_keys(config('tax.topics')), ['cong_ty', 'khac']);
            foreach ($topics as $topic) {
                $this->line("Tìm web chủ đề {$topic}…");
                try {
                    $r = $researcher->topic($topic, $kb->knownTitles());
                    $new = 0;
                    foreach ($r['items'] as $it) {
                        $new += $kb->add($it + ['topic' => $topic], 'web') ? 1 : 0;
                    }
                    TaxUpdateRun::create(['kind' => 'full', 'new_items' => $new, 'searches' => $r['searches'], 'input_tokens' => $r['input_tokens'],
                        'output_tokens' => $r['output_tokens'], 'summary' => "Chủ đề {$topic}: " . count($r['items']) . " mục tìm được, {$new} mục mới.\n" . $r['summary']]);
                    $this->info("  {$topic}: " . count($r['items']) . " mục, {$new} mới, {$r['searches']} lượt tìm, {$r['input_tokens']}/{$r['output_tokens']} token.");
                } catch (Throwable $e) {
                    TaxUpdateRun::create(['kind' => 'full', 'status' => 'error', 'error' => "Chủ đề {$topic}: " . $e->getMessage()]);
                    $this->error("  {$topic}: " . $e->getMessage());
                }
            }
        }

        return self::SUCCESS;
    }
}
