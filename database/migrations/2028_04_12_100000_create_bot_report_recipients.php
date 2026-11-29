<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * مستلمو التقارير على Telegram: المستخدم بيسجّل رقم موبايل، وصاحب الرقم بيشاركه مع بوت الأمان (زرار "مشاركة رقمي")
 * فيتربط الرقم بـ chat_id ويتحسب "متأكَّد". الإرسال مبيشتغلش قبل التأكيد (قيد من Telegram: البوت مينفعش يبدأ محادثة برقم).
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('bot_report_recipients')) {
            Schema::create('bot_report_recipients', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('owner_user_id')->index();   // المستخدم اللي سجّل الرقم (بيشوف ويبعت لمستلميه بس)
                $t->string('label', 120)->nullable();               // اسم مختصر للمستلم
                $t->string('phone', 32);                            // زي ما اتكتب
                $t->string('phone_norm', 20)->index();              // أرقام بس بصيغة دولية
                $t->string('chat_id', 32)->nullable();              // بيتملي لما صاحب الرقم يشاركه مع البوت
                $t->string('telegram_username', 80)->nullable();
                $t->timestamp('verified_at')->nullable();
                $t->timestamp('last_sent_at')->nullable();
                $t->unsignedInteger('send_count')->default(0);
                $t->timestamps();
                $t->unique(['owner_user_id', 'phone_norm'], 'uq_brr_owner_phone');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_report_recipients');
    }
};
