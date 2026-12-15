<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Biên bản bàn giao kết quả X-quang cho đơn vị (bảng thống kê số ca theo công ty; 1 lần bàn giao = 1 sheet trong file tháng).
 * rows: [{date, company, cases, note, order_ids[]}] — chụp lại lúc lập (số ca sửa tay được).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('result_handovers')) {
            return;
        }
        Schema::create('result_handovers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('unit_id')->index();
            $t->string('unit_label', 100);
            $t->date('handover_date');
            $t->string('month', 7)->index();          // tháng thống kê "2026-11"
            $t->json('rows');
            $t->json('order_ids');
            $t->unsignedInteger('total_cases')->default(0);
            $t->string('prepared_by', 100)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('result_handovers');
    }
};
