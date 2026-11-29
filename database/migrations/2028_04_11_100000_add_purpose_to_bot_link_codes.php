<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * أكواد الربط بقت ليها غرض: security (بوت الأمان، لفريق الأمان) | chat (بوت المحادثة العام، لأي مستخدم مسجّل).
 * الأكواد القديمة بتاخد security تلقائيًا.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('bot_link_codes') && !Schema::hasColumn('bot_link_codes', 'purpose')) {
            Schema::table('bot_link_codes', function (Blueprint $t) {
                $t->string('purpose', 16)->default('security')->after('user_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('bot_link_codes') && Schema::hasColumn('bot_link_codes', 'purpose')) {
            Schema::table('bot_link_codes', function (Blueprint $t) {
                $t->dropColumn('purpose');
            });
        }
    }
};
