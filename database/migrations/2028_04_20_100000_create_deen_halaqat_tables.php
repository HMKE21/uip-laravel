<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — بند 14: الحلقات التعليمية المباشرة.
 *
 * - deen_halaqat_teachers   : ملف المعلّم + حالة الاعتماد (pending | approved | rejected | suspended). تعديل البيانات بعد الاعتماد بيتخزّن في pending_profile لحد ما المراجع يعتمده (المنشور مبيتغيّرش قبل كده).
 * - deen_halaqat            : الحلقة (عنوان، وصف، منهج، مراجع، تصنيف...) + حالتها (draft | pending | published | paused | suspended | archived). نفس منطق pending_content للتعديل بعد النشر.
 * - deen_halaqat_sessions   : كل جلسة = صف هنا + اجتماع حقيقي في meetings (meeting_id). حالة الجلسة بتتقرأ من الاجتماع نفسه، مفيش نسخة تانية.
 * - deen_halaqat_members    : التسجيل في الحلقة (active | left | removed).
 * - deen_halaqat_reports    : بلاغات على حلقة أو معلّم.
 * - deen_halaqat_revisions  : سجل المراجعة (append-only، مفيش تعديل ولا مسح من الكود) لنفس فكرة deen_content_revisions.
 *
 * مفيش صلاحيات جديدة: deen.use (كل الأدوار) و deen.manage / deen.review (موجودين من F3). الجداول فقط.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('deen_halaqat_teachers')) {
            Schema::create('deen_halaqat_teachers', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id')->unique();
                $t->string('display_name', 80);
                $t->text('bio')->nullable();
                $t->text('qualifications')->nullable();
                $t->json('pending_profile')->nullable();
                $t->string('status', 16)->default('pending')->index();
                $t->text('review_note')->nullable();
                $t->timestamp('submitted_at')->nullable();
                $t->unsignedBigInteger('reviewed_by')->nullable();
                $t->timestamp('reviewed_at')->nullable();
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('deen_halaqat')) {
            Schema::create('deen_halaqat', function (Blueprint $t) {
                $t->id();
                $t->char('uuid', 36)->unique();
                $t->unsignedBigInteger('teacher_user_id')->index();
                $t->string('title', 120);
                $t->text('description');
                $t->text('syllabus')->nullable();
                $t->text('sources')->nullable();
                $t->string('category', 24)->default('general');
                $t->string('level', 16)->default('all');
                $t->string('language', 8)->default('ar');
                $t->unsignedInteger('capacity')->default(50);
                $t->json('pending_content')->nullable();
                $t->string('status', 16)->default('draft');
                $t->text('review_note')->nullable();
                $t->timestamp('submitted_at')->nullable();
                $t->unsignedBigInteger('reviewed_by')->nullable();
                $t->timestamp('reviewed_at')->nullable();
                $t->timestamp('published_at')->nullable();
                $t->unsignedInteger('members_count')->default(0);
                $t->timestamps();
                $t->index(['status', 'category'], 'idx_halaqat_status_cat');
            });
        }

        if (!Schema::hasTable('deen_halaqat_sessions')) {
            Schema::create('deen_halaqat_sessions', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('halaqa_id')->index();
                $t->unsignedBigInteger('meeting_id')->unique();
                $t->string('title', 120);
                $t->dateTime('starts_at')->index();
                $t->unsignedSmallInteger('duration_minutes')->default(60);
                $t->timestamp('cancelled_at')->nullable();
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('deen_halaqat_members')) {
            Schema::create('deen_halaqat_members', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('halaqa_id');
                $t->unsignedBigInteger('user_id')->index();
                $t->string('status', 12)->default('active');
                $t->timestamp('joined_at')->nullable();
                $t->timestamp('left_at')->nullable();
                $t->unsignedBigInteger('removed_by')->nullable();
                $t->timestamps();
                $t->unique(['halaqa_id', 'user_id'], 'uq_halaqa_member');
            });
        }

        if (!Schema::hasTable('deen_halaqat_reports')) {
            Schema::create('deen_halaqat_reports', function (Blueprint $t) {
                $t->id();
                $t->string('target_type', 12);            // halaqa | teacher
                $t->unsignedBigInteger('target_id');
                $t->unsignedBigInteger('reporter_id');
                $t->string('reason', 24);
                $t->text('note')->nullable();
                $t->string('status', 12)->default('open'); // open | closed
                $t->unsignedBigInteger('handled_by')->nullable();
                $t->timestamp('handled_at')->nullable();
                $t->text('resolution')->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->index(['status', 'id'], 'idx_halaqat_rep_status');
                $t->index(['reporter_id', 'target_type', 'target_id'], 'idx_halaqat_rep_dup');
            });
        }

        if (!Schema::hasTable('deen_halaqat_revisions')) {
            Schema::create('deen_halaqat_revisions', function (Blueprint $t) {
                $t->id();
                $t->string('subject_type', 12);           // halaqa | teacher
                $t->unsignedBigInteger('subject_id');
                $t->string('action', 24);                 // create | submit | approve | reject | suspend | reopen | edit | edit_approve | edit_reject | pause | resume | archive
                $t->string('from_status', 16)->nullable();
                $t->string('to_status', 16)->nullable();
                $t->unsignedBigInteger('actor_id')->nullable()->index();
                $t->text('note')->nullable();
                $t->string('ip_address', 45)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->index(['subject_type', 'subject_id', 'id'], 'idx_halaqat_rev_subject');
            });
        }
    }

    public function down(): void
    {
        // عمدًا فاضية: سجل المراجعة والحضور مش بيتمسحوا من rollback (نفس سياسة migrations قسم الدين).
    }
};
