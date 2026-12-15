<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - activity_daily_stats: mỗi người mỗi ngày làm gì, bao nhiêu lần, trên bao nhiêu đơn / mục, từ mấy giờ đến mấy giờ
 *   (tổng hợp từ activity_logs lúc 00:20; nhật ký gốc vẫn giữ nguyên). Dùng để biết thói quen công việc và dạy trợ lý.
 * - assistant_nudges: những lần web gợi ý "nhờ trợ lý làm giúp" khi thấy một việc lặp đi lặp lại, người dùng bấm gì.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('activity_daily_stats')) {
            Schema::create('activity_daily_stats', function (Blueprint $t) {
                $t->id();
                $t->date('day');
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('user_name', 120)->nullable();
                $t->string('area', 40);
                $t->string('action', 20);
                $t->unsignedInteger('events');            // số dòng nhật ký
                $t->unsignedInteger('subjects');          // số đơn / mục khác nhau
                $t->time('first_at')->nullable();
                $t->time('last_at')->nullable();
                $t->unsignedInteger('active_minutes');    // số khung 5 phút có thao tác × 5
                $t->unsignedInteger('peak_15m');          // nhiều nhất bao nhiêu lần trong một khung 15 phút
                $t->unsignedInteger('via_assistant')->default(0); // trong đó làm qua trợ lý AI
                $t->timestamps();
                $t->unique(['day', 'user_id', 'area', 'action'], 'ads_unique');
                $t->index(['user_id', 'day']);
            });
        }

        if (!Schema::hasTable('assistant_nudges')) {
            Schema::create('assistant_nudges', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id')->index();
                $t->string('pattern', 40);
                $t->json('context')->nullable();
                $t->dateTime('shown_at');
                $t->dateTime('clicked_at')->nullable();
                $t->dateTime('dismissed_at')->nullable();
                $t->boolean('muted')->default(false);
                $t->timestamps();
                $t->index(['user_id', 'pattern', 'shown_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_nudges');
        Schema::dropIfExists('activity_daily_stats');
    }
};
