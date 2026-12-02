<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — الحلقات المسجّلة (سلاسل دروس من فيديوهات يوتيوب بتتعرض جوه المنصة).
 *
 * منفصلة تمامًا عن الحلقات المباشرة (deen_halaqat*): دي محتوى بيضيفه الأدمن (deen.manage) بنفسه، مفيش معلّم ولا تسجيل ولا اجتماعات.
 *
 * - deen_recorded_series   : السلسلة (عنوان، اسم الشيخ/المحاضر، وصف، تصنيف، مستوى، لغة، غلاف) + حالتها (draft | published | archived).
 * - deen_recorded_lessons  : الدرس = فيديو يوتيوب واحد (youtube_id) + ترتيب + مدة + نقطة بداية/نهاية اختيارية (لقطع جزء من فيديو أطول).
 * - deen_recorded_progress : تقدّم كل مستخدم في كل درس (آخر نقطة مشاهدة + اكتمل ولا لأ) عشان "كمّل من حيث وقفت".
 * - deen_recorded_revisions: سجل التغييرات (append-only، مفيش تعديل ولا مسح من الكود) زي deen_halaqat_revisions.
 *
 * مفيش صلاحيات جديدة: القراءة deen.use (كل الأدوار) والإدارة deen.manage (موجودة من F3). الجداول فقط.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('deen_recorded_series')) {
            Schema::create('deen_recorded_series', function (Blueprint $t) {
                $t->id();
                $t->char('uuid', 36)->unique();
                $t->string('title', 160);
                $t->string('speaker_name', 120)->nullable();
                $t->text('speaker_bio')->nullable();
                $t->text('description')->nullable();
                $t->string('category', 24)->default('general');
                $t->string('level', 16)->default('all');
                $t->string('language', 8)->default('ar');
                $t->string('cover_url', 500)->nullable();          // غلاف مخصّص (https). لو فاضي بنستخدم صورة أول درس.
                $t->boolean('featured')->default(false);
                $t->unsignedInteger('sort_order')->default(0);
                $t->string('status', 12)->default('draft');         // draft | published | archived
                $t->string('source_playlist_id', 64)->nullable();   // لو السلسلة اتستوردت من قائمة تشغيل
                $t->unsignedInteger('lessons_count')->default(0);   // دروس منشورة فقط
                $t->unsignedInteger('total_seconds')->default(0);
                $t->timestamp('published_at')->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->timestamps();
                $t->index(['status', 'category'], 'idx_recseries_status_cat');
                $t->index(['status', 'featured', 'published_at'], 'idx_recseries_feat');
            });
        }

        if (!Schema::hasTable('deen_recorded_lessons')) {
            Schema::create('deen_recorded_lessons', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('series_id');
                $t->unsignedInteger('position')->default(1);
                $t->string('title', 200);
                $t->text('description')->nullable();
                $t->char('youtube_id', 11);
                $t->unsignedInteger('duration_seconds')->nullable();
                $t->unsignedInteger('start_seconds')->default(0);
                $t->unsignedInteger('end_seconds')->nullable();
                $t->string('status', 12)->default('published');     // published | hidden
                $t->timestamps();
                $t->unique(['series_id', 'youtube_id'], 'uq_reclesson_video');
                $t->index(['series_id', 'position'], 'idx_reclesson_pos');
            });
        }

        if (!Schema::hasTable('deen_recorded_progress')) {
            Schema::create('deen_recorded_progress', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id');
                $t->unsignedBigInteger('series_id');
                $t->unsignedBigInteger('lesson_id');
                $t->unsignedInteger('position_seconds')->default(0);
                $t->unsignedInteger('duration_seconds')->nullable();
                $t->timestamp('completed_at')->nullable();
                $t->timestamp('last_watched_at')->nullable();
                $t->timestamps();
                $t->unique(['user_id', 'lesson_id'], 'uq_recprog_user_lesson');
                $t->index(['user_id', 'series_id'], 'idx_recprog_user_series');
                $t->index(['user_id', 'last_watched_at'], 'idx_recprog_recent');
            });
        }

        if (!Schema::hasTable('deen_recorded_revisions')) {
            Schema::create('deen_recorded_revisions', function (Blueprint $t) {
                $t->id();
                $t->string('subject_type', 12);                     // series | lesson
                $t->unsignedBigInteger('subject_id');
                $t->string('action', 24);                           // create | edit | publish | unpublish | archive | restore | add_lessons | edit_lesson | remove_lesson | reorder | import
                $t->string('from_status', 12)->nullable();
                $t->string('to_status', 12)->nullable();
                $t->unsignedBigInteger('actor_id')->nullable()->index();
                $t->text('note')->nullable();
                $t->string('ip_address', 45)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->index(['subject_type', 'subject_id', 'id'], 'idx_recrev_subject');
            });
        }
    }

    public function down(): void
    {
        // عمدًا فاضية: سجل التغييرات وتقدّم الطلاب مش بيتمسحوا من rollback (نفس سياسة migrations قسم الدين).
    }
};
