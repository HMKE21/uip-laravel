<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — تفاعل المستخدمين مع الحلقات المسجّلة: إعجاب بالدرس + تعليقات وردود + إعجاب بالتعليق.
 *
 * - deen_recorded_likes         : إعجاب مستخدم بدرس (واحد لكل مستخدم/درس).
 * - deen_recorded_comments      : تعليق على درس. parent_id لو رد (مستوى واحد بس). status: visible | hidden (الإدارة) | deleted (صاحب التعليق أو الإدارة).
 * - deen_recorded_comment_likes : إعجاب مستخدم بتعليق (واحد لكل مستخدم/تعليق).
 *
 * مفيش صلاحيات جديدة: التفاعل للمستخدم المسجّل (deen.use) والمتابعة والإدارة لمن عنده deen.manage أو deen.review.
 * الجداول فقط، وأي تغيير من الإدارة بيتسجّل في deen_recorded_revisions الموجود (subject_type = comment).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('deen_recorded_likes')) {
            Schema::create('deen_recorded_likes', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id');
                $t->unsignedBigInteger('lesson_id');
                $t->unsignedBigInteger('series_id');
                $t->timestamp('created_at')->useCurrent();
                $t->unique(['user_id', 'lesson_id'], 'uq_reclike_user_lesson');
                $t->index('lesson_id', 'idx_reclike_lesson');
                $t->index(['series_id', 'created_at'], 'idx_reclike_series');
            });
        }

        if (!Schema::hasTable('deen_recorded_comments')) {
            Schema::create('deen_recorded_comments', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('series_id');
                $t->unsignedBigInteger('lesson_id');
                $t->unsignedBigInteger('user_id');
                $t->unsignedBigInteger('parent_id')->nullable();
                $t->text('body');
                $t->string('status', 12)->default('visible');          // visible | hidden | deleted
                $t->unsignedInteger('likes_count')->default(0);
                $t->unsignedBigInteger('moderated_by')->nullable();
                $t->string('moderation_note', 300)->nullable();
                $t->timestamp('moderated_at')->nullable();
                $t->timestamps();
                $t->index(['lesson_id', 'status', 'parent_id', 'id'], 'idx_reccom_lesson');
                $t->index(['series_id', 'status', 'id'], 'idx_reccom_series');
                $t->index(['parent_id', 'status', 'id'], 'idx_reccom_parent');
                $t->index(['user_id', 'created_at'], 'idx_reccom_user');
            });
        }

        if (!Schema::hasTable('deen_recorded_comment_likes')) {
            Schema::create('deen_recorded_comment_likes', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id');
                $t->unsignedBigInteger('comment_id');
                $t->timestamp('created_at')->useCurrent();
                $t->unique(['user_id', 'comment_id'], 'uq_reccomlike_user_comment');
                $t->index('comment_id', 'idx_reccomlike_comment');
            });
        }
    }

    public function down(): void
    {
        // عمدًا فاضية: تفاعل المستخدمين مش بيتمسح من rollback (نفس سياسة migrations قسم الدين).
    }
};
