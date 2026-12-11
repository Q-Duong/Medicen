<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kết nối Claude cá nhân của giám đốc (MCP + OAuth, xem config/mcp.php):
 * - mcp_clients: ứng dụng đã đăng ký (Claude tự đăng ký khi thêm connector)
 * - mcp_tokens : mã cấp quyền (code), token truy cập (access), token làm mới (refresh) — chỉ lưu mã băm sha256
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('mcp_clients')) {
            Schema::create('mcp_clients', function (Blueprint $t) {
                $t->id();
                $t->string('client_id', 64)->unique();
                $t->string('name')->nullable();
                $t->text('redirect_uris');
                $t->timestamps();
            });
        }
        if (!Schema::hasTable('mcp_tokens')) {
            Schema::create('mcp_tokens', function (Blueprint $t) {
                $t->id();
                $t->string('type', 10); // code | access | refresh
                $t->char('token_hash', 64)->unique();
                $t->string('client_id', 64)->index();
                $t->unsignedBigInteger('user_id')->index();
                $t->string('code_challenge', 128)->nullable();
                $t->text('redirect_uri')->nullable();
                $t->dateTime('expires_at');
                $t->dateTime('revoked_at')->nullable();
                $t->dateTime('last_used_at')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_tokens');
        Schema::dropIfExists('mcp_clients');
    }
};
