<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * UIPull: تسجيل دخول حقيقي للمواقع اللي بتطلب كده (يوتيوب بيطلب "ثبّت إنك مش بوت"، فيميو بيطلب حساب...).
 * الأدمن بيضيف صف لكل موقع من لوحة UIPE Pull Control، والتحميل بيستخدمه تلقائيًا لما رابط الطالب يطابق الدومين.
 *
 *   domains    دومينات الموقع مفصولة بفاصلة (youtube.com,youtu.be) — بتتطابق مع الدومين واللواحق بتاعته.
 *   cookies    ملف cookies بصيغة Netscape (مشفّر بـ APP_KEY) — الطريقة الوحيدة لتسجيل الدخول في يوتيوب.
 *   extractor  اسم الموقع عند yt-dlp (مثلًا vimeo) — مطلوب بس لو هتستخدم username/password.
 *   username / password   لمواقع بتدعم الدخول بحساب (فيميو وغيره). الباسورد مشفّر ومبيرجعش في أي API.
 * الأسرار مبتتعرضش ولا بتتسجّل في أي لوج.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('uipull_site_logins')) {
            return;
        }
        Schema::create('uipull_site_logins', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('domains', 500);
            $table->string('extractor', 40)->nullable();
            $table->longText('cookies')->nullable();
            $table->string('username', 190)->nullable();
            $table->text('password')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamp('last_ok_at')->nullable();
            $table->timestamp('last_fail_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->index('enabled');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('uipull_site_logins');
    }
};
