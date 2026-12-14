<?php

namespace App\Console\Commands;

use App\Services\AiCost\CostSync;
use Illuminate\Console\Command;
use Throwable;

/** Lấy chi phí AI từ Anthropic về trang Chi phí AI (cần ANTHROPIC_ADMIN_KEY). Hằng ngày lấy lại 7 ngày gần nhất. */
class AiCostSync extends Command
{
    protected $signature = 'ai:cost-sync {--days=7 : Lấy lại bao nhiêu ngày gần nhất (tối đa 365, không trước 01/01/2026)}';

    protected $description = 'Lấy chi phí AI theo ngày từ Anthropic (Admin API)';

    public function handle(CostSync $sync): int
    {
        if (!CostSync::configured()) {
            $this->line('Chưa có ANTHROPIC_ADMIN_KEY: bỏ qua.');

            return self::SUCCESS;
        }
        try {
            $r = $sync->sync((int) $this->option('days'));
            $this->info("Đã lấy {$r['days']} ngày, {$r['rows']} dòng, tổng \${$r['total_usd']}" . ($r['refreshed_at'] ? " (số liệu đủ tới {$r['refreshed_at']})" : '') . '.');
        } catch (Throwable $e) {
            report($e);
            $this->error('Lấy chi phí lỗi: ' . $e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
