<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * طلبات صلاحية الموظفين: الموظف بيشوف الصفحة المقفولة ويطلب فتحها من جوّاها (صلاحية ناقصة أو نطاق ضيّق)،
 * والجهة اللي أنشأته (جامعة / كلية / أمن / أدمن) بتوافق أو ترفض. الموافقة بتمنح الصلاحية فورًا (دايمة أو لمدة).
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('staff_access_requests')) {
            return;
        }
        Schema::create('staff_access_requests', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('staff_account_id')->index();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('university_id')->nullable()->index();
            $t->enum('kind', ['permission', 'scope'])->default('permission'); // permission = صلاحية ناقصة، scope = تقييد بقسم بيمنع الصفحة
            $t->string('permission_slug', 100)->nullable();
            $t->string('page_path', 190)->nullable();
            $t->string('page_label', 120)->nullable();
            $t->string('reason', 500)->nullable();
            $t->enum('status', ['pending', 'approved', 'rejected', 'cancelled'])->default('pending')->index();
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->dateTime('decided_at')->nullable();
            $t->string('decision_note', 300)->nullable();
            $t->dateTime('grant_expires_at')->nullable(); // لو الموافقة لمدة
            $t->dateTime('created_at')->useCurrent();
            $t->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
            $t->index(['staff_account_id', 'status'], 'idx_sar_account_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_access_requests');
    }
};
