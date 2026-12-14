<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chi phí AI (trang Chi phí AI, chỉ Admin):
 * - ai_cost_days : chi phí Anthropic báo theo ngày (UTC) × model × sản phẩm × loại chi phí, lấy bằng Admin API (ai:cost-sync)
 * - ai_topups    : số dư đầu kỳ / các lần nạp tiền Admin tự ghi (Anthropic không có API số dư) → ước tính còn lại
 * - ai_call_logs : mỗi lần web gọi AI: chức năng, model, token, chi phí ước tính (không lưu nội dung câu hỏi)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('ai_cost_days')) {
            Schema::create('ai_cost_days', function (Blueprint $t) {
                $t->id();
                $t->date('day');
                $t->string('model', 80)->default('');
                $t->string('product', 40)->default('');
                $t->string('cost_type', 40)->default('');
                $t->decimal('amount_usd', 12, 4)->default(0);
                $t->decimal('list_usd', 12, 4)->default(0);
                $t->unsignedInteger('requests')->nullable();
                $t->timestamps();
                $t->unique(['day', 'model', 'product', 'cost_type'], 'ai_cost_days_key');
            });
        }
        if (!Schema::hasTable('ai_topups')) {
            Schema::create('ai_topups', function (Blueprint $t) {
                $t->id();
                $t->string('kind', 20)->default('nap'); // nap: nạp tiền | dau_ky: số dư thật xem trên Console tại ngày đó
                $t->date('paid_on');
                $t->decimal('amount_usd', 12, 2);
                $t->string('note', 300)->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamps();
            });
        }
        if (!Schema::hasTable('ai_call_logs')) {
            Schema::create('ai_call_logs', function (Blueprint $t) {
                $t->id();
                $t->string('feature', 60)->index();
                $t->string('model', 80)->nullable();
                $t->unsignedInteger('calls')->default(1);
                $t->unsignedBigInteger('input_tokens')->default(0);
                $t->unsignedBigInteger('output_tokens')->default(0);
                $t->unsignedBigInteger('cache_read_tokens')->default(0);
                $t->unsignedBigInteger('cache_write_tokens')->default(0);
                $t->unsignedInteger('web_searches')->default(0);
                $t->decimal('cost_usd', 10, 5)->default(0);
                $t->unsignedBigInteger('user_id')->nullable();
                $t->timestamp('created_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_call_logs');
        Schema::dropIfExists('ai_topups');
        Schema::dropIfExists('ai_cost_days');
    }
};
