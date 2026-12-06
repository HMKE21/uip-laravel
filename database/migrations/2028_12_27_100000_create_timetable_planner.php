<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * مخطّط الجداول (Timetable Planner) — البنية اللي بتخلّي الجدول يتغيّر باستمرار من غير ما حاجة تتكسر:
 *
 *  - campus_buildings / campus_rooms : قاعات حقيقية (نوع + سعة + مبنى + مالك اختياري) بدل اسم القاعة كنص حر.
 *  - timetable_rules                 : تخصيص القواعد (تفعيل/شدّة/براميتر) على مستوى الجامعة أو الكلية — الأساس في الكود (TtRuleSet).
 *  - timetable_blackouts             : فترات ممنوعة (صلاة الجمعة، فعاليات، صيانة قاعة، إجازة…) لجامعة/كلية/قاعة/دكتور.
 *  - staff_availability              : أوقات الدكتور (غير متاح / مفضّل).
 *  - timetable_drafts / _changes     : مسودات: التغييرات بتتسجّل كـ change-set ومبتلمسش الجدول الحي لحد النشر.
 *  - timetable_publish_snapshots     : لقطة قبل كل نشر عشان التراجع (rollback) يرجّع الحالة بالظبط.
 *  - timetable_audit_logs            : سجل دائم لكل عملية.
 *  - course_sessions.room_id / attrs / version : ربط الحصة بقاعة حقيقية + خصائص (تأكيدات/دمج) + رقم نسخة.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('campus_buildings')) {
            Schema::create('campus_buildings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id')->index();
                $table->string('code', 30);
                $table->string('name_ar', 160);
                $table->string('name_en', 160)->nullable();
                $table->unsignedBigInteger('faculty_id')->nullable()->index();
                $table->string('notes', 500)->nullable();
                $table->boolean('active')->default(true);
                $table->timestamps();
                $table->unique(['university_id', 'code']);
            });
        }

        if (!Schema::hasTable('campus_rooms')) {
            Schema::create('campus_rooms', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id')->index();
                $table->unsignedBigInteger('building_id')->nullable()->index();
                $table->string('code', 40);
                $table->string('name_ar', 160);
                $table->string('name_en', 160)->nullable();
                $table->string('kind', 20)->default('classroom');        // lecture_hall | classroom | lab | computer_lab | studio | other
                $table->unsignedSmallInteger('capacity')->default(0);
                $table->string('floor', 20)->nullable();
                $table->json('features')->nullable();                     // ["projector","ac","accessible"]
                $table->unsignedBigInteger('faculty_id')->nullable()->index();   // null = مشتركة
                $table->boolean('active')->default(true);
                $table->string('notes', 500)->nullable();
                $table->timestamps();
                $table->unique(['university_id', 'code']);
            });
        }

        if (!Schema::hasTable('timetable_rules')) {
            Schema::create('timetable_rules', function (Blueprint $table) {
                $table->id();
                $table->string('scope_type', 12);                        // university | faculty
                $table->unsignedBigInteger('scope_id');
                $table->string('code', 40);
                $table->boolean('enabled')->default(true);
                $table->string('severity', 8)->nullable();               // block | warn | info (null = الافتراضي)
                $table->json('params')->nullable();
                $table->unsignedBigInteger('updated_by_user_id')->nullable();
                $table->timestamps();
                $table->unique(['scope_type', 'scope_id', 'code']);
            });
        }

        if (!Schema::hasTable('timetable_blackouts')) {
            Schema::create('timetable_blackouts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id')->index();
                $table->string('scope_type', 12);                        // university | faculty | room | staff
                $table->unsignedBigInteger('scope_id')->nullable();
                $table->string('label', 160);
                $table->unsignedTinyInteger('day_of_week')->nullable(); // null = كل الأيام (أو لفترة تاريخ كاملة)
                $table->time('start_time')->nullable();                  // null = اليوم كله
                $table->time('end_time')->nullable();
                $table->date('starts_on')->nullable();
                $table->date('ends_on')->nullable();
                $table->boolean('active')->default(true);
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->timestamps();
                $table->index(['university_id', 'scope_type', 'scope_id']);
            });
        }

        if (!Schema::hasTable('staff_availability')) {
            Schema::create('staff_availability', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('academic_staff_id')->index();
                $table->string('kind', 12);                              // unavailable | preferred
                $table->unsignedTinyInteger('day_of_week');
                $table->time('start_time');
                $table->time('end_time');
                $table->date('starts_on')->nullable();
                $table->date('ends_on')->nullable();
                $table->string('note', 200)->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('timetable_drafts')) {
            Schema::create('timetable_drafts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id')->index();
                $table->unsignedBigInteger('faculty_id')->nullable()->index();
                $table->string('name', 160);
                $table->string('term', 60)->nullable();
                $table->unsignedTinyInteger('academic_year')->nullable();
                $table->unsignedTinyInteger('semester')->nullable();
                $table->string('status', 14)->default('draft');         // draft | review | approved | rejected | published | archived
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->dateTime('submitted_at')->nullable();
                $table->unsignedBigInteger('reviewed_by_user_id')->nullable();
                $table->dateTime('reviewed_at')->nullable();
                $table->text('review_note')->nullable();
                $table->unsignedBigInteger('published_by_user_id')->nullable();
                $table->dateTime('published_at')->nullable();
                $table->json('meta')->nullable();
                $table->timestamps();
                $table->index(['university_id', 'status']);
            });
        }

        if (!Schema::hasTable('timetable_draft_changes')) {
            Schema::create('timetable_draft_changes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('draft_id')->index();
                $table->unsignedInteger('seq')->default(0);
                $table->string('op', 10);                                // create | update | delete
                $table->unsignedBigInteger('session_id')->nullable();    // الحصة الحية (update/delete)
                $table->string('tmp_ref', 20)->nullable();               // معرّف مؤقت للحصة الجديدة (n1, n2 …)
                $table->unsignedBigInteger('course_id')->index();
                $table->json('payload')->nullable();                     // القيم المطلوبة بعد التغيير
                $table->json('before')->nullable();                      // الحصة الحية وقت التسجيل (لكشف تعارض التعديلات)
                $table->string('note', 300)->nullable();
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->timestamps();
                $table->index(['draft_id', 'seq']);
            });
        }

        if (!Schema::hasTable('timetable_publish_snapshots')) {
            Schema::create('timetable_publish_snapshots', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('draft_id')->index();
                $table->unsignedBigInteger('university_id')->index();
                $table->json('before_rows')->nullable();                 // حصص اتعدّلت/اتمسحت (الحالة القديمة كاملة)
                $table->json('created_ids')->nullable();                 // حصص اتضافت
                $table->unsignedBigInteger('published_by_user_id')->nullable();
                $table->dateTime('rolled_back_at')->nullable();
                $table->unsignedBigInteger('rolled_back_by_user_id')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('timetable_audit_logs')) {
            Schema::create('timetable_audit_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id')->index();
                $table->unsignedBigInteger('faculty_id')->nullable()->index();
                $table->unsignedBigInteger('draft_id')->nullable()->index();
                $table->unsignedBigInteger('course_id')->nullable();
                $table->unsignedBigInteger('actor_user_id')->nullable();
                $table->string('actor_role', 20)->nullable();
                $table->string('action', 40)->index();
                $table->json('meta')->nullable();
                $table->string('ip', 45)->nullable();
                $table->timestamp('created_at')->nullable()->index();
            });
        }

        if (Schema::hasTable('course_sessions')) {
            Schema::table('course_sessions', function (Blueprint $table) {
                if (!Schema::hasColumn('course_sessions', 'room_id')) {
                    $table->unsignedBigInteger('room_id')->nullable()->index();
                }
                if (!Schema::hasColumn('course_sessions', 'attrs')) {
                    $table->json('attrs')->nullable();                    // { acks: [...], joint: "..." }
                }
                if (!Schema::hasColumn('course_sessions', 'version')) {
                    $table->unsignedInteger('version')->default(1);
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('course_sessions')) {
            foreach (['version', 'attrs', 'room_id'] as $c) {
                if (Schema::hasColumn('course_sessions', $c)) {
                    Schema::table('course_sessions', fn (Blueprint $t) => $t->dropColumn($c));
                }
            }
        }
        foreach (['timetable_audit_logs', 'timetable_publish_snapshots', 'timetable_draft_changes', 'timetable_drafts', 'staff_availability', 'timetable_blackouts', 'timetable_rules', 'campus_rooms', 'campus_buildings'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
