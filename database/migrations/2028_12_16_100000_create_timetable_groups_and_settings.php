<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * مجموعات المواد (Groups / Sections) + إعدادات الجدول + ربط التسجيل بالمجموعة.
 *
 *  - course_groups          : مجموعات المادة (مجموعة أ / ب …) بسعة قصوى. الطلاب مش كلهم بنفس الجدول:
 *                             كل طالب بيتسجّل في مجموعة، وبيشوف حصص المادة العامة (group_id = null) + حصص مجموعته.
 *  - course_sessions.group_id        : null = حصة لكل المسجّلين في المادة، غير كده = لمجموعة معيّنة.
 *  - course_enrollments.group_id     : مجموعة الطالب في المادة (null = لسه ماتحددتش).
 *  - course_enrollment_requests.group_id : المجموعة اللي اختارها الطالب في طلب التسجيل.
 *  - timetable_settings     : نافذة الدراسة وأيام الدراسة لكل جامعة / كلية (null = يورّث من الأعلى ثم config/timetable.php).
 *  - registration_policies.enforce_schedule : منع التسجيل في مادة ملهاش جدول (الافتراضي: مفعّل).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('course_groups')) {
            Schema::create('course_groups', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('course_id')->index();
                $table->string('name', 60);                              // مثال: "مجموعة أ" / "Group A"
                $table->unsignedSmallInteger('capacity')->nullable();    // null = بدون حد
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->timestamps();
                $table->unique(['course_id', 'name']);
            });
        }

        if (Schema::hasTable('course_sessions') && !Schema::hasColumn('course_sessions', 'group_id')) {
            Schema::table('course_sessions', function (Blueprint $table) {
                $table->unsignedBigInteger('group_id')->nullable()->after('group_label')->index();
            });
        }

        if (Schema::hasTable('course_enrollments') && !Schema::hasColumn('course_enrollments', 'group_id')) {
            Schema::table('course_enrollments', function (Blueprint $table) {
                $table->unsignedBigInteger('group_id')->nullable()->index();
            });
        }

        if (Schema::hasTable('course_enrollment_requests') && !Schema::hasColumn('course_enrollment_requests', 'group_id')) {
            Schema::table('course_enrollment_requests', function (Blueprint $table) {
                $table->unsignedBigInteger('group_id')->nullable();
            });
        }

        if (!Schema::hasTable('timetable_settings')) {
            Schema::create('timetable_settings', function (Blueprint $table) {
                $table->id();
                $table->string('scope_type', 12);                        // university | faculty
                $table->unsignedBigInteger('scope_id');
                $table->string('day_start', 5)->nullable();              // HH:MM
                $table->string('day_end', 5)->nullable();
                $table->string('study_days', 20)->nullable();            // "6,7,1,2,3,4"
                $table->unsignedSmallInteger('min_minutes')->nullable();
                $table->unsignedSmallInteger('max_minutes')->nullable();
                $table->unsignedBigInteger('updated_by_user_id')->nullable();
                $table->timestamps();
                $table->unique(['scope_type', 'scope_id']);
            });
        }

        if (Schema::hasTable('registration_policies') && !Schema::hasColumn('registration_policies', 'enforce_schedule')) {
            Schema::table('registration_policies', function (Blueprint $table) {
                $table->boolean('enforce_schedule')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('registration_policies') && Schema::hasColumn('registration_policies', 'enforce_schedule')) {
            Schema::table('registration_policies', fn (Blueprint $t) => $t->dropColumn('enforce_schedule'));
        }
        Schema::dropIfExists('timetable_settings');
        foreach (['course_enrollment_requests', 'course_enrollments', 'course_sessions'] as $tbl) {
            if (Schema::hasTable($tbl) && Schema::hasColumn($tbl, 'group_id')) {
                Schema::table($tbl, fn (Blueprint $t) => $t->dropColumn('group_id'));
            }
        }
        Schema::dropIfExists('course_groups');
    }
};
