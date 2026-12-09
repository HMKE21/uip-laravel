<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الريلز (Reels) — فيديوهات رأسية قصيرة زي فيسبوك/إنستجرام. منفصلة عن المنشورات (posts) لكن بتستخدم:
 *   - post_media لتخزين الفيديو (نفس فحوصات الأمان + التحويل لـ mp4 + الصورة المصغّرة)
 *   - post_follows للمتابعة، و user_blocks للحظر
 *
 *  reels          الريل نفسه + العدّادات
 *  reel_hashtags  الوسوم
 *  reel_likes     لايك واحد لكل مستخدم
 *  reel_views     مشاهدة (مدة المشاهدة + اكتمال) — وقود ترتيب الفيد
 *  reel_saves     حفظ
 *  reel_shares    سجل المشاركات (نسخ رابط / مشاركة في الشات / تضمين)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('reels')) {
            Schema::create('reels', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('university_id')->nullable();
                $table->unsignedBigInteger('media_id')->nullable();              // post_media.id (الفيديو)
                $table->string('caption', 2200)->nullable();
                $table->string('language', 5)->nullable();
                $table->string('audio_title', 120)->nullable();                  // "المقطع الصوتي الأصلي" أو اسم الموسيقى
                $table->string('visibility', 12)->default('public');             // public | followers | private
                $table->string('status', 12)->default('published');              // draft | published | archived | removed
                $table->string('comments_mode', 10)->default('everyone');        // everyone | followers | none
                $table->boolean('allow_download')->default(0);
                $table->boolean('allow_embed')->default(1);
                $table->boolean('hide_counts')->default(0);
                $table->unsignedInteger('duration_seconds')->nullable();
                $table->unsignedInteger('width')->nullable();
                $table->unsignedInteger('height')->nullable();
                $table->string('removed_reason', 255)->nullable();
                $table->unsignedInteger('likes_count')->default(0);
                $table->unsignedInteger('comments_count')->default(0);
                $table->unsignedInteger('reposts_count')->default(0);
                $table->unsignedInteger('saves_count')->default(0);
                $table->unsignedInteger('shares_count')->default(0);
                $table->unsignedBigInteger('views_count')->default(0);
                $table->dateTime('published_at')->nullable();
                $table->dateTime('edited_at')->nullable();
                $table->dateTime('created_at')->useCurrent();
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
                $table->dateTime('deleted_at')->nullable();
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
                $table->foreign('media_id')->references('id')->on('post_media')->nullOnDelete();
                $table->index(['status', 'visibility', 'published_at'], 'idx_reels_feed');
                $table->index(['user_id', 'status', 'published_at'], 'idx_reels_user');
                $table->index(['university_id', 'status', 'published_at'], 'idx_reels_uni');
                $table->unique(['media_id'], 'uq_reels_media');
            });
        }

        if (!Schema::hasTable('reel_hashtags')) {
            Schema::create('reel_hashtags', function (Blueprint $table) {
                $table->unsignedBigInteger('reel_id');
                $table->string('tag', 60);
                $table->primary(['reel_id', 'tag']);
                $table->index(['tag'], 'idx_reel_hashtags_tag');
                $table->foreign('reel_id')->references('id')->on('reels')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('reel_likes')) {
            Schema::create('reel_likes', function (Blueprint $table) {
                $table->unsignedBigInteger('reel_id');
                $table->unsignedBigInteger('user_id');
                $table->dateTime('created_at')->useCurrent();
                $table->primary(['reel_id', 'user_id']);
                $table->index(['user_id', 'created_at'], 'idx_reel_likes_user');
                $table->foreign('reel_id')->references('id')->on('reels')->onDelete('cascade');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('reel_views')) {
            Schema::create('reel_views', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('reel_id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedInteger('watched_ms')->default(0);
                $table->boolean('completed')->default(0);
                $table->dateTime('created_at')->useCurrent();
                $table->index(['reel_id', 'user_id'], 'idx_reel_views_reel_user');
                $table->index(['user_id', 'created_at'], 'idx_reel_views_user');
                $table->foreign('reel_id')->references('id')->on('reels')->onDelete('cascade');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('reel_saves')) {
            Schema::create('reel_saves', function (Blueprint $table) {
                $table->unsignedBigInteger('reel_id');
                $table->unsignedBigInteger('user_id');
                $table->dateTime('created_at')->useCurrent();
                $table->primary(['reel_id', 'user_id']);
                $table->index(['user_id', 'created_at'], 'idx_reel_saves_user');
                $table->foreign('reel_id')->references('id')->on('reels')->onDelete('cascade');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('reel_shares')) {
            Schema::create('reel_shares', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('reel_id');
                $table->unsignedBigInteger('user_id');
                $table->string('channel', 12)->default('link');                   // link | chat | embed | other
                $table->dateTime('created_at')->useCurrent();
                $table->index(['reel_id'], 'idx_reel_shares_reel');
                $table->foreign('reel_id')->references('id')->on('reels')->onDelete('cascade');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            });
        }
    }

    public function down(): void
    {
        foreach (['reel_shares', 'reel_saves', 'reel_views', 'reel_likes', 'reel_hashtags', 'reels'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
