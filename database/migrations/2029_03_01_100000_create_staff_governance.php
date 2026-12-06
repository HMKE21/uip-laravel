<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * الرقابة والحوكمة (المرحلة D — البنود 8 و9 و10):
 *  - user_permission_overrides.expires_at / reason : صلاحيات مؤقتة (تفويض/إجازة) بتنتهي لوحدها.
 *  - staff_job_templates.require_2fa               : وظيفة بتلزم 2FA (المالية افتراضيًا).
 *  - staff_governance_settings                     : سياسات الجامعة (عمر الباسورد، فصل المهام، 2FA للمالية/الأمن). university_id = null → الافتراضي للمنصة.
 *  - staff_duty_events                             : مين عمل إيه على إيه (لفصل المهام: اللي ينشئ كارت مايأكدش دفعه).
 *  - staff_chat_oversight                          : تصاريح الاطلاع الرقابي على شات موظف (سبب مكتوب + فترة + مدة + إشعار للموظف).
 *  - صلاحيات staff.audit (سجل الموظفين) و staff.oversight (الاطلاع الرقابي).
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('user_permission_overrides')) {
            Schema::table('user_permission_overrides', function (Blueprint $t) {
                if (!Schema::hasColumn('user_permission_overrides', 'expires_at')) {
                    $t->dateTime('expires_at')->nullable();
                    $t->index('expires_at', 'idx_upo_expires');
                }
                if (!Schema::hasColumn('user_permission_overrides', 'reason')) {
                    $t->string('reason', 255)->nullable();
                }
            });
        }

        if (Schema::hasTable('staff_job_templates') && !Schema::hasColumn('staff_job_templates', 'require_2fa')) {
            Schema::table('staff_job_templates', function (Blueprint $t) {
                $t->boolean('require_2fa')->default(0);
            });
            DB::table('staff_job_templates')->whereNull('university_id')->where('slug', 'finance')->update(['require_2fa' => 1]);
        }

        if (!Schema::hasTable('staff_governance_settings')) {
            Schema::create('staff_governance_settings', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('university_id')->nullable();
                $t->unsignedSmallInteger('password_max_age_days')->default(0);   // 0 = بدون انتهاء
                $t->boolean('separation_of_duties')->default(1);
                $t->boolean('mfa_finance')->default(1);
                $t->boolean('mfa_security')->default(1);
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
                $t->unique('university_id', 'uq_sgs_university');
            });
        }

        if (!Schema::hasTable('staff_duty_events')) {
            Schema::create('staff_duty_events', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('university_id')->nullable();
                $t->string('duty', 30);               // card_issue | payment_confirm
                $t->string('subject_type', 40);       // student_fee
                $t->unsignedBigInteger('subject_id');
                $t->unsignedBigInteger('user_id');    // الشخص الفعلي (مش حساب الجامعة اللي بيشتغل بالنيابة عنه)
                $t->dateTime('created_at')->useCurrent();
                $t->index(['subject_type', 'subject_id', 'duty'], 'idx_sde_subject');
                $t->index('user_id', 'idx_sde_user');
            });
        }

        if (!Schema::hasTable('staff_chat_oversight')) {
            Schema::create('staff_chat_oversight', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('university_id')->nullable();
                $t->unsignedBigInteger('staff_account_id');
                $t->unsignedBigInteger('target_user_id');
                $t->unsignedBigInteger('requested_by');
                $t->string('reason', 1000);
                $t->date('date_from');
                $t->date('date_to');
                $t->dateTime('expires_at');
                $t->dateTime('revoked_at')->nullable();
                $t->unsignedBigInteger('revoked_by')->nullable();
                $t->unsignedInteger('reads')->default(0);
                $t->dateTime('created_at')->useCurrent();
                $t->index(['requested_by', 'expires_at'], 'idx_sco_requester');
                $t->index('target_user_id', 'idx_sco_target');
                $t->index('university_id', 'idx_sco_university');
            });
        }

        foreach ([
            ['staff.audit', 'staff', 'View the staff activity log, login history and sessions inside your scope'],
            ['staff.oversight', 'staff', 'Open a supervisory (written-reason, recorded, notified) read of an employee’s chat'],
        ] as [$slug, $module, $desc]) {
            if (!DB::table('permissions')->where('slug', $slug)->exists()) {
                DB::table('permissions')->insert(['slug' => $slug, 'module' => $module, 'description' => $desc]);
            }
        }
        $ids = DB::table('permissions')->whereIn('slug', ['staff.audit', 'staff.oversight'])->pluck('id', 'slug');
        $adminId = DB::table('roles')->where('slug', 'admin')->value('id');
        foreach ($ids as $pid) {
            if ($adminId && !DB::table('role_permission')->where(['role_id' => $adminId, 'permission_id' => $pid])->exists()) {
                DB::table('role_permission')->insert(['role_id' => $adminId, 'permission_id' => $pid]);
            }
        }
        // مسؤول حسابات الموظفين يشوف السجل (مش الاطلاع على الشات).
        $hr = DB::table('staff_job_templates')->whereNull('university_id')->where('slug', 'hr_manager')->value('id');
        if ($hr && isset($ids['staff.audit']) && !DB::table('staff_job_template_permissions')->where(['template_id' => $hr, 'permission_id' => $ids['staff.audit']])->exists()) {
            DB::table('staff_job_template_permissions')->insert(['template_id' => $hr, 'permission_id' => $ids['staff.audit']]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_chat_oversight');
        Schema::dropIfExists('staff_duty_events');
        Schema::dropIfExists('staff_governance_settings');
        if (Schema::hasColumn('staff_job_templates', 'require_2fa')) {
            Schema::table('staff_job_templates', fn (Blueprint $t) => $t->dropColumn('require_2fa'));
        }
        if (Schema::hasColumn('user_permission_overrides', 'expires_at')) {
            Schema::table('user_permission_overrides', function (Blueprint $t) {
                $t->dropIndex('idx_upo_expires');
                $t->dropColumn(['expires_at', 'reason']);
            });
        }
        DB::table('permissions')->whereIn('slug', ['staff.audit', 'staff.oversight'])->delete();
    }
};
