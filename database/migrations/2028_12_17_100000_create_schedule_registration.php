<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * تسجيل الجدول بالجروبات (Schedule registration) + الإرشاد الأكاديمي.
 *
 *  - schedule_submissions       : جدول الطالب كامل (باقة مواد + جروب) بيتبعت مرة واحدة للموافقة. حالة: pending | approved | rejected | cancelled.
 *  - schedule_submission_items  : (مادة، مجموعة) لكل مادة في الجدول.
 *  - advising_groups            : مجموعات الإرشاد — كل مجموعة طلبة ليها مرشد (دكتور / معيد) معيّن.
 *  - advising_group_students    : الطالب في مجموعة إرشاد واحدة بس.
 *
 * الموافقة بتعمل course_enrollments بالمجموعة المختارة (course_enrollments.group_id موجود من migration الجداول).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('schedule_submissions')) {
            Schema::create('schedule_submissions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('student_id')->index();
                $table->unsignedBigInteger('university_id')->index();
                $table->unsignedBigInteger('faculty_id')->nullable()->index();
                $table->string('term_label', 60)->index();                       // مثال: "Fall 2026-2027"
                $table->string('group_key', 60)->nullable();                     // رقم الجروب الموحّد (مثال: "n1")
                $table->string('status', 12)->default('pending')->index();       // pending | approved | rejected | cancelled
                $table->unsignedSmallInteger('total_hours')->default(0);
                $table->text('student_note')->nullable();
                $table->text('decision_note')->nullable();
                $table->unsignedBigInteger('decided_by_user_id')->nullable();
                $table->string('decided_by_role', 20)->nullable();               // university | faculty | academic_staff
                $table->timestamp('submitted_at')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->timestamps();
                $table->index(['student_id', 'term_label'], 'ss_student_term');
            });
        }

        if (!Schema::hasTable('schedule_submission_items')) {
            Schema::create('schedule_submission_items', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('submission_id')->index();
                $table->unsignedBigInteger('course_id')->index();
                $table->unsignedBigInteger('group_id')->nullable()->index();
                $table->timestamps();
                $table->unique(['submission_id', 'course_id'], 'ssi_unique');
            });
        }

        if (!Schema::hasTable('advising_groups')) {
            Schema::create('advising_groups', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id')->index();
                $table->unsignedBigInteger('faculty_id')->nullable()->index();
                $table->string('name', 120);
                $table->unsignedBigInteger('advisor_staff_id')->nullable()->index();   // academic_staff.id
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->timestamps();
                $table->unique(['university_id', 'faculty_id', 'name'], 'ag_unique_name');
            });
        }

        if (!Schema::hasTable('advising_group_students')) {
            Schema::create('advising_group_students', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('advising_group_id')->index();
                $table->unsignedBigInteger('student_id')->unique();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('advising_group_students');
        Schema::dropIfExists('advising_groups');
        Schema::dropIfExists('schedule_submission_items');
        Schema::dropIfExists('schedule_submissions');
    }
};
