<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lịch sử "Đọc bảng kê" (Công nợ): mỗi lần AI đọc bảng kê / UNC khách gửi, hoặc trợ lý đối chiếu chữ dán vào chat.
 * Lưu kết quả đối chiếu (không lưu ảnh) để xem lại, đối chiếu lại theo Công nợ hiện tại, lọc Công nợ theo mã bảng kê.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payment_list_reads')) {
            return;
        }
        Schema::create('payment_list_reads', function (Blueprint $t) {
            $t->id();
            $t->string('token', 32)->unique();
            $t->string('source', 10)->default('anh'); // anh = đọc file ở trang Công nợ | tro_ly = trợ lý đối chiếu chữ dán vào
            $t->unsignedBigInteger('user_id')->nullable()->index();
            $t->string('unit')->nullable();
            $t->string('payer')->nullable();
            $t->date('list_date')->nullable();
            $t->unsignedInteger('line_count')->default(0);
            $t->bigInteger('sum_lines')->default(0);
            $t->bigInteger('amount_received')->nullable();
            $t->json('counts')->nullable();
            $t->json('order_ids')->nullable();
            $t->text('file_names')->nullable();
            $t->longText('result');
            $t->dateTime('rematched_at')->nullable();
            $t->timestamps();
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_list_reads');
    }
};
