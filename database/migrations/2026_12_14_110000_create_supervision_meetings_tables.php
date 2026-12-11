<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * اجتماعات الإشراف — الدفعة 4.
 *
 * اجتماع بين المشرف وفريق مشروع (حضوري أو أونلاين) بجدول أعمال وموعد، وبعد ما يخلص بيتسجّل
 * محضر وبنود متابعة. منفصل عن نظام الاجتماعات العام (meetings/SFU): ده تتبّع إشراف خفيف،
 * ولو الاجتماع أونلاين بيتحط له لينك خارجي.
 *
 *   status: scheduled | completed | cancelled
 *   mode:   in_person | online
 *   starts_at: UTC.
 *   reminder_24h_at / reminder_1h_at: dedup للتذكيرات (بتتصفّر لو الموعد اتغيّر).
 *
 * supervision_meeting_attendees: المدعوّين (المشرف المنظّم + الفريق).
 *   rsvp: pending | accepted | declined (الفريق بيردّ)، attended: بيسجّله المشرف عند إنهاء الاجتماع.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('supervision_meetings')) {
            Schema::create('supervision_meetings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('project_id');
                $table->unsignedBigInteger('created_by');
                $table->string('title', 190);
                $table->text('agenda')->nullable();
                $table->dateTime('starts_at');
                $table->unsignedSmallInteger('duration_minutes')->default(30);
                $table->string('mode', 20)->default('in_person');
                $table->string('location', 190)->nullable();
                $table->string('meeting_url', 500)->nullable();
                $table->string('status', 20)->default('scheduled');
                $table->text('minutes')->nullable();
                $table->text('action_items')->nullable();
                $table->string('cancel_reason', 500)->nullable();
                $table->dateTime('completed_at')->nullable();
                $table->unsignedBigInteger('completed_by')->nullable();
                $table->dateTime('reminder_24h_at')->nullable();
                $table->dateTime('reminder_1h_at')->nullable();
                $table->dateTime('created_at')->useCurrent();
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

                $table->foreign('project_id', 'fk_sm_project')->references('id')->on('projects')->onDelete('cascade');
                $table->index(['project_id', 'starts_at'], 'idx_sm_project_start');
                $table->index(['status', 'starts_at'], 'idx_sm_status_start');
                $table->index('created_by', 'idx_sm_creator');
            });
        }

        if (!Schema::hasTable('supervision_meeting_attendees')) {
            Schema::create('supervision_meeting_attendees', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('meeting_id');
                $table->unsignedBigInteger('user_id');
                $table->string('role', 20)->default('team');
                $table->string('rsvp', 20)->default('pending');
                $table->boolean('attended')->nullable();
                $table->dateTime('responded_at')->nullable();
                $table->dateTime('created_at')->useCurrent();
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

                $table->foreign('meeting_id', 'fk_sma_meeting')->references('id')->on('supervision_meetings')->onDelete('cascade');
                $table->unique(['meeting_id', 'user_id'], 'uq_sma_meeting_user');
                $table->index('user_id', 'idx_sma_user');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supervision_meeting_attendees');
        Schema::dropIfExists('supervision_meetings');
    }
};
