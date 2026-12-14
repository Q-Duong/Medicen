<?php

namespace App\Services\AiCost;

use App\Models\AiCallLog;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ghi nhật ký mỗi lần web gọi AI (trang Chi phí AI): chức năng, model, token, chi phí ước tính theo config('ai_cost.prices').
 * Không lưu nội dung câu hỏi / trả lời. Lỗi khi ghi không bao giờ làm hỏng việc chính.
 */
class AiUsage
{
    /** Ghi từ kết quả messages->create (Anthropic\Messages\Message) */
    public static function message(string $feature, $message, ?int $userId = null): void
    {
        try {
            $u = $message->usage ?? null;
            if (!$u) {
                return;
            }
            self::record($feature, (string) ($message->model ?? ''), (int) ($u->inputTokens ?? 0), (int) ($u->outputTokens ?? 0),
                (int) ($u->cacheReadInputTokens ?? 0), (int) ($u->cacheCreationInputTokens ?? 0),
                (int) ($u->serverToolUse?->webSearchRequests ?? 0), 1, $userId);
        } catch (Throwable $e) {
            Log::warning('Ghi nhật ký gọi AI lỗi', ['feature' => $feature, 'error' => $e->getMessage()]);
        }
    }

    public static function record(string $feature, ?string $model, int $in, int $out, int $cacheRead = 0, int $cacheWrite = 0,
        int $searches = 0, int $calls = 1, ?int $userId = null): void
    {
        try {
            if ($in + $out + $cacheRead + $cacheWrite === 0 && $searches === 0) {
                return;
            }
            AiCallLog::create([
                'feature' => mb_substr($feature, 0, 60),
                'model' => $model ? mb_substr($model, 0, 80) : null,
                'calls' => max(1, $calls),
                'input_tokens' => $in,
                'output_tokens' => $out,
                'cache_read_tokens' => $cacheRead,
                'cache_write_tokens' => $cacheWrite,
                'web_searches' => $searches,
                'cost_usd' => self::estimate($model, $in, $out, $cacheRead, $cacheWrite, $searches),
                'user_id' => $userId ?? Auth::id(),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('Ghi nhật ký gọi AI lỗi', ['feature' => $feature, 'error' => $e->getMessage()]);
        }
    }

    /** Chi phí ước tính (USD). Model lạ: tính theo giá model mặc định. */
    public static function estimate(?string $model, int $in, int $out, int $cacheRead = 0, int $cacheWrite = 0, int $searches = 0): float
    {
        $prices = config('ai_cost.prices', []);
        $key = collect(array_keys($prices))->first(fn ($k) => $model && str_starts_with($model, $k)) ?? config('claude.model');
        $p = $prices[$key] ?? ['in' => 4, 'out' => 20, 'cache_read' => 0.2];

        return round(($in * $p['in'] + $out * $p['out'] + $cacheRead * ($p['cache_read'] ?? $p['in'] / 10) + $cacheWrite * $p['in'] * 1.25) / 1_000_000
            + $searches * (float) config('ai_cost.web_search_per_1000', 10) / 1000, 5);
    }
}
