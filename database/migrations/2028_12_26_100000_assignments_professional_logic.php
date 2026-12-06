<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * التكليفات — المنطق الاحترافي:
 *
 *  - course_assignments
 *      publish_at            : نشر مجدول (الطلاب مبيشوفوش التكليف قبله). notified_publish_at = اتبعت إشعار النشر.
 *      late_until            : آخر حد للتسليم المتأخر (بعده يتقفل). null = بدون حد (لو allow_late).
 *      late_penalty_per_day / late_penalty_max : خصم % من الدرجة عن كل يوم تأخير (بحد أقصى).
 *      max_attempts          : أقصى عدد محاولات تسليم (null = بدون حد).
 *      submission_type       : text | file | both.
 *      allowed_extensions    : امتدادات مسموحة لهذا التكليف (مفصولة بفاصلة) — فاضي = الافتراضي.
 *      max_file_mb           : أقصى حجم ملف لهذا التكليف.
 *      group_id              : تكليف لمجموعة معيّنة من المادة بس (null = كل المسجّلين).
 *      closed_at             : قفل يدوي (مفيش تسليم جديد، والتصحيح مستمر).
 *      grades_released       : false = الدرجات والتعليقات مخفية عن الطلاب لحد ما المدرّس يعلنها.
 *      reminded_*            : علامات تمنع تكرار تذكيرات الموعد.
 *  - assignment_submissions
 *      raw_score / penalty_percent / late_minutes / content_hash.  score = الدرجة النهائية بعد الخصم
 *      (دفتر الدرجات بيقرأ score) و raw_score = اللي حطّه المصحّح.
 *  - assignment_submission_versions : سجل كل نسخة سلّمها الطالب (نص/ملف/وقت/تأخير) — مبيتمسحش بإعادة التسليم.
 *  - assignment_extensions          : تمديد موعد لطالب بعينه بسبب مكتوب.
 *  - assignment_audit_logs          : سجل دائم (append-only) لكل حدث على التكليفات والتسليمات والدرجات.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('course_assignments')) {
            Schema::table('course_assignments', function (Blueprint $table) {
                if (!Schema::hasColumn('course_assignments', 'publish_at')) {
                    $table->dateTime('publish_at')->nullable();
                }
                if (!Schema::hasColumn('course_assignments', 'notified_publish_at')) {
                    $table->dateTime('notified_publish_at')->nullable();
                }
                if (!Schema::hasColumn('course_assignments', 'late_until')) {
                    $table->dateTime('late_until')->nullable();
                }
                if (!Schema::hasColumn('course_assignments', 'late_penalty_per_day')) {
                    $table->decimal('late_penalty_per_day', 5, 2)->default(0);
                }
                if (!Schema::hasColumn('course_assignments', 'late_penalty_max')) {
                    $table->decimal('late_penalty_max', 5, 2)->default(100);
                }
                if (!Schema::hasColumn('course_assignments', 'max_attempts')) {
                    $table->unsignedSmallInteger('max_attempts')->nullable();
                }
                if (!Schema::hasColumn('course_assignments', 'submission_type')) {
                    $table->string('submission_type', 10)->default('both');
                }
                if (!Schema::hasColumn('course_assignments', 'allowed_extensions')) {
                    $table->string('allowed_extensions', 255)->nullable();
                }
                if (!Schema::hasColumn('course_assignments', 'max_file_mb')) {
                    $table->unsignedSmallInteger('max_file_mb')->nullable();
                }
                if (!Schema::hasColumn('course_assignments', 'group_id')) {
                    $table->unsignedBigInteger('group_id')->nullable()->index();
                }
                if (!Schema::hasColumn('course_assignments', 'closed_at')) {
                    $table->dateTime('closed_at')->nullable();
                }
                if (!Schema::hasColumn('course_assignments', 'grades_released')) {
                    $table->boolean('grades_released')->default(true);
                }
                if (!Schema::hasColumn('course_assignments', 'reminded_hours')) {
                    $table->string('reminded_hours', 60)->nullable();   // مثال: "24,3" = الساعات اللي اتبعت لها تذكير
                }
            });
            // التكليفات المنشورة قبل التحديث اتبلّغ عنها الطلاب بالفعل — متتبعتش لها إشعار نشر تاني.
            \Illuminate\Support\Facades\DB::table('course_assignments')->where('status', 'published')->whereNull('notified_publish_at')->update(['notified_publish_at' => \Illuminate\Support\Facades\DB::raw('created_at')]);
        }

        if (Schema::hasTable('assignment_submissions')) {
            Schema::table('assignment_submissions', function (Blueprint $table) {
                if (!Schema::hasColumn('assignment_submissions', 'raw_score')) {
                    $table->decimal('raw_score', 6, 2)->nullable();
                }
                if (!Schema::hasColumn('assignment_submissions', 'penalty_percent')) {
                    $table->decimal('penalty_percent', 5, 2)->default(0);
                }
                if (!Schema::hasColumn('assignment_submissions', 'late_minutes')) {
                    $table->unsignedInteger('late_minutes')->default(0);
                }
                if (!Schema::hasColumn('assignment_submissions', 'content_hash')) {
                    $table->string('content_hash', 40)->nullable()->index();
                }
            });
            // الدرجات القديمة (قبل الخصم) تفضل زي ما هي: raw = score.
            \Illuminate\Support\Facades\DB::table('assignment_submissions')->whereNotNull('score')->whereNull('raw_score')->update(['raw_score' => \Illuminate\Support\Facades\DB::raw('score')]);
        }

        if (!Schema::hasTable('assignment_submission_versions')) {
            Schema::create('assignment_submission_versions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('submission_id')->index();
                $table->unsignedBigInteger('assignment_id')->index();
                $table->unsignedBigInteger('student_id')->index();
                $table->unsignedSmallInteger('attempt');
                $table->text('body')->nullable();
                $table->string('file_path', 500)->nullable();
                $table->string('file_name', 255)->nullable();
                $table->string('file_mime', 120)->nullable();
                $table->unsignedBigInteger('file_size')->nullable();
                $table->dateTime('submitted_at');
                $table->boolean('is_late')->default(false);
                $table->unsignedInteger('late_minutes')->default(0);
                $table->string('content_hash', 40)->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        if (!Schema::hasTable('assignment_extensions')) {
            Schema::create('assignment_extensions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('assignment_id')->index();
                $table->unsignedBigInteger('student_id')->index();
                $table->dateTime('due_at');
                $table->string('reason', 500);
                $table->unsignedBigInteger('granted_by_user_id')->nullable();
                $table->timestamps();
                $table->unique(['assignment_id', 'student_id']);
            });
        }

        if (!Schema::hasTable('assignment_audit_logs')) {
            Schema::create('assignment_audit_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('course_id')->index();
                $table->unsignedBigInteger('assignment_id')->nullable()->index();
                $table->unsignedBigInteger('student_id')->nullable()->index();
                $table->unsignedBigInteger('actor_user_id')->nullable();
                $table->string('actor_role', 20)->nullable();
                $table->string('action', 40)->index();
                $table->json('meta')->nullable();
                $table->string('ip', 45)->nullable();
                $table->timestamp('created_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assignment_audit_logs');
        Schema::dropIfExists('assignment_extensions');
        Schema::dropIfExists('assignment_submission_versions');
        foreach (['content_hash', 'late_minutes', 'penalty_percent', 'raw_score'] as $c) {
            if (Schema::hasColumn('assignment_submissions', $c)) {
                Schema::table('assignment_submissions', fn (Blueprint $t) => $t->dropColumn($c));
            }
        }
        foreach (['reminded_hours', 'grades_released', 'closed_at', 'group_id', 'max_file_mb', 'allowed_extensions', 'submission_type', 'max_attempts', 'late_penalty_max', 'late_penalty_per_day', 'late_until', 'notified_publish_at', 'publish_at'] as $c) {
            if (Schema::hasColumn('course_assignments', $c)) {
                Schema::table('course_assignments', fn (Blueprint $t) => $t->dropColumn($c));
            }
        }
    }
};
