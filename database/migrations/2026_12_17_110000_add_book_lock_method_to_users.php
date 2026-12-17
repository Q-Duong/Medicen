<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Khóa sổ nội bộ: mỗi tài khoản chọn nhận mã qua ứng dụng điện thoại (app) hay qua email (email), trống = chưa chọn.
 * book_lock_email: hộp thư thật nhận mã (tên đăng nhập cũ không phải mail thật), chỉ Admin nhập / sửa;
 * book_lock_email_verified_at: lần đầu nhập đúng mã gửi tới hộp thư đó.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'book_lock_method')) {
            Schema::table('users', function (Blueprint $t) {
                $t->string('book_lock_method', 10)->nullable()->after('totp_last_step');
            });
        }
        if (!Schema::hasColumn('users', 'book_lock_email')) {
            Schema::table('users', function (Blueprint $t) {
                $t->string('book_lock_email', 255)->nullable()->after('book_lock_method');
                $t->timestamp('book_lock_email_verified_at')->nullable()->after('book_lock_email');
            });
        }
    }

    public function down(): void
    {
        foreach (['book_lock_email_verified_at', 'book_lock_email', 'book_lock_method'] as $c) {
            if (Schema::hasColumn('users', $c)) {
                Schema::table('users', function (Blueprint $t) use ($c) {
                    $t->dropColumn($c);
                });
            }
        }
    }
};
