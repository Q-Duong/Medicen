<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Cặp công ty tên gần giống nhưng Kết quả xác nhận là KHÁC công ty → không đề xuất gộp nữa. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('result_company_ignores')) {
            return;
        }
        Schema::create('result_company_ignores', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('a_id');
            $t->unsignedBigInteger('b_id');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['a_id', 'b_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('result_company_ignores');
    }
};
