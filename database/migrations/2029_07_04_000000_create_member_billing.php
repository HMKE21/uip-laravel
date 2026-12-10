<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الخطوة 4 (الدفع) للعضو العام:
 *  - member_plans: خطط وأسعار لكل خدمة (مرة واحدة once / شهري monthly).
 *  - member_payment_methods: طرق الدفع اليدوي (فودافون كاش / إنستاباي ...) اللي بيظهرها الأدمن للعضو.
 *  - member_payments: كل محاولة دفع (يدوي بإيصال أو Paymob) + رقم الإيصال.
 *  - أعمدة الاشتراك على member_service_requests (الخطة، النوع، تاريخ التفعيل والانتهاء).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('member_plans', function (Blueprint $t) {
            $t->id();
            $t->string('service', 20);
            $t->string('name_ar', 120);
            $t->string('name_en', 120)->nullable();
            $t->string('billing', 10)->default('monthly'); // once | monthly
            $t->decimal('price', 10, 2);
            $t->unsignedSmallInteger('duration_days')->nullable(); // للشهري (الافتراضي 30)
            $t->boolean('active')->default(true);
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
            $t->index(['service', 'active']);
        });

        Schema::create('member_payment_methods', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 20)->default('other'); // vodafone_cash | instapay | bank | other
            $t->string('label', 120);
            $t->string('account', 190); // رقم المحفظة / عنوان إنستاباي / رقم الحساب
            $t->string('holder_name', 120)->nullable();
            $t->text('instructions')->nullable();
            $t->boolean('active')->default(true);
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
        });

        Schema::create('member_payments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('request_id')->index(); // member_service_requests.id
            $t->string('service', 20);
            $t->unsignedBigInteger('plan_id')->nullable();
            $t->string('billing', 10)->default('once');
            $t->decimal('amount', 10, 2);
            $t->string('currency', 3)->default('EGP');
            $t->string('gateway', 12)->default('manual'); // manual | paymob
            $t->unsignedBigInteger('method_id')->nullable();
            $t->string('method_label', 120)->nullable();
            $t->string('status', 12)->default('pending'); // pending | paid | rejected | failed | cancelled
            $t->string('reference', 120)->nullable(); // رقم العملية اللي كتبه العضو
            $t->string('proof_path')->nullable();
            $t->string('proof_name')->nullable();
            $t->string('proof_mime', 100)->nullable();
            $t->unsignedInteger('proof_size')->nullable();
            $t->string('reject_reason')->nullable();
            $t->unsignedBigInteger('confirmed_by')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->string('receipt_no', 30)->nullable()->unique();
            $t->string('gateway_ref', 60)->nullable()->unique(); // merchant_order_id بتاع Paymob
            $t->string('gateway_order_id', 40)->nullable();
            $t->string('gateway_txn_id', 40)->nullable()->unique();
            $t->timestamp('period_start')->nullable();
            $t->timestamp('period_end')->nullable();
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });

        Schema::table('member_service_requests', function (Blueprint $t) {
            $t->unsignedBigInteger('plan_id')->nullable()->after('price');
            $t->string('billing', 10)->nullable()->after('plan_id'); // once | monthly
            $t->unsignedSmallInteger('duration_days')->nullable()->after('billing');
            $t->timestamp('activated_at')->nullable()->after('duration_days');
            $t->timestamp('expires_at')->nullable()->after('activated_at'); // null = من غير انتهاء
            $t->timestamp('reminded_at')->nullable()->after('expires_at');
            $t->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::table('member_service_requests', function (Blueprint $t) {
            $t->dropIndex(['status', 'expires_at']);
            $t->dropColumn(['plan_id', 'billing', 'duration_days', 'activated_at', 'expires_at', 'reminded_at']);
        });
        Schema::dropIfExists('member_payments');
        Schema::dropIfExists('member_payment_methods');
        Schema::dropIfExists('member_plans');
    }
};
