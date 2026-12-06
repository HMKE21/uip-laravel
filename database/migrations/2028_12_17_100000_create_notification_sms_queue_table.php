<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * UIPE Communication Gateway — البند 3: طابور SMS الإشعارات (زي notification_email_queue بس للـ SMS).
 * بيشيل الرسائل المؤجّلة لبعد ساعات الهدوء، وبيمنع تعطيل الطلب الأصلي (الإرسال في الخلفية عبر comms:send-sms-queue).
 * نص الرسالة هنا مش سرّي (إشعارات عامة)، والـ OTP مبيعدّيش من هنا أبدًا.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('notification_sms_queue')) {
            return;
        }
        Schema::create('notification_sms_queue', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('notification_id')->nullable()->unique();
            $table->string('purpose', 32)->default('notify');      // notify | security | fees | exams | account_lock
            $table->string('sms_category', 24)->nullable();         // security | exams | fees | projects | university | system
            $table->string('priority', 8)->default('normal');
            $table->text('body');
            $table->string('locale', 5)->default('ar');
            $table->unsignedBigInteger('university_id')->nullable();
            $table->string('status', 10)->default('pending');       // pending | sending | sent | failed | expired
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedTinyInteger('max_attempts')->default(3);
            $table->dateTime('next_attempt_at');
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->dateTime('created_at')->nullable();

            $table->index(['status', 'next_attempt_at']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_sms_queue');
    }
};
