<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * مراحل ومواعيد المشروع (milestones) — الدفعة 4.
 *
 * المشرف بيقسّم المشروع لمراحل ليها موعد تسليم، والفريق بيسلّم كل مرحلة والمشرف بيعتمدها
 * أو يرجّعها للتعديل. دي منفصلة عن project_tasks (مهام الفريق الداخلية) وعن project_deadlines
 * (موعد التسليم النهائي العام اللي الجامعة/الكلية بتحدده).
 *
 *   status: pending   = لسه ماتسلّمتش
 *           submitted = الفريق سلّمها وبانتظار مراجعة المشرف
 *           approved  = المشرف اعتمدها
 *           rework    = المشرف رجّعها للتعديل (الفريق يسلّمها تاني)
 *   weight: وزن اختياري 0-100 لحساب نسبة التقدّم؛ لو كل الأوزان صفر النسبة بتتحسب بعدد المراحل.
 *   due_at: بالـ UTC.
 *
 * project_milestone_reminders: dedup للتذكيرات (مرحلة + مستخدم + نوع) — نفس فكرة
 * project_deadline_reminders. بيتمسح لما موعد المرحلة يتغيّر عشان التذكير يتبعت من جديد.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('project_milestones')) {
            Schema::create('project_milestones', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('project_id');
                $table->unsignedBigInteger('created_by');
                $table->string('title', 190);
                $table->text('description')->nullable();
                $table->dateTime('due_at')->nullable();
                $table->unsignedTinyInteger('weight')->default(0);
                $table->string('status', 20)->default('pending');
                $table->unsignedInteger('sort_order')->default(0);
                $table->dateTime('submitted_at')->nullable();
                $table->unsignedBigInteger('submitted_by')->nullable();
                $table->text('submission_note')->nullable();
                $table->dateTime('reviewed_at')->nullable();
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->text('review_note')->nullable();
                $table->dateTime('created_at')->useCurrent();
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

                $table->foreign('project_id', 'fk_pm_project')->references('id')->on('projects')->onDelete('cascade');
                $table->index(['project_id', 'status'], 'idx_pm_project_status');
                $table->index(['project_id', 'sort_order'], 'idx_pm_project_sort');
                $table->index(['status', 'due_at'], 'idx_pm_status_due');
            });
        }

        if (!Schema::hasTable('project_milestone_reminders')) {
            Schema::create('project_milestone_reminders', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('milestone_id');
                $table->unsignedBigInteger('user_id');
                $table->string('kind', 20);
                $table->dateTime('created_at')->useCurrent();

                $table->foreign('milestone_id', 'fk_pmr_milestone')->references('id')->on('project_milestones')->onDelete('cascade');
                $table->unique(['milestone_id', 'user_id', 'kind'], 'uq_pmr_milestone_user_kind');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('project_milestone_reminders');
        Schema::dropIfExists('project_milestones');
    }
};
