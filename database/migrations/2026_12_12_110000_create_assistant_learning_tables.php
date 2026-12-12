<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trợ lý AI tự học từ chat:
 * - assistant_gaps   : tình huống trợ lý trả lời chưa được (từ chối / thiếu công cụ / trả lời sai / người dùng phải hỏi lại),
 *                      AI quét chat hằng ngày (assistant:gaps). Chép lại câu hỏi + câu trả lời để không mất khi chat cũ bị xóa (90 ngày).
 * - assistant_lessons: bài học Admin duyệt → gửi kèm đầu mỗi cuộc trò chuyện mới của trợ lý phòng đó.
 * - assistant_actions: việc trợ lý soạn sẵn cần người bấm xác nhận mới ghi vào web (vd nhập thu tiền nhiều đơn).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('assistant_gaps')) {
            Schema::create('assistant_gaps', function (Blueprint $t) {
                $t->id();
                $t->string('department', 30)->index();
                $t->unsignedBigInteger('conversation_id')->nullable()->index();
                $t->unsignedBigInteger('message_id')->nullable()->unique(); // câu trả lời của trợ lý bị đánh dấu
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('kind', 30); // tu_choi | thieu_cong_cu | tra_loi_sai | hoi_lai | thieu_du_lieu | loi
                $t->text('question');
                $t->text('answer');
                $t->text('summary')->nullable();     // AI tóm tắt: người dùng cần gì, trợ lý vướng ở đâu
                $t->text('suggestion')->nullable();  // AI gợi ý: thêm công cụ / sửa hướng dẫn / bài học
                $t->string('proposal', 20)->nullable();            // AI đề xuất: bai_hoc (dạy được ngay) | cong_cu (cần làm thêm) | khong
                $t->string('proposed_situation', 300)->nullable(); // bài học AI viết sẵn, Admin chỉ cần bấm Đồng ý
                $t->text('proposed_lesson')->nullable();
                $t->string('status', 20)->default('moi')->index(); // moi | da_hoc | can_lam_cong_cu | bo_qua
                $t->text('admin_note')->nullable();
                $t->unsignedBigInteger('handled_by')->nullable();
                $t->dateTime('handled_at')->nullable();
                $t->dateTime('asked_at')->nullable();
                $t->timestamps();
            });
        }
        if (!Schema::hasTable('assistant_lessons')) {
            Schema::create('assistant_lessons', function (Blueprint $t) {
                $t->id();
                $t->string('department', 30)->index();
                $t->string('situation', 300);   // khi người dùng hỏi / nhờ …
                $t->text('lesson');             // thì trợ lý làm thế nào (công cụ nào, trình bày ra sao)
                $t->boolean('active')->default(true);
                $t->unsignedBigInteger('gap_id')->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->timestamps();
            });
        }
        if (!Schema::hasTable('assistant_actions')) {
            Schema::create('assistant_actions', function (Blueprint $t) {
                $t->id();
                $t->string('token', 32)->unique();
                $t->string('department', 30);
                $t->string('type', 40);          // nhap_thu_tien
                $t->unsignedBigInteger('user_id')->nullable();          // người đang chat khi trợ lý soạn
                $t->unsignedBigInteger('conversation_id')->nullable();
                $t->string('title', 300);
                $t->json('payload');
                $t->string('status', 20)->default('cho_xac_nhan')->index(); // cho_xac_nhan | da_ap_dung | da_huy
                $t->json('result')->nullable();
                $t->unsignedBigInteger('decided_by')->nullable();
                $t->dateTime('decided_at')->nullable();
                $t->dateTime('expires_at')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_actions');
        Schema::dropIfExists('assistant_lessons');
        Schema::dropIfExists('assistant_gaps');
    }
};
