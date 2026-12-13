<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Gắn nhân viên (KTV) với tài khoản đăng nhập: Lịch KTV nhận đúng người khỏi phải so họ tên trong hồ sơ
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('staffs', 'user_id')) {
            return;
        }
        Schema::table('staffs', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->after('staff_role')->index();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('staffs', 'user_id')) {
            Schema::table('staffs', fn (Blueprint $table) => $table->dropColumn('user_id'));
        }
    }
};
