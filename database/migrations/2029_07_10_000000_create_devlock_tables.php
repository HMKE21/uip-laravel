<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admin → قفل أدوات المطوّر (DevTools Lock): كل التحكم من لوحة الأدمن بدل ملف .env.
 *
 *  devlock_settings : key/value صغير (الإعدادات العامة + قواعد الأدوار JSON). الـ .env يفضل قيمة افتراضية لو المفتاح مش هنا.
 *  devlock_grants   : صلاحية/منع لحساب بعينه، لمدة (expires_at) أو لحد ما تتسحب (revoked_at).
 *                       mode = allow (القفل شغّال والحساب يقدر يفتحه بالاختصار) | open (مفيش قفل خالص) | deny (مفيش فتح حتى لو دوره مسموح).
 *  devlock_events   : مين فتح/قفل الأدوات من المتصفح (للمراقبة).
 * الجداول على قاعدة المنصة الأم.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('devlock_settings')) {
            Schema::create('devlock_settings', function (Blueprint $t) {
                $t->id();
                $t->string('key', 100)->unique();
                $t->text('value')->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('devlock_grants')) {
            Schema::create('devlock_grants', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id')->index();
                $t->string('mode', 10); // allow | open | deny
                $t->unsignedSmallInteger('unlock_min')->nullable(); // مدة فتح التبويب لحساب بعينه (null = الافتراضي)
                $t->dateTime('expires_at')->nullable()->index();     // null = بدون انتهاء (لحد السحب)
                $t->dateTime('revoked_at')->nullable();
                $t->unsignedBigInteger('revoked_by')->nullable();
                $t->string('note', 255)->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamps();
                $t->index(['user_id', 'revoked_at']);
            });
        }

        if (!Schema::hasTable('devlock_events')) {
            Schema::create('devlock_events', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id')->index();
                $t->string('event', 12); // unlock | lock
                $t->string('ip', 45)->nullable();
                $t->string('user_agent', 160)->nullable();
                $t->dateTime('created_at')->useCurrent()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('devlock_events');
        Schema::dropIfExists('devlock_grants');
        Schema::dropIfExists('devlock_settings');
    }
};
