<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Legal Center — سجل موافقات المستخدم وقت إنشاء الحساب.
 *
 * صف لكل (مستخدم، مستند، إصدار): terms-of-service / privacy-policy / acceptable-use / eligibility (إجباري)،
 * و marketing (اختياري: accepted = true|false). بنحفظ وقت الموافقة وIP والـ user-agent كإثبات.
 * لما إصدار مستند يتغيّر (LegalConsent::REQUIRED) ممكن نطلب موافقة جديدة والقديمة تفضل محفوظة.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_legal_consents')) {
            return;
        }
        Schema::create('user_legal_consents', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('document', 60);
            $t->string('version', 20);
            $t->boolean('accepted')->default(true);
            $t->string('source', 20)->default('register'); // register | social
            $t->string('ip', 45)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->timestamp('accepted_at')->useCurrent();
            $t->unique(['user_id', 'document', 'version'], 'ulc_user_doc_ver_unique');
            $t->index('document');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_legal_consents');
    }
};
