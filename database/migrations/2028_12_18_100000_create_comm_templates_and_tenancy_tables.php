<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * UIPE Communication Gateway — البند 4 (القوالب + multi-tenant + الحصص والأرصدة).
 *
 *  comm_templates        : قوالب مخصّصة لكل حدث ولغة (عام university_id = NULL، أو override لجامعة). الافتراضي جوه الكود (CommTemplateCatalog).
 *  comm_tenant_settings  : إعدادات الاتصال لكل جامعة (تفعيل SMS، السماح بمزوّد المنصة، الاسم التجاري، Sender ID، الدول، الحدود، أوضاع الأغراض).
 *  comm_quotas           : حصة شهرية (بالشرايح) و/أو رصيد مدفوع مسبقًا لكل جامعة.
 *  comm_credit_ledger    : دفتر حركات الرصيد (شحن / تسوية / خصم / استرداد).
 *  comm_messages         : عمودين جداد → credits_charged (اللي اتخصم من رصيد الجامعة) و template_key (القالب المستخدم).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('comm_templates')) {
            Schema::create('comm_templates', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id')->nullable()->index();
                $table->string('event_key', 64);
                $table->char('locale', 2);
                $table->text('sms_body')->nullable();
                $table->string('email_subject', 200)->nullable();
                $table->text('email_body')->nullable();
                $table->boolean('enabled')->default(true);
                $table->unsignedBigInteger('updated_by_user_id')->nullable();
                $table->timestamps();
                $table->unique(['university_id', 'event_key', 'locale'], 'uq_comm_tpl_scope');
                $table->index(['event_key', 'locale'], 'idx_comm_tpl_event');
            });
        }

        if (!Schema::hasTable('comm_tenant_settings')) {
            Schema::create('comm_tenant_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id')->unique();
                $table->boolean('sms_enabled')->default(true);            // مفتاح إيقاف SMS للجامعة (الأدمن)
                $table->boolean('allow_global_provider')->default(true);  // لو false الجامعة لازم يكون ليها مزوّد خاص
                $table->string('brand_ar', 32)->nullable();               // الاسم اللي بيظهر في نص الرسالة {brand} (الافتراضي UIPE)
                $table->string('brand_en', 32)->nullable();
                $table->string('sender_id', 32)->nullable();              // Sender ID بيتطبّق لما الجامعة بتستخدم مزوّد المنصة
                $table->char('default_locale', 2)->nullable();
                $table->json('allowed_countries')->nullable();            // null = نفس الإعداد العام (الأدمن فقط)
                $table->json('limits')->nullable();                       // per_number_hour / per_number_day / per_scope_day (الأدمن فقط)
                $table->json('modes')->nullable();                        // {purpose: mode} override لأوضاع القنوات للجامعة
                $table->unsignedBigInteger('updated_by_user_id')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('comm_quotas')) {
            Schema::create('comm_quotas', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id')->unique();
                $table->unsignedInteger('monthly_limit')->nullable();     // شرايح SMS في الشهر — null = بلا حد
                $table->boolean('credits_enabled')->default(false);       // لو true كل SMS بيتخصم من credit_balance
                $table->bigInteger('credit_balance')->default(0);         // شرايح
                $table->unsignedInteger('low_threshold')->default(0);     // تحذير لما الرصيد ينزل لحد ده
                $table->boolean('hard_stop')->default(true);              // false = تحذير بس من غير منع
                $table->timestamp('low_notified_at')->nullable();
                $table->unsignedBigInteger('updated_by_user_id')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('comm_credit_ledger')) {
            Schema::create('comm_credit_ledger', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id')->index();
                $table->bigInteger('delta');
                $table->bigInteger('balance_after');
                $table->string('reason', 16);                             // topup | adjust | charge | refund
                $table->unsignedBigInteger('message_id')->nullable()->index();
                $table->string('note', 190)->nullable();
                $table->unsignedBigInteger('by_user_id')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['university_id', 'id'], 'idx_comm_ledger_scope');
            });
        }

        if (Schema::hasTable('comm_messages')) {
            Schema::table('comm_messages', function (Blueprint $table) {
                if (!Schema::hasColumn('comm_messages', 'credits_charged')) {
                    $table->unsignedSmallInteger('credits_charged')->default(0)->after('segments');
                }
                if (!Schema::hasColumn('comm_messages', 'template_key')) {
                    $table->string('template_key', 64)->nullable()->after('purpose');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('comm_messages')) {
            Schema::table('comm_messages', function (Blueprint $table) {
                foreach (['credits_charged', 'template_key'] as $c) {
                    if (Schema::hasColumn('comm_messages', $c)) {
                        $table->dropColumn($c);
                    }
                }
            });
        }
        Schema::dropIfExists('comm_credit_ledger');
        Schema::dropIfExists('comm_quotas');
        Schema::dropIfExists('comm_tenant_settings');
        Schema::dropIfExists('comm_templates');
    }
};
