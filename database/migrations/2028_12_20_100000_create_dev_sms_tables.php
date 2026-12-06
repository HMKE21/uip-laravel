<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * البند 7 (Developer Center): إرسال SMS من الـ Developer API.
 *  - comm_messages: أعمدة تربط الرسالة بالمطوّر/التطبيق + مرجع العميل (client_ref) عشان الـ webhooks والاستعلام.
 *  - dev_sms_sandbox: رسائل الـ Sandbox (مفيش حاجة بتتبعت فعلًا).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('comm_messages')) {
            Schema::table('comm_messages', function (Blueprint $t) {
                if (!Schema::hasColumn('comm_messages', 'dev_user_id')) {
                    $t->unsignedBigInteger('dev_user_id')->nullable()->index();
                }
                if (!Schema::hasColumn('comm_messages', 'dev_app_id')) {
                    $t->unsignedBigInteger('dev_app_id')->nullable();
                }
                if (!Schema::hasColumn('comm_messages', 'client_ref')) {
                    $t->string('client_ref', 64)->nullable();
                }
            });
        }

        if (!Schema::hasTable('dev_sms_sandbox')) {
            Schema::create('dev_sms_sandbox', function (Blueprint $t) {
                $t->id();
                $t->char('uuid', 36)->unique();
                $t->unsignedBigInteger('user_id')->index();
                $t->unsignedBigInteger('app_id')->nullable();
                $t->string('to_masked', 64);
                $t->string('body', 1600);
                $t->unsignedTinyInteger('segments')->default(1);
                $t->string('status', 16)->default('delivered');   // delivered | failed
                $t->string('error_code', 48)->nullable();
                $t->string('client_ref', 64)->nullable();
                $t->timestamp('created_at')->nullable();
                $t->timestamp('delivered_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dev_sms_sandbox');
        if (Schema::hasTable('comm_messages')) {
            Schema::table('comm_messages', function (Blueprint $t) {
                foreach (['dev_user_id', 'dev_app_id', 'client_ref'] as $c) {
                    if (Schema::hasColumn('comm_messages', $c)) {
                        $t->dropColumn($c);
                    }
                }
            });
        }
    }
};
