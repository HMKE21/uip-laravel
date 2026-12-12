<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الأجهزة المربوطة بـ QR: كل جلسة مربوطة بتفتكر الجلسة (الجهاز الأساسي) اللي وافقت عليها.
 *  linked_from_session_id  id جلسة الجهاز الأساسي اللي وافق على الربط، null = دخول عادي / قديم.
 * بيستخدمها خيار "اقفل الأجهزة المربوطة لما الأساسي يخرج" (UserSessionService::end → closeLinkedOf).
 * nullable ومن غير foreign key: الجلسات القديمة بتفضل شغالة، والكود بيشتغل حتى لو الـ migration اتأخرت (hasLinkedFromColumn).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_sessions') && !Schema::hasColumn('user_sessions', 'linked_from_session_id')) {
            Schema::table('user_sessions', function (Blueprint $table) {
                $table->unsignedBigInteger('linked_from_session_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('user_sessions') && Schema::hasColumn('user_sessions', 'linked_from_session_id')) {
            Schema::table('user_sessions', function (Blueprint $table) {
                $table->dropColumn('linked_from_session_id');
            });
        }
    }
};
