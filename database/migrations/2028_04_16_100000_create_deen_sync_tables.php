<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — F5: مزامنة بيانات المستخدم بين أجهزته.
 *
 * - deen_sync_state : صف لكل مستخدم فعّل المزامنة: عدّاد التغييرات (seq) + حالة الموافقة + epoch (بيتزوّد لما المستخدم يمسح نسخة السيرفر).
 * - deen_sync_docs  : مستند لكل (مستخدم، مجموعة، مفتاح). المحتوى مشفّر (Crypt) والتعديل بيزوّد rev؛ الحذف tombstone عشان باقي الأجهزة تعرف.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('deen_sync_state')) {
            Schema::create('deen_sync_state', function (Blueprint $t) {
                $t->unsignedBigInteger('user_id')->primary();
                $t->boolean('enabled')->default(false);
                $t->boolean('sensitive')->default(false);
                $t->unsignedBigInteger('seq')->default(0);
                $t->unsignedInteger('epoch')->default(1);
                $t->timestamp('last_sync_at')->nullable();
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('deen_sync_docs')) {
            Schema::create('deen_sync_docs', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id');
                $t->string('collection', 24);
                $t->string('doc_key', 80);
                $t->longText('payload')->nullable();               // JSON مشفّر؛ null للمحذوف
                $t->boolean('deleted')->default(false);
                $t->unsignedInteger('rev')->default(1);
                $t->unsignedBigInteger('seq');
                $t->string('device_id', 64)->nullable();
                $t->unsignedBigInteger('client_updated_at')->default(0);   // ms
                $t->timestamps();
                $t->unique(['user_id', 'collection', 'doc_key'], 'uq_deen_sync_doc');
                $t->index(['user_id', 'seq'], 'idx_deen_sync_user_seq');
                $t->index(['deleted', 'updated_at'], 'idx_deen_sync_prune');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('deen_sync_docs');
        Schema::dropIfExists('deen_sync_state');
    }
};
