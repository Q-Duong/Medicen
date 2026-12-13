<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Khóa tài khoản người đã nghỉ thay cho xóa: không đăng nhập được, giữ nguyên KPI / việc / nhật ký cũ
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'locked_at')) {
            Schema::table('users', function (Blueprint $t) {
                $t->dateTime('locked_at')->nullable()->after('department');
                $t->unsignedBigInteger('locked_by')->nullable()->after('locked_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'locked_at')) {
            Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['locked_at', 'locked_by']));
        }
    }
};
