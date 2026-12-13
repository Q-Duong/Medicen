<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Theo dõi bài học trợ lý có hiệu quả không: lần quét hằng ngày (assistant:gaps) đánh dấu lượt hỏi thuộc tình huống của bài học,
 * trợ lý làm đạt hay chưa đạt (tính từ version_at: lúc duyệt / sửa nội dung lần gần nhất). Tình huống mới lặp lại bài học cũ
 * ghi related_lesson_id để Admin viết lại bài học.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('assistant_lessons', 'ok_count')) {
            Schema::table('assistant_lessons', function (Blueprint $t) {
                $t->unsignedInteger('ok_count')->default(0)->after('active');
                $t->unsignedInteger('fail_count')->default(0)->after('ok_count');
                $t->dateTime('last_used_at')->nullable()->after('fail_count');
                $t->dateTime('version_at')->nullable()->after('last_used_at');
            });
            DB::table('assistant_lessons')->update(['version_at' => DB::raw('COALESCE(updated_at, created_at)')]);
        }
        if (!Schema::hasColumn('assistant_gaps', 'related_lesson_id')) {
            Schema::table('assistant_gaps', function (Blueprint $t) {
                $t->unsignedBigInteger('related_lesson_id')->nullable()->after('proposed_lesson')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('assistant_lessons', 'ok_count')) {
            Schema::table('assistant_lessons', fn (Blueprint $t) => $t->dropColumn(['ok_count', 'fail_count', 'last_used_at', 'version_at']));
        }
        if (Schema::hasColumn('assistant_gaps', 'related_lesson_id')) {
            Schema::table('assistant_gaps', fn (Blueprint $t) => $t->dropColumn('related_lesson_id'));
        }
    }
};
