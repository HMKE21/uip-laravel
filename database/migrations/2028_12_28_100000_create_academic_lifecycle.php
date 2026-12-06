<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * دورة حياة الطالب الأكاديمية:
 *  - graduation_requirements : شروط التخرج والمدة والإنذار بمستويات (global / university / faculty / department) — العمود الفاضي يورّث من الأعلى.
 *  - students                : حالة القيد (academic_status) + ساعات منجزة/محاولة + الموقف الأكاديمي + فصول موقوفة (لا تُحسب من مدة الدراسة).
 *  - student_status_log      : سجل أحداث الدورة (قيد، إيقاف قيد، انسحاب، فصل، عودة، تخرج) بالسبب والفصل.
 *  - course_grade_attempts   : أرشيف محاولات المادة — لو الطالب أعاد مادة (موال) نتيجة المحاولة القديمة تتحفظ قبل ما تتبدّل.
 *  - courses.is_required     : المادة إجبارية (شرط تخرج) ولا اختيارية.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('graduation_requirements')) {
            Schema::create('graduation_requirements', function (Blueprint $table) {
                $table->id();
                $table->string('scope_type', 12);                          // global | university | faculty | department
                $table->unsignedBigInteger('scope_id')->default(0);        // 0 للـ global
                $table->decimal('duration_years', 3, 1)->nullable();
                $table->decimal('max_years', 3, 1)->nullable();
                $table->unsignedSmallInteger('min_total_hours')->nullable();
                $table->decimal('min_cgpa', 3, 2)->nullable();
                $table->decimal('probation_cgpa', 3, 2)->nullable();
                $table->unsignedTinyInteger('max_probation_terms')->nullable();
                $table->boolean('require_project')->nullable();
                $table->boolean('require_required_courses')->nullable();
                $table->boolean('require_no_failed_courses')->nullable();
                $table->boolean('require_fees_cleared')->nullable();
                $table->boolean('summer_allowed')->nullable();
                $table->unsignedTinyInteger('max_summer_hours')->nullable();
                $table->decimal('honors_cgpa', 3, 2)->nullable();
                $table->decimal('high_honors_cgpa', 3, 2)->nullable();
                $table->unsignedBigInteger('updated_by_user_id')->nullable();
                $table->timestamps();
                $table->unique(['scope_type', 'scope_id']);
            });
        }

        if (Schema::hasTable('students')) {
            Schema::table('students', function (Blueprint $table) {
                if (!Schema::hasColumn('students', 'academic_status')) {
                    $table->string('academic_status', 12)->default('active')->index();   // active | suspended | withdrawn | dismissed | graduated
                }
                if (!Schema::hasColumn('students', 'academic_standing')) {
                    $table->string('academic_standing', 16)->nullable();                  // good | probation | dismissal_risk
                }
                if (!Schema::hasColumn('students', 'earned_hours')) {
                    $table->unsignedSmallInteger('earned_hours')->default(0);
                }
                if (!Schema::hasColumn('students', 'attempted_hours')) {
                    $table->unsignedSmallInteger('attempted_hours')->default(0);
                }
                if (!Schema::hasColumn('students', 'suspended_terms')) {
                    $table->unsignedTinyInteger('suspended_terms')->default(0);
                }
                if (!Schema::hasColumn('students', 'academic_synced_at')) {
                    $table->dateTime('academic_synced_at')->nullable();
                }
            });
        }

        if (!Schema::hasTable('student_status_log')) {
            Schema::create('student_status_log', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('student_id')->index();
                $table->string('event', 20);                               // admitted | suspended | resumed | withdrawn | dismissed | readmitted | graduated | standing
                $table->string('from_status', 12)->nullable();
                $table->string('to_status', 12)->nullable();
                $table->string('term_label', 40)->nullable();
                $table->string('reason', 500)->nullable();
                $table->unsignedBigInteger('by_user_id')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['student_id', 'created_at']);
            });
        }

        if (!Schema::hasTable('course_grade_attempts')) {
            Schema::create('course_grade_attempts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('course_id')->index();
                $table->unsignedBigInteger('student_id')->index();
                $table->unsignedSmallInteger('attempt_no')->default(1);
                $table->decimal('percentage', 5, 2)->default(0);
                $table->string('letter', 8)->nullable();
                $table->decimal('grade_points', 4, 2)->nullable();
                $table->boolean('is_fail')->default(false);
                $table->boolean('deprived')->default(false);
                $table->dateTime('published_at')->nullable();
                $table->timestamp('archived_at')->useCurrent();
                $table->index(['student_id', 'course_id']);
            });
        }

        if (Schema::hasTable('courses') && !Schema::hasColumn('courses', 'is_required')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->boolean('is_required')->default(true);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('courses') && Schema::hasColumn('courses', 'is_required')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->dropColumn('is_required');
            });
        }
        Schema::dropIfExists('course_grade_attempts');
        Schema::dropIfExists('student_status_log');
        if (Schema::hasTable('students')) {
            foreach (['academic_status', 'academic_standing', 'earned_hours', 'attempted_hours', 'suspended_terms', 'academic_synced_at'] as $col) {
                if (Schema::hasColumn('students', $col)) {
                    Schema::table('students', function (Blueprint $table) use ($col) {
                        $table->dropColumn($col);
                    });
                }
            }
        }
        Schema::dropIfExists('graduation_requirements');
    }
};
