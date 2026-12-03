<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — نظام الشكاوى والبلاغات (خطأ في آية/حديث/معلومة، مشكلة تقنية، اقتراح…).
 *
 * - deen_complaints            : الشكوى نفسها. بتتقدّم من زائر من غير حساب (مجهولة) أو من شخص عرّف بنفسه (اسم/إيميل/وسيلة تواصل).
 *                                القالب (template) والحقول الخاصة بيه (fields JSON) معرّفين في config/deen_complaints.php.
 * - deen_complaint_attachments : صور/فيديوهات/ملفات (على الـ disk الخاص، مفيش URL عام: الأدمن بس بيفتحها).
 * - deen_complaint_events      : تايم لاين append-only (إنشاء، تغيير حالة/أولوية، تعيين، رد…). public=1 يظهر للمشتكي.
 * - deen_complaint_replies     : الردود (public: بتظهر للمشتكي في صفحة المتابعة | internal: ملاحظات للأدمن بس | reporter: رد المشتكي).
 *
 * مفيش صلاحيات جديدة: الإدارة بـ deen.manage أو deen.review (الأدمن بياخدهم تلقائيًا). الجداول فقط.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('deen_complaints')) {
            Schema::create('deen_complaints', function (Blueprint $t) {
                $t->id();
                $t->char('uuid', 36)->unique();
                $t->string('public_code', 16)->unique();             // رقم التتبع اللي المشتكي بياخده (مثال: DC-7K3M9Q2X)
                $t->string('template', 32);                          // مفتاح القالب من config/deen_complaints.php
                $t->string('priority', 10)->default('normal');       // normal | urgent
                $t->string('status', 16)->default('new');            // new | acknowledged | in_review | needs_info | resolved | rejected | duplicate
                $t->string('title', 160);
                $t->text('description');
                $t->json('fields')->nullable();                      // حقول القالب (سورة/آية/كتاب/رقم حديث…)
                $t->json('links')->nullable();                       // لينكات http(s) مرفقة
                $t->string('context_key', 120)->nullable();          // مفتاح السياق لتجميع المتكرر (مثال: quran:2:255)
                $t->string('page_url', 300)->nullable();             // الصفحة اللي اتبعت منها البلاغ (مسار داخلي بس)
                $t->string('locale', 5)->default('ar');
                // هوية المشتكي — كلها اختيارية. لو مفيش اسم/إيميل/تواصل/حساب => is_anonymous = 1.
                $t->boolean('is_anonymous')->default(true);
                $t->string('reporter_name', 120)->nullable();
                $t->string('reporter_email', 190)->nullable();
                $t->string('reporter_contact', 120)->nullable();     // واتساب/تليجرام/أي وسيلة
                $t->unsignedBigInteger('reporter_user_id')->nullable(); // بيتسجّل بس لو المشتكي مسجّل دخول واختار يظهر هويته
                $t->string('ip_hash', 64)->nullable();               // بصمة مشفّرة لمنع الإساءة (مش IP خام)
                $t->unsignedBigInteger('assigned_to')->nullable();
                $t->timestamp('sla_due_at')->nullable();
                $t->timestamp('first_response_at')->nullable();
                $t->timestamp('resolved_at')->nullable();
                $t->timestamp('last_activity_at')->nullable();
                $t->boolean('reporter_unread')->default(false);      // رد جديد من المشتكي لسه الأدمن ما شافهوش
                $t->timestamps();
                $t->index(['status', 'priority', 'created_at'], 'idx_dcmp_status_prio');
                $t->index(['template', 'context_key'], 'idx_dcmp_context');
                $t->index(['assigned_to', 'status'], 'idx_dcmp_assigned');
                $t->index('ip_hash', 'idx_dcmp_iphash');
            });
        }

        if (!Schema::hasTable('deen_complaint_attachments')) {
            Schema::create('deen_complaint_attachments', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('complaint_id');
                $t->unsignedBigInteger('reply_id')->nullable();      // لو المرفق جاي مع رد المشتكي
                $t->string('kind', 10);                              // image | video | file
                $t->string('original_name', 200);
                $t->string('path', 300);                             // نسبي على disk 'local'
                $t->string('mime', 100);
                $t->unsignedBigInteger('size_bytes')->default(0);
                $t->timestamp('created_at')->useCurrent();
                $t->index('complaint_id', 'idx_dcatt_complaint');
            });
        }

        if (!Schema::hasTable('deen_complaint_events')) {
            Schema::create('deen_complaint_events', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('complaint_id');
                $t->string('type', 24);                              // created | status | priority | assigned | reply | note | reporter_reply
                $t->string('from_value', 40)->nullable();
                $t->string('to_value', 40)->nullable();
                $t->unsignedBigInteger('actor_user_id')->nullable(); // null = المشتكي أو النظام
                $t->boolean('public')->default(false);               // يظهر للمشتكي في التايم لاين؟
                $t->timestamp('created_at')->useCurrent();
                $t->index(['complaint_id', 'id'], 'idx_dcev_complaint');
            });
        }

        if (!Schema::hasTable('deen_complaint_replies')) {
            Schema::create('deen_complaint_replies', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('complaint_id');
                $t->string('visibility', 10);                        // public | internal | reporter
                $t->unsignedBigInteger('author_user_id')->nullable();
                $t->text('body');
                $t->timestamp('created_at')->useCurrent();
                $t->index(['complaint_id', 'id'], 'idx_dcrep_complaint');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('deen_complaint_replies');
        Schema::dropIfExists('deen_complaint_events');
        Schema::dropIfExists('deen_complaint_attachments');
        Schema::dropIfExists('deen_complaints');
    }
};
