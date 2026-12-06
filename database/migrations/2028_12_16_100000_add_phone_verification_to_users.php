<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * UIPE Communication Gateway — البند 2: توثيق رقم الموبايل.
 *  phone_verified_at   : وقت التوثيق.
 *  phone_verified_hash : hash الرقم المتوثّق (E.164). لو الرقم اتغيّر من أي شاشة تانية الـ hash مبيبقاش مطابق فالتوثيق بيسقط تلقائيًا
 *                        (فمفيش OTP بيتبعت لرقم مش متوثّق، ومن غير ما نلمس باقي شاشات تعديل الرقم).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'phone_verified_at')) {
                $table->timestamp('phone_verified_at')->nullable();
            }
            if (!Schema::hasColumn('users', 'phone_verified_hash')) {
                $table->char('phone_verified_hash', 64)->nullable()->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach (['phone_verified_hash', 'phone_verified_at'] as $c) {
                if (Schema::hasColumn('users', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};
