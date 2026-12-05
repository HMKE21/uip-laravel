<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الحضور والغياب — المنطق الاحترافي:
 *
 *  - attendance_windows
 *      session_date / slot_start / slot_end : الحصة المجدولة اللي التحضير تابع ليها (من جدول المحاضرات) — بالتوقيت المحلي للمؤسسة.
 *      kind      : regular (حصة من الجدول) | makeup (حصة تعويضية/إضافية — بسبب إجباري).
 *      mode      : qr | manual | both  — manual = تحضير يدوي بس (من غير QR ومن غير تسجيل ذاتي من الطالب).
 *      group_id  : لو الحصة لمجموعة معيّنة، التحضير بيخص طلاب المجموعة دي بس.
 *      voided_at / void_reason : التحضير اتفتح بس محدش اتسجّل فيه خالص → مبيتحسبش غياب على حد.
 *      extended_count : عدد مرات التمديد (للتدقيق).
 *  - attendance_records
 *      reason / note        : سبب الحالة (غياب بعذر، تعديل يدوي…) — بيظهر للطالب.
 *      excuse_status/text   : طلب العذر من الطالب (pending | approved | rejected) + مراجعة المسؤول.
 *      edited_at            : آخر تعديل يدوي.
 *  - attendance_session_outcomes : حصص الجدول اللي عدّى وقتها وما اتفتحش لها تحضير → "لم تُعقد" مع السبب، ومفيش غياب على أي طالب.
 *  - attendance_audit_logs : سجل دائم (append-only) لكل حدث: فتح/قفل/تمديد/تعديل/تسجيل/محاولة مرفوضة…
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('attendance_windows')) {
            Schema::table('attendance_windows', function (Blueprint $table) {
                if (!Schema::hasColumn('attendance_windows', 'session_date')) {
                    $table->date('session_date')->nullable()->index();
                }
                if (!Schema::hasColumn('attendance_windows', 'slot_start')) {
                    $table->string('slot_start', 5)->nullable();
                }
                if (!Schema::hasColumn('attendance_windows', 'slot_end')) {
                    $table->string('slot_end', 5)->nullable();
                }
                if (!Schema::hasColumn('attendance_windows', 'kind')) {
                    $table->string('kind', 10)->default('regular');
                }
                if (!Schema::hasColumn('attendance_windows', 'mode')) {
                    $table->string('mode', 10)->default('qr');
                }
                if (!Schema::hasColumn('attendance_windows', 'group_id')) {
                    $table->unsignedBigInteger('group_id')->nullable()->index();
                }
                if (!Schema::hasColumn('attendance_windows', 'makeup_reason')) {
                    $table->string('makeup_reason', 300)->nullable();
                }
                if (!Schema::hasColumn('attendance_windows', 'voided_at')) {
                    $table->dateTime('voided_at')->nullable();
                }
                if (!Schema::hasColumn('attendance_windows', 'void_reason')) {
                    $table->string('void_reason', 300)->nullable();
                }
                if (!Schema::hasColumn('attendance_windows', 'extended_count')) {
                    $table->unsignedSmallInteger('extended_count')->default(0);
                }
            });
        }

        if (Schema::hasTable('attendance_records')) {
            Schema::table('attendance_records', function (Blueprint $table) {
                if (!Schema::hasColumn('attendance_records', 'reason')) {
                    $table->string('reason', 300)->nullable();
                }
                if (!Schema::hasColumn('attendance_records', 'note')) {
                    $table->string('note', 500)->nullable();
                }
                if (!Schema::hasColumn('attendance_records', 'excuse_status')) {
                    $table->string('excuse_status', 10)->nullable();            // pending | approved | rejected
                }
                if (!Schema::hasColumn('attendance_records', 'excuse_text')) {
                    $table->string('excuse_text', 1000)->nullable();
                }
                if (!Schema::hasColumn('attendance_records', 'excuse_submitted_at')) {
                    $table->dateTime('excuse_submitted_at')->nullable();
                }
                if (!Schema::hasColumn('attendance_records', 'excuse_reviewed_by')) {
                    $table->unsignedBigInteger('excuse_reviewed_by')->nullable();
                }
                if (!Schema::hasColumn('attendance_records', 'excuse_reviewed_at')) {
                    $table->dateTime('excuse_reviewed_at')->nullable();
                }
                if (!Schema::hasColumn('attendance_records', 'excuse_review_note')) {
                    $table->string('excuse_review_note', 500)->nullable();
                }
                if (!Schema::hasColumn('attendance_records', 'edited_at')) {
                    $table->dateTime('edited_at')->nullable();
                }
            });
        }

        // بحث سريع عن تحضير حصة معيّنة في يوم معيّن (منع التكرار + خريطة الحصص).
        if (Schema::hasTable('attendance_windows') && !Schema::hasIndex('attendance_windows', 'att_win_slot_date_idx')) {
            Schema::table('attendance_windows', function (Blueprint $table) {
                $table->index(['course_session_id', 'session_date'], 'att_win_slot_date_idx');
            });
        }

        if (!Schema::hasTable('attendance_session_outcomes')) {
            Schema::create('attendance_session_outcomes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('course_id')->index();
                $table->unsignedBigInteger('course_session_id')->index();
                $table->date('session_date');
                $table->string('slot_start', 5);
                $table->string('slot_end', 5);
                $table->string('status', 12)->default('not_held');        // not_held | cancelled | holiday
                $table->string('reason', 300)->nullable();
                $table->boolean('auto')->default(true);                   // اتسجّلت تلقائي (محدش فتح التحضير)
                $table->unsignedBigInteger('recorded_by_user_id')->nullable();
                $table->timestamps();
                $table->unique(['course_session_id', 'session_date'], 'att_outcome_slot_date_unique');
            });
        }

        if (!Schema::hasTable('attendance_audit_logs')) {
            Schema::create('attendance_audit_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('course_id')->nullable()->index();
                $table->unsignedBigInteger('window_id')->nullable()->index();
                $table->unsignedBigInteger('student_id')->nullable()->index();
                $table->unsignedBigInteger('actor_user_id')->nullable()->index();
                $table->string('actor_role', 20)->nullable();
                $table->string('action', 40)->index();                   // window_open | window_close | window_extend | window_reopen | window_void | check_in | checkin_rejected | mark | bulk_mark | excuse_submit | excuse_review | outcome_set | settings
                $table->string('old_status', 10)->nullable();
                $table->string('new_status', 10)->nullable();
                $table->string('reason', 300)->nullable();
                $table->json('meta')->nullable();
                $table->string('ip', 45)->nullable();
                $table->timestamp('created_at')->useCurrent()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('attendance_windows') && Schema::hasIndex('attendance_windows', 'att_win_slot_date_idx')) {
            Schema::table('attendance_windows', fn (Blueprint $t) => $t->dropIndex('att_win_slot_date_idx'));
        }
        Schema::dropIfExists('attendance_audit_logs');
        Schema::dropIfExists('attendance_session_outcomes');

        if (Schema::hasTable('attendance_records')) {
            $cols = ['reason', 'note', 'excuse_status', 'excuse_text', 'excuse_submitted_at', 'excuse_reviewed_by', 'excuse_reviewed_at', 'excuse_review_note', 'edited_at'];
            $have = array_values(array_filter($cols, fn ($c) => Schema::hasColumn('attendance_records', $c)));
            if ($have) {
                Schema::table('attendance_records', fn (Blueprint $t) => $t->dropColumn($have));
            }
        }
        if (Schema::hasTable('attendance_windows')) {
            $cols = ['session_date', 'slot_start', 'slot_end', 'kind', 'mode', 'group_id', 'makeup_reason', 'voided_at', 'void_reason', 'extended_count'];
            $have = array_values(array_filter($cols, fn ($c) => Schema::hasColumn('attendance_windows', $c)));
            if ($have) {
                Schema::table('attendance_windows', fn (Blueprint $t) => $t->dropColumn($have));
            }
        }
    }
};
