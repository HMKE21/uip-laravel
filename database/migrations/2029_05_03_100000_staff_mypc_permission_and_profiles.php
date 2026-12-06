<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1) صلاحية «جهازي» (mypc.use): مش افتراضية لأي موظف. الجهة اللي أنشأت الحساب (جامعة/كلية/أمن/أدمن) هي اللي تفتحها
 *    لوظيفة أو لموظف بعينه، أو توافق على طلب الموظف. الأدمن بياخدها تلقائي زي باقي الكتالوج.
 * 2) بروفايل الموظف (نبذة / مكتب / مواعيد) في جدول منفصل علشان مايلمسش جدول users.
 *
 * آمن لإعادة التشغيل.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!DB::table('permissions')->where('slug', 'mypc.use')->exists()) {
            DB::table('permissions')->insert([
                'slug' => 'mypc.use', 'module' => 'mypc',
                'description' => 'Use My PC (desktop, files and drive) from a staff account',
            ]);
        }
        $permId = DB::table('permissions')->where('slug', 'mypc.use')->value('id');
        $adminId = DB::table('roles')->where('slug', 'admin')->value('id');
        if ($permId && $adminId && !DB::table('role_permission')->where(['role_id' => $adminId, 'permission_id' => $permId])->exists()) {
            DB::table('role_permission')->insert(['role_id' => $adminId, 'permission_id' => $permId]);
        }

        if (!Schema::hasTable('staff_profiles')) {
            Schema::create('staff_profiles', function (Blueprint $t) {
                $t->unsignedBigInteger('user_id')->primary();
                $t->string('bio', 500)->nullable();
                $t->string('office', 120)->nullable();
                $t->string('office_hours', 160)->nullable();
                $t->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_profiles');
        $permId = DB::table('permissions')->where('slug', 'mypc.use')->value('id');
        if ($permId) {
            DB::table('role_permission')->where('permission_id', $permId)->delete();
            DB::table('user_permission_overrides')->where('permission_id', $permId)->delete();
            DB::table('staff_job_template_permissions')->where('permission_id', $permId)->delete();
            DB::table('permissions')->where('id', $permId)->delete();
        }
    }
};
