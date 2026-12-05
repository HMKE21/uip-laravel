<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * سياسة التسجيل: منع التسجيل في أي مادة قبل سداد الدفعة الأولى (القسط الأول) من المصروفات الدراسية.
 *  registration_policies.enforce_payment : null = يورّث من الأعلى ثم config/registration.php (الافتراضي: مفعّل).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('registration_policies') && !Schema::hasColumn('registration_policies', 'enforce_payment')) {
            Schema::table('registration_policies', function (Blueprint $table) {
                $table->boolean('enforce_payment')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('registration_policies') && Schema::hasColumn('registration_policies', 'enforce_payment')) {
            Schema::table('registration_policies', fn (Blueprint $t) => $t->dropColumn('enforce_payment'));
        }
    }
};
