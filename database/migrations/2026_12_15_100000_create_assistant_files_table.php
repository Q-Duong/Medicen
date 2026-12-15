<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// File thả vào khung chat Trợ lý Kế toán: lưu tạm, nhận loại, chờ người dùng bấm Nhập vào đúng trang
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('assistant_files')) {
            return;
        }
        Schema::create('assistant_files', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('department', 30)->default('ke_toan');
            $t->string('original_name');
            $t->string('path');
            $t->string('ext', 10);
            $t->unsignedBigInteger('size')->default(0);
            $t->string('kind', 30)->nullable();        // misa_so | bang_ke | hop_dong_khach | bctc | hop_dong_khac | hoa_don | chung_tu | khac
            $t->string('title')->nullable();
            $t->text('summary')->nullable();
            $t->json('detail')->nullable();            // sheet sổ MISA, kỳ, bên liên quan, độ chắc chắn
            $t->string('status', 20)->default('cho');  // cho | da_nhap | da_mo | bo
            $t->text('result')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_files');
    }
};
