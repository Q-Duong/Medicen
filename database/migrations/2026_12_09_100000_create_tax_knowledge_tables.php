<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kiến thức thuế (bộ nhớ thuế của web): quy định đã học (nạp ban đầu, tìm web hằng ngày, kế toán tự thêm) + điều rút ra từ dữ liệu công ty.
 * Lần cập nhật: mỗi lần chạy tax:daily / tax:learn (số mục mới, số lượt tìm web, token, lỗi).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('tax_knowledge')) {
            Schema::create('tax_knowledge', function (Blueprint $t) {
                $t->id();
                $t->string('topic', 30)->index();          // config('tax.topics')
                $t->string('title', 255);
                $t->text('content');
                $t->string('legal_ref', 255)->nullable();   // Văn bản: "NĐ 70/2025/NĐ-CP, Điều 9"
                $t->date('effective_from')->nullable();
                $t->date('effective_to')->nullable();
                $t->string('source_name', 120)->nullable();
                $t->string('source_url', 500)->nullable();
                $t->string('status', 12)->default('pending')->index(); // pending | confirmed | rejected | expired
                $t->string('origin', 12)->default('seed');  // seed | web | data | manual
                $t->string('fingerprint', 64)->unique();    // chống trùng (mục từ dữ liệu: cập nhật lại theo khóa này)
                $t->string('impact', 8)->default('normal'); // high | normal | low: ảnh hưởng tới công ty
                $t->date('found_on')->nullable();
                $t->foreignId('confirmed_by')->nullable();
                $t->timestamp('confirmed_at')->nullable();
                $t->text('note')->nullable();               // ghi chú của kế toán
                $t->timestamps();
            });
        }
        if (!Schema::hasTable('tax_update_runs')) {
            Schema::create('tax_update_runs', function (Blueprint $t) {
                $t->id();
                $t->string('kind', 12);                     // daily | full | seed | data
                $t->string('status', 10)->default('ok');    // ok | error | skipped
                $t->unsignedInteger('new_items')->default(0);
                $t->unsignedInteger('updated_items')->default(0);
                $t->unsignedInteger('searches')->default(0);
                $t->unsignedInteger('input_tokens')->default(0);
                $t->unsignedInteger('output_tokens')->default(0);
                $t->text('summary')->nullable();
                $t->text('error')->nullable();
                $t->json('snapshot')->nullable();           // cảnh báo hôm nay (để email chỉ báo điều mới so với hôm trước)
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_update_runs');
        Schema::dropIfExists('tax_knowledge');
    }
};
