<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * UIPE Bot: قاعدة المعرفة (عربي/إنجليزي) + جلسات المحادثة (موقع / Telegram) + الرسائل + أكواد ربط الأدمن + حالة الإرسال التلقائي.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('bot_knowledge')) {
            Schema::create('bot_knowledge', function (Blueprint $t) {
                $t->id();
                $t->string('slug', 120)->unique();
                $t->string('category', 60)->index();          // platform | account | student | university | exams | ai | security | meetings | support ...
                $t->string('audience', 120)->nullable();      // فاضي = الكل | أو أدوار مفصولة بفاصلة (student,university,...)
                $t->string('title_ar', 200);
                $t->string('title_en', 200);
                $t->text('answer_ar');
                $t->text('answer_en');
                $t->json('questions_ar')->nullable();         // أمثلة أسئلة (بتحسّن المطابقة)
                $t->json('questions_en')->nullable();
                $t->json('keywords')->nullable();             // كلمات مفتاحية مختلطة (عربي/إنجليزي/فرانكو)
                $t->json('links')->nullable();                // [{label_ar,label_en,path}]
                $t->json('related')->nullable();              // slugs مقترحة بعد الرد
                $t->unsignedSmallInteger('priority')->default(50);
                $t->boolean('is_active')->default(true)->index();
                $t->unsignedInteger('hit_count')->default(0);
                $t->unsignedInteger('helpful_count')->default(0);
                $t->unsignedInteger('unhelpful_count')->default(0);
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('bot_sessions')) {
            Schema::create('bot_sessions', function (Blueprint $t) {
                $t->id();
                $t->string('uuid', 64)->unique();
                $t->string('channel', 20)->index();            // web | telegram
                $t->string('external_id', 64)->nullable();     // Telegram chat id
                $t->unsignedBigInteger('user_id')->nullable()->index();
                $t->string('role', 40)->nullable();
                $t->string('language', 5)->default('ar');
                $t->string('telegram_username', 80)->nullable();
                $t->string('display_name', 120)->nullable();
                $t->boolean('is_security_admin')->default(false);
                $t->boolean('push_enabled')->default(true);    // يستقبل التنبيهات التلقائية (للأدمن بس)
                $t->json('state')->nullable();                 // حالة انتظار (مثلاً مستني IP)
                $t->timestamp('last_seen_at')->nullable();
                $t->timestamps();
                $t->unique(['channel', 'external_id']);
            });
        }

        if (!Schema::hasTable('bot_messages')) {
            Schema::create('bot_messages', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('session_id')->index();
                $t->string('role', 12);                         // user | bot
                $t->text('content');
                $t->string('source', 16)->nullable();           // smalltalk | faq | kb | llm | command | fallback | guard
                $t->string('intent', 120)->nullable();
                $t->decimal('confidence', 4, 3)->nullable();
                $t->string('language', 5)->nullable();
                $t->unsignedInteger('latency_ms')->nullable();
                $t->tinyInteger('feedback')->nullable();        // 1 مفيد | -1 مش مفيد
                $t->timestamp('created_at')->useCurrent()->index();
            });
        }

        if (!Schema::hasTable('bot_link_codes')) {
            Schema::create('bot_link_codes', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id')->index();
                $t->string('code_hash', 64)->unique();
                $t->timestamp('expires_at');
                $t->timestamp('used_at')->nullable();
                $t->timestamp('created_at')->useCurrent();
            });
        }

        if (!Schema::hasTable('bot_state')) {
            Schema::create('bot_state', function (Blueprint $t) {
                $t->string('k', 80)->primary();
                $t->text('v')->nullable();
                $t->timestamp('updated_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['bot_state', 'bot_link_codes', 'bot_messages', 'bot_sessions', 'bot_knowledge'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
    }
};
