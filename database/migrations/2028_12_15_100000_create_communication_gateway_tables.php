<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * UIPE Communication Gateway — البند 1.
 *  comm_provider_configs : مزوّد القناة (SMS) — صف عام (university_id = NULL) + override لكل جامعة. الأسرار مشفّرة بـ APP_KEY.
 *  comm_messages         : سجل كل رسالة خرجت من البوابة (الرقم مقنّع + hash، ونص الـ OTP مبيتخزنش أبدًا).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('comm_provider_configs')) {
            Schema::create('comm_provider_configs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id')->nullable()->index();
                $table->string('channel', 12)->default('sms');
                $table->string('driver', 24);
                $table->string('sender_id', 32)->nullable();
                $table->text('credentials')->nullable();   // JSON مشفّر
                $table->json('options')->nullable();
                $table->boolean('enabled')->default(true);
                $table->unsignedBigInteger('updated_by_user_id')->nullable();
                $table->timestamps();
                $table->unique(['university_id', 'channel'], 'uq_comm_cfg_scope');
            });
        }

        if (!Schema::hasTable('comm_messages')) {
            Schema::create('comm_messages', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->char('group_uuid', 36)->nullable()->index();   // رسايل نفس الطلب (إيميل + SMS fallback)
                $table->unsignedBigInteger('university_id')->nullable()->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('channel', 12);
                $table->string('purpose', 48)->default('general');
                $table->string('driver', 24)->nullable();
                $table->string('to_masked', 64);
                $table->char('to_hash', 64)->index();
                $table->string('locale', 5)->default('ar');
                $table->boolean('is_secret')->default(false);
                $table->text('body')->nullable();                      // null لو secret (OTP)
                $table->string('status', 16)->default('queued');      // queued | sent | delivered | failed | blocked
                $table->string('provider_message_id', 96)->nullable()->index();
                $table->string('error_code', 48)->nullable();
                $table->string('error', 500)->nullable();
                $table->unsignedTinyInteger('segments')->default(1);
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('delivered_at')->nullable();
                $table->timestamps();
                $table->index(['status', 'created_at'], 'idx_comm_msg_status');
                $table->index(['channel', 'created_at'], 'idx_comm_msg_channel');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('comm_messages');
        Schema::dropIfExists('comm_provider_configs');
    }
};
