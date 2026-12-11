<?php

namespace App\Services\Mcp;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Token OAuth cho kết nối Claude cá nhân (config/mcp.php). Chỉ lưu mã băm sha256 của token.
 */
class McpAuth
{
    public static function allowed(?User $user): bool
    {
        return $user !== null && config('mcp.enabled') && in_array((int) $user->id, config('mcp.user_ids', []), true);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Tạo token mới, trả về chuỗi gốc (chỉ đưa cho Claude một lần) */
    public function issue(string $type, string $clientId, int $userId, \DateTimeInterface $expires, array $extra = []): string
    {
        $token = 'mdc_' . $type[0] . '_' . Str::random(48);
        DB::table('mcp_tokens')->insert($extra + [
            'type' => $type, 'token_hash' => self::hash($token), 'client_id' => $clientId, 'user_id' => $userId,
            'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $token;
    }

    /** Token còn hiệu lực (đúng loại, chưa hết hạn, chưa thu hồi) */
    public function find(?string $token, string $type): ?object
    {
        if (!$token) {
            return null;
        }

        return DB::table('mcp_tokens')->where('token_hash', self::hash($token))->where('type', $type)
            ->whereNull('revoked_at')->where('expires_at', '>', now())->first();
    }

    public function revoke(int $id): void
    {
        DB::table('mcp_tokens')->where('id', $id)->update(['revoked_at' => now(), 'updated_at' => now()]);
    }

    /** Cặp access + refresh token */
    public function pair(string $clientId, int $userId): array
    {
        $access = $this->issue('access', $clientId, $userId, now()->addMinutes(config('mcp.access_minutes', 60)));
        $refresh = $this->issue('refresh', $clientId, $userId, now()->addDays(config('mcp.refresh_days', 30)));

        return [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => config('mcp.access_minutes', 60) * 60,
            'refresh_token' => $refresh,
            'scope' => 'medicen',
        ];
    }

    /** Thu hồi mọi token của một ứng dụng (ngắt kết nối) */
    public function revokeClient(string $clientId): int
    {
        return DB::table('mcp_tokens')->where('client_id', $clientId)->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]);
    }
}
