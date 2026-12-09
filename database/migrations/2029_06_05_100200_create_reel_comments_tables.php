<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * كومنتات الريلز (بند 4) — بنفس نمط post_comments بالظبط (مستويين: كومنت + ردود عليه).
 *
 *  reel_comments        كومنت أو رد (parent_id) — حذف ناعم (deleted_at) + عدّادات اللايكات والردود
 *  reel_comment_likes   لايك واحد لكل مستخدم على الكومنت (مفتاح مركّب: comment_id + user_id)
 *
 * عدّاد reels.comments_count موجود أصلًا في جدول الريلز (بيشمل الكومنتات والردود زي المنشورات).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('reel_comments')) {
            Schema::create('reel_comments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('reel_id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('parent_id')->nullable();            // null = كومنت مستوى أول، غير كده = رد
                $table->text('body');
                $table->unsignedInteger('likes_count')->default(0);
                $table->unsignedInteger('replies_count')->default(0);
                $table->dateTime('created_at')->useCurrent();
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
                $table->dateTime('edited_at')->nullable();
                $table->dateTime('deleted_at')->nullable();
                $table->foreign('reel_id')->references('id')->on('reels')->onDelete('cascade');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
                $table->foreign('parent_id')->references('id')->on('reel_comments')->onDelete('cascade');
                $table->index(['reel_id', 'parent_id', 'created_at'], 'idx_reel_comments_reel');
                $table->index(['parent_id', 'id'], 'idx_reel_comments_parent');
                $table->index(['user_id'], 'idx_reel_comments_user');
            });
        }

        if (!Schema::hasTable('reel_comment_likes')) {
            Schema::create('reel_comment_likes', function (Blueprint $table) {
                $table->unsignedBigInteger('comment_id');
                $table->unsignedBigInteger('user_id');
                $table->dateTime('created_at')->useCurrent();
                $table->primary(['comment_id', 'user_id']);
                $table->index(['user_id', 'created_at'], 'idx_reel_comment_likes_user');
                $table->foreign('comment_id')->references('id')->on('reel_comments')->onDelete('cascade');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            });
        }
    }

    public function down(): void
    {
        foreach (['reel_comment_likes', 'reel_comments'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
