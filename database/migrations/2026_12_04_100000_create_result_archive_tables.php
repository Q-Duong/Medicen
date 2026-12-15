<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Lưu trữ kết quả X-quang (bảng tổng) theo Đơn vị → Công ty → Đợt chụp → Người,
 * để khi làm kết quả mới so với lần trước của cùng đơn vị + công ty (vẫn bệnh / hết bệnh / mới bệnh).
 * Dữ liệu cũ nhập từ file bảng tổng (results:import-summaries); về sau bảng tổng do hệ thống tạo tự lưu vào đây.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('result_companies')) {
            Schema::create('result_companies', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->unsignedInteger('unit_id')->nullable()->comment('Đơn vị (units.id); null nếu chưa nhận ra');
                $table->string('unit_label', 191)->comment('Tên đơn vị như thư mục bảng tổng (chuẩn hóa)');
                $table->string('name', 500)->comment('Tên công ty như trên bảng tổng');
                $table->string('name_key', 191)->comment('Tên không dấu, bỏ ký tự thừa — để tìm / gộp');
                $table->unsignedBigInteger('merged_into_id')->nullable()->comment('Gộp vào công ty khác (tên viết khác nhau giữa các năm)');
                $table->timestamps();
                $table->unique(['unit_label', 'name_key']);
                $table->index('unit_id');
                $table->index('name_key');
            });
        }
        if (!Schema::hasTable('result_batches')) {
            Schema::create('result_batches', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->unsignedBigInteger('result_company_id');
                $table->unsignedBigInteger('order_id')->nullable()->comment('Đơn hàng tương ứng (nếu tìm được)');
                $table->date('shot_date')->nullable()->comment('Ngày chụp (ngày đầu nếu nhiều ngày)');
                $table->date('shot_date_to')->nullable();
                $table->string('body_part', 100)->nullable()->comment('Vùng chụp: PHỔI, CSTL, CSC, GỐI, VAI…');
                $table->unsignedInteger('total_declared')->nullable()->comment('Tổng số CAS ghi trên bảng tổng');
                $table->unsignedInteger('abnormal_declared')->nullable()->comment('Số bất thường ghi trên bảng tổng');
                $table->unsignedInteger('people_count')->default(0);
                $table->unsignedInteger('abnormal_count')->default(0);
                $table->string('source', 20)->default('import')->comment('import (file cũ) | upload | system');
                $table->string('source_file', 500)->nullable()->comment('Đường dẫn file gốc (tương đối)');
                $table->string('source_sheet', 100)->nullable();
                $table->string('source_hash', 64)->nullable()->comment('md5 file + sheet, chống nhập trùng');
                $table->json('meta')->nullable()->comment('Dòng tiêu đề, kiểu cột, cảnh báo khi đọc');
                $table->timestamps();
                $table->index('result_company_id');
                $table->index('order_id');
                $table->index('shot_date');
                $table->unique('source_hash');
            });
        }
        if (!Schema::hasTable('result_people')) {
            Schema::create('result_people', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->unsignedBigInteger('result_batch_id');
                $table->unsignedInteger('row_no')->nullable()->comment('Thứ tự dòng trên bảng tổng');
                $table->string('stt', 30)->nullable()->comment('STT / mã hồ sơ / SID (= STT máy)');
                $table->string('employee_code', 60)->nullable()->comment('Mã NV / MSNV');
                $table->string('record_code', 60)->nullable()->comment('Mã hồ sơ theo danh sách khách (kết quả tải lên theo đơn)');
                $table->string('machine_name', 191)->nullable()->comment('Tên kiểu máy chụp "001 TRAN VAN BONG 1965M" (kết quả tải lên)');
                $table->string('name', 191)->comment('Họ tên như trên bảng tổng');
                $table->string('name_key', 191)->comment('Họ tên không dấu, chữ hoa — để ghép người');
                $table->unsignedSmallInteger('birth_year')->nullable();
                $table->date('birth_date')->nullable();
                $table->char('gender', 1)->nullable()->comment('M | F');
                $table->boolean('is_abnormal')->default(false);
                $table->text('findings')->nullable()->comment('Mô tả / kết quả (các cột chi tiết gộp lại)');
                $table->text('conclusion')->nullable()->comment('Kết luận');
                $table->text('recommendation')->nullable()->comment('Đề nghị');
                $table->timestamps();
                $table->index('result_batch_id');
                $table->index(['name_key', 'birth_year']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('result_people');
        Schema::dropIfExists('result_batches');
        Schema::dropIfExists('result_companies');
    }
};
