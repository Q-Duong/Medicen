<?php

namespace App\Services\AiCost;

use Anthropic\Client;
use App\Models\AiCostDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Lấy chi phí từ Anthropic (Usage and Cost Analytics API, beta) bằng Admin API key: theo ngày (UTC) × model × sản phẩm × loại
 * chi phí, ghi đè vào ai_cost_days. Số liệu trễ 4–24 giờ nên mỗi lần lấy lại vài ngày gần nhất.
 * Anthropic chưa có API số dư tiền nạp: còn lại = số dư đầu kỳ / tiền nạp (ai_topups) − chi phí.
 */
class CostSync
{
    public const EARLIEST = '2026-01-01';

    public static function configured(): bool
    {
        return (string) config('ai_cost.admin_key') !== '';
    }

    /** @return array{days:int, rows:int, total_usd:float, refreshed_at:?string} */
    public function sync(int $days = 7): array
    {
        if (!self::configured()) {
            throw new RuntimeException('Chưa có Admin API key (ANTHROPIC_ADMIN_KEY trong .env).');
        }
        $client = new Client(apiKey: (string) config('ai_cost.admin_key'));
        $end = CarbonImmutable::now('UTC')->addDay()->startOfDay();
        $start = $end->subDays(max(1, min($days, 365)));
        $floor = CarbonImmutable::parse(self::EARLIEST, 'UTC');
        $start = $start->lt($floor) ? $floor : $start;
        $start = $start->gt($end->subDays(365)) ? $start : $end->subDays(365);

        $rows = 0;
        $total = 0.0;
        $refreshed = null;
        // Mỗi lần gọi tối đa 31 ngày
        for ($from = $start; $from->lt($end); $from = $from->addDays(31)) {
            $to = $from->addDays(31)->min($end);
            $page = $client->beta->organization->analytics->cost->list(
                startingAt: $from,
                endingAt: $to,
                groupBy: ['model', 'product', 'cost_type'],
                timeBucketWidth: '1d',
                limit: 1000,
                betas: ['analytics-usage-cost-2026-08-24'],
                requestOptions: ['timeout' => 60, 'maxRetries' => 2],
            );
            $fresh = [];
            foreach ($page->pagingEachItem() as $item) {
                $day = CarbonImmutable::instance($item->startingAt)->utc()->toDateString();
                $key = $day . '|' . ($item->group->model ?? '') . '|' . ($item->group->product ?? '') . '|' . ($item->group->costType ?? '');
                $usd = (float) $item->cost->amount / 100;   // amount: cent, sau giảm giá, trước tín dụng
                $list = (float) $item->cost->listAmount / 100;
                $fresh[$key] = [
                    'day' => $day,
                    'model' => (string) ($item->group->model ?? ''),
                    'product' => (string) ($item->group->product ?? ''),
                    'cost_type' => (string) ($item->group->costType ?? ''),
                    'amount_usd' => ($fresh[$key]['amount_usd'] ?? 0) + $usd,
                    'list_usd' => ($fresh[$key]['list_usd'] ?? 0) + $list,
                    'requests' => ($fresh[$key]['requests'] ?? 0) + (int) ($item->cost->requests ?? 0),
                ];
                $total += $usd;
            }
            $refreshed = $page->dataRefreshedAt ?? $refreshed;
            // Ghi đè các ngày trong khoảng (số liệu ngày gần có thể còn thay đổi)
            AiCostDay::where('day', '>=', $from->toDateString())->where('day', '<', $to->toDateString())->delete();
            foreach (array_chunk(array_values($fresh), 200) as $chunk) {
                $now = now();
                AiCostDay::insert(array_map(fn ($r) => $r + ['created_at' => $now, 'updated_at' => $now], $chunk));
            }
            $rows += count($fresh);
        }
        $refreshedAt = $refreshed instanceof \DateTimeInterface ? CarbonImmutable::instance($refreshed)->toIso8601String() : null;
        Cache::forever('ai_cost.synced', ['at' => now()->toIso8601String(), 'refreshed_at' => $refreshedAt]);

        return ['days' => (int) $start->diffInDays($end), 'rows' => $rows, 'total_usd' => round($total, 4), 'refreshed_at' => $refreshedAt];
    }
}
