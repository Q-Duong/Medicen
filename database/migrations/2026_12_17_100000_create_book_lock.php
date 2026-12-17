<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Khóa sổ nội bộ bằng mã trên điện thoại: khóa bí mật của từng tài khoản + nhật ký mở khóa */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            if (!Schema::hasColumn('users', 'totp_secret')) {
                $t->text('totp_secret')->nullable(); // mã hóa bằng APP_KEY
            }
            if (!Schema::hasColumn('users', 'totp_enabled_at')) {
                $t->timestamp('totp_enabled_at')->nullable();
            }
            if (!Schema::hasColumn('users', 'totp_last_step')) {
                $t->unsignedBigInteger('totp_last_step')->nullable(); // chặn dùng lại một mã
            }
        });

        if (!Schema::hasTable('book_unlocks')) {
            Schema::create('book_unlocks', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id')->index();
                $t->string('event', 20); // mo_khoa | sai_ma | cai_dat | khoa_tam | dat_lai
                $t->string('ip', 45)->nullable();
                $t->string('user_agent', 255)->nullable();
                $t->timestamp('created_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('book_unlocks');
        Schema::table('users', function (Blueprint $t) {
            foreach (['totp_secret', 'totp_enabled_at', 'totp_last_step'] as $c) {
                if (Schema::hasColumn('users', $c)) {
                    $t->dropColumn($c);
                }
            }
        });
    }
};
