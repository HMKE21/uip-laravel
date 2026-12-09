<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * UIPull: حسابات المنصات اللي كل مستخدم بيربطها بنفسه (يوتيوب، فيسبوك، إنستجرام، تيك توك، X).
 * المستخدم بيسجّل دخول بحسابه جوه نافذة التطبيق (أندرويد) والتطبيق بيبعت جلسة الدخول (cookies) هنا؛
 * التحميلات بتاعته هو بس بتستخدمها، وبتاخد الأولوية على تسجيل الدخول العام اللي الأدمن ضايفه (uipull_site_logins).
 *
 *   platform   مفتاح المنصة (App\Support\UIPullPlatforms): youtube | facebook | instagram | tiktok | x
 *   domains    دومينات المنصة (نسخة وقت الربط) — نفس صيغة uipull_site_logins.
 *   cookies    ملف cookies بصيغة Netscape، مشفّر بـ APP_KEY، ومبيرجعش في أي API.
 * صف واحد لكل (مستخدم، منصة).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('uipull_user_logins')) {
            return;
        }
        Schema::create('uipull_user_logins', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('platform', 30);
            $table->string('domains', 500);
            $table->longText('cookies')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamp('last_ok_at')->nullable();
            $table->timestamp('last_fail_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'platform']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('uipull_user_logins');
    }
};
