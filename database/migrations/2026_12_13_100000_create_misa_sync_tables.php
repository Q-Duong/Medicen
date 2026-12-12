<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Đồng bộ MISA AMIS Kế toán qua Open API:
 * - misa_debts        : công nợ phải thu / phải trả từng đối tượng lấy từ MISA (làm mới mỗi lần đồng bộ) để đối chiếu Công nợ web.
 * - misa_vouchers     : đề nghị sinh phiếu thu (tiền gửi / tiền mặt) web đẩy sang MISA, kết quả MISA trả về qua callback.
 * - misa_voucher_lines: từng đơn trong phiếu (để biết khoản thu nào đã đẩy, không đẩy trùng).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('misa_debts')) {
            Schema::create('misa_debts', function (Blueprint $t) {
                $t->id();
                $t->unsignedTinyInteger('data_type')->index(); // 0 phải thu, 1 phải trả
                $t->string('account_object_id', 64)->nullable();
                $t->string('code', 100)->index();
                $t->string('name')->nullable();
                $t->string('branch_name')->nullable();
                $t->decimal('debt_amount', 18, 2)->default(0);
                $t->decimal('invoice_debt_amount', 18, 2)->default(0);
                $t->unsignedBigInteger('unit_id')->nullable()->index();
                $t->dateTime('synced_at');
            });
        }
        if (!Schema::hasTable('misa_vouchers')) {
            Schema::create('misa_vouchers', function (Blueprint $t) {
                $t->id();
                $t->uuid('org_refid')->unique();
                $t->string('org_refno', 30);
                $t->unsignedTinyInteger('voucher_type'); // 1 thu tiền gửi, 5 thu tiền mặt
                $t->unsignedBigInteger('unit_id')->nullable()->index();
                $t->string('customer_code', 100)->nullable();
                $t->string('method', 10);
                $t->date('pay_date');
                $t->decimal('amount', 18, 2);
                $t->json('payload')->nullable();
                $t->string('status', 20)->default('da_gui')->index(); // da_gui | thanh_cong | loi | da_xoa
                $t->string('error_code', 60)->nullable();
                $t->text('error_message')->nullable();
                $t->unsignedBigInteger('pushed_by')->nullable();
                $t->dateTime('result_at')->nullable();
                $t->timestamps();
            });
        }
        if (!Schema::hasTable('misa_voucher_lines')) {
            Schema::create('misa_voucher_lines', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('misa_voucher_id')->index();
                $t->unsignedBigInteger('accountant_id')->index();
                $t->unsignedBigInteger('order_id');
                $t->decimal('amount', 18, 2);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('misa_voucher_lines');
        Schema::dropIfExists('misa_vouchers');
        Schema::dropIfExists('misa_debts');
    }
};
