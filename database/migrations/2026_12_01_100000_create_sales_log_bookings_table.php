<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Nhật ký trao đổi khách → đơn hàng: mỗi đợt chụp AI đọc được trong tin nhắn (ngày, buổi, công ty, số ca…) là một dòng.
 * Sales bấm "Lên đơn" → form Thêm đơn điền sẵn → lưu thì dòng được nối với đơn (order_id).
 * Đối chiếu cuối ngày: đợt chưa lên đơn / đơn đã bị xóa mà nhật ký chưa ghi hủy thì nhắc Sales.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sales_log_bookings')) {
            Schema::create('sales_log_bookings', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->unsignedBigInteger('sales_log_id');
                $table->unsignedSmallInteger('position')->default(1)->comment('Thứ tự đợt trong tin nhắn');
                $table->json('data')->comment('AI đọc: ngày, buổi, giờ, công ty, địa chỉ, người liên hệ, số ca, dịch vụ, in phim / phiếu, ghi chú');
                $table->string('status', 20)->default('pending')->comment('pending (chưa lên đơn) | created (đã lên đơn) | cancelled (khách không chụp / bỏ qua) | change (là đổi lịch đơn cũ)');
                $table->unsignedBigInteger('order_id')->nullable()->comment('Đơn đã lên từ đợt này');
                $table->unsignedBigInteger('related_order_id')->nullable()->comment('Đơn cũ có thể đang bị đổi lịch');
                $table->string('note', 500)->nullable()->comment('Lý do hủy / bỏ qua, đơn đã bị xóa…');
                $table->unsignedBigInteger('resolved_by')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->timestamps();
                $table->index('sales_log_id');
                $table->index('order_id');
                $table->index('status');
            });
        }
        // Đã cho AI đọc đợt chụp chưa (nhật ký cũ chưa đọc thì hiện nút "Đọc tin nhắn để lên đơn")
        if (Schema::hasTable('sales_logs') && !Schema::hasColumn('sales_logs', 'bookings_read_at')) {
            Schema::table('sales_logs', function (Blueprint $table) {
                $table->timestamp('bookings_read_at')->nullable()->after('ai_error');
            });
        }
        // Số điện thoại tìm thấy trong đoạn chat (lấy ở máy chủ, không gửi AI) để điền đơn; raw_text lưu bản đã che
        if (Schema::hasTable('sales_logs') && !Schema::hasColumn('sales_logs', 'phones')) {
            Schema::table('sales_logs', function (Blueprint $table) {
                $table->string('phones', 191)->nullable()->after('raw_text')->comment('SĐT trong đoạn chat, cách nhau dấu phẩy (chỉ dùng điền đơn)');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_log_bookings');
        foreach (['phones', 'bookings_read_at'] as $col) {
            if (Schema::hasColumn('sales_logs', $col)) {
                Schema::table('sales_logs', fn (Blueprint $t) => $t->dropColumn($col));
            }
        }
    }
};
