<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * reel_reposts — إعادة نشر ريل (مستخدم واحد = ريبوست واحد لكل ريل). عدّاده في reels.reposts_count.
 * (جدول الريلز الأساسي ما كانش فيه جدول للريبوست، فبنضيفه هنا بدل ما نعدّل migration اتشغّلت قبل كده.)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('reel_reposts')) {
            Schema::create('reel_reposts', function (Blueprint $table) {
                $table->unsignedBigInteger('reel_id');
                $table->unsignedBigInteger('user_id');
                $table->dateTime('created_at')->useCurrent();
                $table->primary(['reel_id', 'user_id']);
                $table->index(['user_id', 'created_at'], 'idx_reel_reposts_user');
                $table->foreign('reel_id')->references('id')->on('reels')->onDelete('cascade');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reel_reposts');
    }
};
