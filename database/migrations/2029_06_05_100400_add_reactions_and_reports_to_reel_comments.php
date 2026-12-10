<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * كومنتات الريلز (بند 8): تفاعلات زي المنشورات + إبلاغ عن كومنت.
 *
 *  reel_comment_likes.type     نوع التفاعل (like/love/insightful/celebrate/support/funny) — اللايكات القديمة بتفضل like
 *  reel_comment_reports        بلاغ عن كومنت (سبب + تفاصيل) — بلاغ واحد لكل مستخدم على كل كومنت، والأدمن بيراجعه (status)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('reel_comment_likes') && !Schema::hasColumn('reel_comment_likes', 'type')) {
            Schema::table('reel_comment_likes', function (Blueprint $table) {
                $table->string('type', 12)->default('like')->after('user_id');
                $table->index(['comment_id', 'type'], 'idx_reel_comment_likes_type');
            });
        }

        if (!Schema::hasTable('reel_comment_reports')) {
            Schema::create('reel_comment_reports', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('comment_id');
                $table->unsignedBigInteger('reel_id');
                $table->unsignedBigInteger('reporter_id');
                $table->string('reason', 20);                                  // config('reels.report_reasons')
                $table->string('details', 1000)->nullable();
                $table->string('status', 10)->default('pending');              // pending | actioned | dismissed
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->dateTime('reviewed_at')->nullable();
                $table->string('resolution_notes', 500)->nullable();
                $table->dateTime('created_at')->useCurrent();
                $table->unique(['comment_id', 'reporter_id'], 'uq_reel_comment_reports');
                $table->index(['status', 'created_at'], 'idx_reel_comment_reports_status');
                $table->index(['reel_id', 'status'], 'idx_reel_comment_reports_reel');
                $table->foreign('comment_id')->references('id')->on('reel_comments')->onDelete('cascade');
                $table->foreign('reel_id')->references('id')->on('reels')->onDelete('cascade');
                $table->foreign('reporter_id')->references('id')->on('users')->onDelete('cascade');
                $table->foreign('reviewed_by')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reel_comment_reports');
        if (Schema::hasTable('reel_comment_likes') && Schema::hasColumn('reel_comment_likes', 'type')) {
            Schema::table('reel_comment_likes', function (Blueprint $table) {
                $table->dropIndex('idx_reel_comment_likes_type');
                $table->dropColumn('type');
            });
        }
    }
};
