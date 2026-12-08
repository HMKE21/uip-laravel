<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * UIPull — سجل تحميلات الطلبة من الروابط (فيديو/صوت/صورة). صف لكل طلب تحميل.
 *   status    queued | running | done | failed | canceled
 *   kind      video | audio | image
 *   quality   للفيديو: الارتفاع (مثلًا 720)، للصوت: الـ bitrate (مثلًا 192) — NULL = أفضل متاح
 *   format    الامتداد النهائي (mp4 / mp3 / m4a / jpg ...)
 *   node_id   الملف الناتج في "جهازي" (drive_nodes.id) بعد النجاح
 *   progress  0..100
 * الحصة اليومية بتتحسب من created_at لكل user_id، فالفهرس (user_id, created_at) ضروري.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('uipull_jobs')) {
            return;
        }
        Schema::create('uipull_jobs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('url', 2000);
            $table->string('host', 190)->nullable();
            $table->string('title', 300)->nullable();
            $table->string('thumbnail', 2000)->nullable();
            $table->string('kind', 8)->default('video');
            $table->unsignedSmallInteger('quality')->nullable();
            $table->string('format', 8)->nullable();
            $table->string('status', 10)->default('queued');
            $table->unsignedTinyInteger('progress')->default(0);
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->unsignedInteger('duration_sec')->nullable();
            $table->unsignedBigInteger('node_id')->nullable();
            $table->string('error_code', 40)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['user_id', 'status']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('uipull_jobs');
    }
};
