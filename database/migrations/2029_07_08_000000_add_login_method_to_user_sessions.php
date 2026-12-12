<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الأجهزة المربوطة بـ QR (الإعدادات ▸ الأمان والأجهزة): كل جلسة بتفتكر دخلت إزاي.
 *  login_method  'qr' لو الجلسة اتفتحت بالدخول بـ QR من جهاز تاني (شوف QrLoginController::verify)، وإلا null (دخول عادي / قديم).
 * nullable: الجلسات القديمة بتفضل شغالة، والكود بيشتغل حتى لو الـ migration اتأخرت (UserSessionService::hasLoginMethodColumn).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_sessions') && !Schema::hasColumn('user_sessions', 'login_method')) {
            Schema::table('user_sessions', function (Blueprint $table) {
                $table->string('login_method', 16)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('user_sessions') && Schema::hasColumn('user_sessions', 'login_method')) {
            Schema::table('user_sessions', function (Blueprint $table) {
                $table->dropColumn('login_method');
            });
        }
    }
};
