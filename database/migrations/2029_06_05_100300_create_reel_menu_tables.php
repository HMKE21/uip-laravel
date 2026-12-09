<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الريلز — قايمة الثلاث نقاط (بند 6):
 *
 *  reel_reports    إبلاغ عن ريل (سبب + تفاصيل) — بلاغ واحد لكل مستخدم على كل ريل، والأدمن بيراجعه (status)
 *  reel_hides      "عرض أقل" — ريل المستخدم مش عايز يشوفه تاني في الفيد (+ سبب اختياري)
 *  reel_feedback   "شيء ما لا يعمل" — مشكلة تقنية بيبلّغ عنها المستخدم (ريل اختياري + رسالة + معلومات الجهاز)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('reel_reports')) {
            Schema::create('reel_reports', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('reel_id');
                $table->unsignedBigInteger('reporter_id');
                $table->string('reason', 20);                                  // config('reels.report_reasons')
                $table->string('details', 1000)->nullable();
                $table->string('status', 10)->default('pending');              // pending | actioned | dismissed
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->dateTime('reviewed_at')->nullable();
                $table->string('resolution_notes', 500)->nullable();
                $table->dateTime('created_at')->useCurrent();
                $table->unique(['reel_id', 'reporter_id'], 'uq_reel_reports_reel_reporter');
                $table->index(['status', 'created_at'], 'idx_reel_reports_status');
                $table->index(['reel_id', 'status'], 'idx_reel_reports_reel');
                $table->foreign('reel_id')->references('id')->on('reels')->onDelete('cascade');
                $table->foreign('reporter_id')->references('id')->on('users')->onDelete('cascade');
                $table->foreign('reviewed_by')->references('id')->on('users')->nullOnDelete();
            });
        }

        if (!Schema::hasTable('reel_hides')) {
            Schema::create('reel_hides', function (Blueprint $table) {
                $table->unsignedBigInteger('reel_id');
                $table->unsignedBigInteger('user_id');
                $table->string('reason', 20)->default('not_interested');       // config('reels.hide_reasons')
                $table->dateTime('created_at')->useCurrent();
                $table->primary(['reel_id', 'user_id']);
                $table->index(['user_id', 'created_at'], 'idx_reel_hides_user');
                $table->foreign('reel_id')->references('id')->on('reels')->onDelete('cascade');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('reel_feedback')) {
            Schema::create('reel_feedback', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('reel_id')->nullable();
                $table->string('category', 20)->default('other');              // config('reels.feedback_categories')
                $table->string('message', 1000)->nullable();
                $table->string('device', 300)->nullable();                     // user-agent مختصر
                $table->string('status', 10)->default('open');                 // open | resolved
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->dateTime('reviewed_at')->nullable();
                $table->dateTime('created_at')->useCurrent();
                $table->index(['status', 'created_at'], 'idx_reel_feedback_status');
                $table->index(['reel_id'], 'idx_reel_feedback_reel');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
                $table->foreign('reel_id')->references('id')->on('reels')->nullOnDelete();
                $table->foreign('reviewed_by')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reel_feedback');
        Schema::dropIfExists('reel_hides');
        Schema::dropIfExists('reel_reports');
    }
};
