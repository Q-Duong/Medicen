<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI phân tích chữ bác sĩ viết của người bất thường: câu mô tả theo bộ phận / kết luận / đề nghị (ai_split),
 * ai_split_hash = md5 chữ gốc lúc phân tích (chữ bác sĩ đổi → kết quả cũ không dùng nữa).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('result_people', 'ai_split')) {
            return;
        }
        Schema::table('result_people', function (Blueprint $t) {
            $t->json('ai_split')->nullable()->after('recommendation');
            $t->char('ai_split_hash', 32)->nullable()->after('ai_split');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('result_people', 'ai_split')) {
            Schema::table('result_people', function (Blueprint $t) {
                $t->dropColumn(['ai_split', 'ai_split_hash']);
            });
        }
    }
};
