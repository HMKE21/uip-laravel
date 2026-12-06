<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * حسابات الموظفين (المرحلة A — البند 1 و3):
 *  - role جديد "employee" (موظف) — الدور الأساسي لأي موظف جامعة/كلية/أمن/منصة.
 *  - staff_accounts: بيانات الموظف (نطاقه، مسماه الوظيفي، حالته، مين أنشأه).
 *  - staff_account_scopes: تضييق النطاق (كليات للموظف على مستوى الجامعة، أقسام للموظف على مستوى الكلية).
 *  - staff_job_templates + staff_job_template_permissions: الوظائف (قوالب صلاحيات) — جاهزة من النظام أو مخصّصة لكل جامعة.
 * الصلاحيات الفعلية = صلاحيات الوظيفة + الأساسيات − الاستثناءات (user_permission_overrides الموجودة أصلًا).
 */
return new class extends Migration {
    /** @var array<int, array{0:string,1:string,2:string}> slug, module, description */
    private array $permissions = [
        ['staff.view',             'staff',           'View employee accounts inside your scope'],
        ['staff.manage',           'staff',           'Create and manage employee accounts inside your scope (never above your own permissions)'],
        ['idcards.view',           'idcards',         'View ID card requests, status and fees'],
        ['idcards.issue',          'idcards',         'Issue, re-issue and print ID cards'],
        ['idcards.fees',           'idcards',         'Follow up ID card fees and payments'],
        ['students.view',          'student_affairs', 'View student records inside your scope'],
        ['students.manage',        'student_affairs', 'Edit student records and status (student affairs)'],
        ['fees.view',              'finance',         'View student fees and payments'],
        ['fees.manage',            'finance',         'Manage student fees, confirm payments and refunds'],
        ['admin_requests.view',    'admin_requests',  'View administrative document requests'],
        ['admin_requests.process', 'admin_requests',  'Review, approve and issue administrative documents'],
        ['admission.manage',       'admission',       'Manage admission and join requests'],
        ['exams.control.view',     'exams',           'View exam control (kontrol) data'],
        ['exams.control.manage',   'exams',           'Manage exam control: schedules, results release, grade sheets'],
        ['reports.view',           'reports',         'View and export reports inside your scope'],
    ];

    /** @var array<string, array{ar:string,en:string,perms:string[]}> */
    private array $templates = [
        'hr_manager'      => ['ar' => 'مسؤول حسابات الموظفين', 'en' => 'Staff accounts manager', 'perms' => ['staff.view', 'staff.manage', 'reports.view']],
        'card_officer'    => ['ar' => 'موظف كروت الهوية',      'en' => 'ID card officer',          'perms' => ['idcards.view', 'idcards.issue', 'idcards.fees', 'students.view']],
        'student_affairs' => ['ar' => 'شؤون الطلبة',           'en' => 'Student affairs',          'perms' => ['students.view', 'students.manage', 'idcards.view', 'admin_requests.view', 'reports.view']],
        'finance'         => ['ar' => 'مالية ومصاريف',         'en' => 'Finance & fees',           'perms' => ['fees.view', 'fees.manage', 'idcards.view', 'idcards.fees', 'students.view', 'reports.view']],
        'admin_requests'  => ['ar' => 'الطلبات الإدارية',      'en' => 'Administrative requests',  'perms' => ['admin_requests.view', 'admin_requests.process', 'students.view']],
        'admission'       => ['ar' => 'قبول وتسجيل',           'en' => 'Admission & registration', 'perms' => ['admission.manage', 'students.view']],
        'exam_control'    => ['ar' => 'كنترول الامتحانات',     'en' => 'Exam control',             'perms' => ['exams.control.view', 'exams.control.manage', 'students.view', 'reports.view']],
        'it_support'      => ['ar' => 'دعم فني',               'en' => 'IT support',               'perms' => ['staff.view', 'students.view', 'reports.view']],
    ];

    public function up(): void
    {
        if (!Schema::hasTable('staff_job_templates')) {
            Schema::create('staff_job_templates', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('university_id')->nullable();   // null = قالب النظام (متاح للكل)
                $t->string('slug', 60);
                $t->string('name_ar', 120);
                $t->string('name_en', 120);
                $t->string('description', 255)->nullable();
                $t->boolean('is_system')->default(0);
                $t->boolean('is_active')->default(1);
                $t->unsignedBigInteger('created_by')->nullable();
                $t->dateTime('created_at')->useCurrent();
                $t->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
                $t->unique(['university_id', 'slug'], 'uq_sjt_university_slug');
                $t->index('is_active', 'idx_sjt_active');
                $t->foreign('university_id')->references('id')->on('universities')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('staff_job_template_permissions')) {
            Schema::create('staff_job_template_permissions', function (Blueprint $t) {
                $t->unsignedBigInteger('template_id');
                $t->unsignedInteger('permission_id');
                $t->primary(['template_id', 'permission_id']);
                $t->foreign('template_id')->references('id')->on('staff_job_templates')->onDelete('cascade');
                $t->foreign('permission_id')->references('id')->on('permissions')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('staff_accounts')) {
            Schema::create('staff_accounts', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id');
                $t->enum('scope_type', ['university', 'faculty', 'security', 'platform']);
                $t->unsignedBigInteger('university_id')->nullable();
                $t->unsignedBigInteger('faculty_id')->nullable();
                $t->unsignedBigInteger('job_template_id')->nullable();
                $t->string('job_title_ar', 120)->nullable();
                $t->string('job_title_en', 120)->nullable();
                $t->string('employee_number', 50)->nullable();
                $t->enum('status', ['active', 'suspended', 'inactive'])->default('active');
                $t->string('notes', 500)->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->dateTime('password_issued_at')->nullable();
                $t->dateTime('suspended_at')->nullable();
                $t->unsignedBigInteger('suspended_by')->nullable();
                $t->string('suspend_reason', 255)->nullable();
                $t->dateTime('last_activity_at')->nullable();
                $t->dateTime('created_at')->useCurrent();
                $t->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
                $t->unique('user_id', 'uq_staff_accounts_user');
                $t->unique(['university_id', 'employee_number'], 'uq_staff_accounts_uni_number');
                $t->index(['scope_type', 'university_id', 'faculty_id'], 'idx_staff_accounts_scope');
                $t->index('status', 'idx_staff_accounts_status');
                $t->index('job_template_id', 'idx_staff_accounts_template');
                $t->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
                $t->foreign('university_id')->references('id')->on('universities')->onDelete('cascade');
                $t->foreign('faculty_id')->references('id')->on('faculties')->onDelete('set null');
                $t->foreign('job_template_id')->references('id')->on('staff_job_templates')->onDelete('set null');
            });
        }

        if (!Schema::hasTable('staff_account_scopes')) {
            Schema::create('staff_account_scopes', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('staff_account_id');
                $t->unsignedBigInteger('faculty_id')->nullable();
                $t->unsignedBigInteger('department_id')->nullable();
                $t->index(['staff_account_id'], 'idx_sas_account');
                $t->foreign('staff_account_id')->references('id')->on('staff_accounts')->onDelete('cascade');
                $t->foreign('faculty_id')->references('id')->on('faculties')->onDelete('cascade');
                $t->foreign('department_id')->references('id')->on('departments')->onDelete('cascade');
            });
        }

        // دور "موظف".
        if (!DB::table('roles')->where('slug', 'employee')->exists()) {
            DB::table('roles')->insert([
                'slug' => 'employee', 'name_ar' => 'موظف', 'name_en' => 'Employee',
                'description' => 'University / faculty / security employee with a job-based permission set',
                'portal_prefix' => 'staff', 'is_system' => 1,
            ]);
        }

        // كتالوج الصلاحيات.
        foreach ($this->permissions as [$slug, $module, $desc]) {
            if (!DB::table('permissions')->where('slug', $slug)->exists()) {
                DB::table('permissions')->insert(['slug' => $slug, 'module' => $module, 'description' => $desc]);
            }
        }
        $permIds = DB::table('permissions')->pluck('id', 'slug');

        // قوالب الوظائف الجاهزة.
        foreach ($this->templates as $slug => $tpl) {
            $id = DB::table('staff_job_templates')->whereNull('university_id')->where('slug', $slug)->value('id')
                ?: DB::table('staff_job_templates')->insertGetId([
                    'university_id' => null, 'slug' => $slug, 'name_ar' => $tpl['ar'], 'name_en' => $tpl['en'], 'is_system' => 1, 'is_active' => 1,
                ]);
            foreach ($tpl['perms'] as $p) {
                if (isset($permIds[$p]) && !DB::table('staff_job_template_permissions')->where(['template_id' => $id, 'permission_id' => $permIds[$p]])->exists()) {
                    DB::table('staff_job_template_permissions')->insert(['template_id' => $id, 'permission_id' => $permIds[$p]]);
                }
            }
        }

        // الأدمن عنده كل الصلاحيات الجديدة.
        $adminId = DB::table('roles')->where('slug', 'admin')->value('id');
        if ($adminId) {
            foreach ($this->permissions as [$slug]) {
                if (isset($permIds[$slug]) && !DB::table('role_permission')->where(['role_id' => $adminId, 'permission_id' => $permIds[$slug]])->exists()) {
                    DB::table('role_permission')->insert(['role_id' => $adminId, 'permission_id' => $permIds[$slug]]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_account_scopes');
        Schema::dropIfExists('staff_accounts');
        Schema::dropIfExists('staff_job_template_permissions');
        Schema::dropIfExists('staff_job_templates');
        DB::table('user_roles')->whereIn('role_id', DB::table('roles')->where('slug', 'employee')->pluck('id'))->delete();
        DB::table('roles')->where('slug', 'employee')->delete();
        DB::table('permissions')->whereIn('slug', array_map(fn ($p) => $p[0], $this->permissions))->delete();
    }
};
