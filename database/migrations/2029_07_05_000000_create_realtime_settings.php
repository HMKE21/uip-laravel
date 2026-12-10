<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * خطة Pusher الاحتياطي — بند 3: إعدادات الـ Realtime في DB بدل ENV.
 *
 * جدول key/value صغير (الوضع، الأولوية، العتبات، مفاتيح Pusher).
 * القيم الحساسة (pusher.secret) بتتخزن مشفّرة (is_secret = 1) ومابترجعش للواجهة أبداً.
 * الـ ENV يفضل قيمة افتراضية: لو المفتاح مش في الجدول (أو فاضي) بيتستخدم ENV.
 * الجدول على قاعدة المنصة الأم (مش قاعدة العميل) لأن سيرفرات الـ WebSocket مشتركة.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('realtime_settings')) {
            return;
        }

        Schema::create('realtime_settings', function (Blueprint $t) {
            $t->id();
            $t->string('key', 100)->unique();
            $t->text('value')->nullable();
            $t->boolean('is_secret')->default(false);
            $t->unsignedBigInteger('updated_by')->nullable(); // مين عدّل آخر مرة (audit في بند 10)
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('realtime_settings');
    }
};
