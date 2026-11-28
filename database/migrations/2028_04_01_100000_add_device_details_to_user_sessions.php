<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * تفاصيل الجهاز على كل جلسة (الإعدادات ▸ الأمان والأجهزة):
 *  device_name    الاسم اللي صاحب الحساب سمّى بيه الجهاز (اختياري، بيفضل مع الجهاز بعد إعادة الدخول)
 *  device_model   الموديل/النظام اللي المتصفح بيقول عليه (Client Hints): "SM-S918B" / "Windows 11" …
 *  os_label       نظام التشغيل بالإصدار ("Windows 11", "Android 14")
 *  browser_label  المتصفح بالإصدار ("Chrome 131")
 *  network_label  مزوّد الإنترنت (ISP) من تحديد موقع الـ IP
 *  geo_at         آخر مرة اتحدد فيها الموقع التفصيلي للجلسة دي
 * كلها nullable: الجلسات القديمة بتفضل شغالة، وبتتملي أول ما الجهاز يفتح سطح المكتب.
 */
return new class extends Migration
{
    public function up(): void
    {
        $cols = [
            'device_name'   => fn (Blueprint $t) => $t->string('device_name', 60)->nullable(),
            'device_model'  => fn (Blueprint $t) => $t->string('device_model', 120)->nullable(),
            'os_label'      => fn (Blueprint $t) => $t->string('os_label', 60)->nullable(),
            'browser_label' => fn (Blueprint $t) => $t->string('browser_label', 60)->nullable(),
            'network_label' => fn (Blueprint $t) => $t->string('network_label', 120)->nullable(),
            'geo_at'        => fn (Blueprint $t) => $t->timestamp('geo_at')->nullable(),
        ];
        foreach ($cols as $name => $add) {
            if (!Schema::hasColumn('user_sessions', $name)) {
                Schema::table('user_sessions', function (Blueprint $table) use ($add) {
                    $add($table);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['device_name', 'device_model', 'os_label', 'browser_label', 'network_label', 'geo_at'] as $name) {
            if (Schema::hasColumn('user_sessions', $name)) {
                Schema::table('user_sessions', function (Blueprint $table) use ($name) {
                    $table->dropColumn($name);
                });
            }
        }
    }
};
