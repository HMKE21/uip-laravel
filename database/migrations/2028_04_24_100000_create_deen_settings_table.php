<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — بند 3: إعدادات القسم في قاعدة البيانات.
 *
 * قبل كده تشغيل/إيقاف الأقسام (التسميع، الحلقات، المزامنة...) واشتراط الاعتماد والموديل الافتراضي كانت في .env بس.
 * الجدول ده بيخزّن "تعديل" لكل مفتاح؛ لو مفيش صف للمفتاح، القيمة بتفضل زي ما هي في .env / config (fallback).
 *
 * - key        : مفتاح الإعداد (مسجّل في DeenSettings::definitions()، أي مفتاح غريب بيتتجاهل).
 * - value      : JSON (true / false / "quran-asr-small").
 * - updated_by : معرّف الأدمن اللي غيّر القيمة (للتدقيق، بدون أي بيانات شخصية تانية).
 *
 * مفيش صلاحيات جديدة: القراءة والتعديل بنفس deen.manage / deen.review الموجودين.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('deen_settings')) {
            return;
        }

        Schema::create('deen_settings', function (Blueprint $t) {
            $t->id();
            $t->string('key', 80)->unique();
            $t->text('value')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deen_settings');
    }
};
