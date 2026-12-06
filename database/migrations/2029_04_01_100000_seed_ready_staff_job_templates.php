<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * قوالب وظائف جاهزة للموظفين (قوالب النظام، متاحة لكل الجامعات): الجامعة تستخدمها زي ما هي أو تعمل منها نسخة مخصّصة.
 *
 *  - بتكمّل القوالب الـ8 الأصلية بوصف واضح (والقوالب الأصلية بتاخد وصف بس، ماتتشالش منها صلاحية).
 *  - قوالب جديدة للجامعة/الكلية (مشرف كروت، رئيس شؤون طلبة، مدخل بيانات، استقبال، متابعة مصاريف، مراقب نتائج، مراجع داخلي)
 *    وقوالب لنطاق الأمن (مراقب، محلل، استجابة للحوادث).
 *  - صلاحية idcards.settings (إعدادات وقواعد ورسوم الكروت) كانت مستخدمة في الـ routes من غير ما تتسجّل في الكتالوج.
 *
 * فصل المهام (StaffGovernanceService): مفيش قالب فيه إصدار كارت (idcards.issue) مع تأكيد دفع (fees.manage) مع بعض.
 * كل التغييرات idempotent: تشغيلها تاني مايكرّرش ولا يغيّر وظائف الجامعات المخصّصة.
 */
return new class extends Migration {
    private const CARD_SETTINGS = ['idcards.settings', 'idcards', 'Change ID card settings, issue rules and card fees'];

    /**
     * slug => [ar, en, description, perms[], require_2fa]
     * @var array<string, array{0:string,1:string,2:string,3:string[],4:int}>
     */
    private array $new = [
        'card_supervisor' => [
            'مشرف كروت الهوية', 'ID card supervisor',
            'يصدر ويطبع الكروت ويتابع رسومها، ويضبط إعدادات وقواعد الكروت. مش بيأكد الدفع — ده للمالية. | Issues and prints cards, follows their fees and sets card rules. Cannot confirm payments (finance does).',
            ['idcards.view', 'idcards.issue', 'idcards.fees', 'idcards.settings', 'students.view', 'reports.view'], 0,
        ],
        'student_affairs_head' => [
            'رئيس شؤون الطلبة', 'Head of student affairs',
            'ملفات الطلبة وحالتهم، والطلبات الإدارية (مراجعة وإصدار)، وبيشوف الكروت والمصاريف قراءة فقط. | Student files and status, administrative requests (review and issue); read-only on cards and fees.',
            ['students.view', 'students.manage', 'admin_requests.view', 'admin_requests.process', 'idcards.view', 'fees.view', 'reports.view'], 0,
        ],
        'data_entry' => [
            'مدخل بيانات الطلبة', 'Student data entry',
            'يضيف ويعدّل بيانات الطلبة بس، من غير مصاريف أو كروت أو تقارير. | Adds and edits student records only — no fees, cards or reports.',
            ['students.view', 'students.manage'], 0,
        ],
        'front_desk' => [
            'استقبال وخدمة الطلبة', 'Front desk',
            'يبحث عن الطالب ويتابع طلباته الإدارية وحالة كارته، قراءة فقط. | Looks up a student and follows their administrative requests and card status — read only.',
            ['students.view', 'admin_requests.view', 'idcards.view'], 0,
        ],
        'fees_viewer' => [
            'متابعة المصاريف (قراءة فقط)', 'Fees follow-up (read only)',
            'يتابع مين دفع ومين متأخر في المصاريف ورسوم الكروت من غير ما يسجّل أو يأكّد دفع. | Follows who paid and who is late (fees and card fees) without recording or confirming payments.',
            ['fees.view', 'idcards.fees', 'students.view', 'reports.view'], 0,
        ],
        'results_viewer' => [
            'مراقب النتائج (قراءة فقط)', 'Results monitor (read only)',
            'يشوف بيانات الكنترول والنتائج وكشوف الدرجات من غير تعديل أو اعتماد. | Views exam-control data, results and grade sheets — no editing or release.',
            ['exams.control.view', 'students.view', 'reports.view'], 0,
        ],
        'internal_auditor' => [
            'مراجع داخلي', 'Internal auditor',
            'اطلاع للقراءة فقط على الطلبة والمصاريف والكروت والطلبات والنتائج وحسابات الموظفين وسجل تصرفاتهم. | Read-only access to students, fees, cards, requests, results, staff accounts and the staff activity log.',
            ['students.view', 'fees.view', 'idcards.view', 'idcards.fees', 'admin_requests.view', 'exams.control.view', 'reports.view', 'staff.view', 'staff.audit'], 1,
        ],
        'security_monitor' => [
            'مراقب أمن', 'Security monitor',
            'يتابع لوحة الأمان وأمان الامتحانات للقراءة فقط. | Watches the security dashboard and exam security — read only.',
            ['security.dashboard.view', 'security.exams.view'], 1,
        ],
        'security_analyst' => [
            'محلل أمن', 'Security analyst',
            'يحلل المخاطر والامتثال والتصعيد ويطلّع تقارير الأمان، من غير تعديل سياسات أو حظر. | Analyses risk, compliance and escalation and produces security reports — cannot change policies or block.',
            ['security.dashboard.view', 'security.risk.view', 'security.compliance.view', 'security.escalation.view', 'security.exams.view', 'security.reports.generate'], 1,
        ],
        'security_responder' => [
            'استجابة الحوادث الأمنية', 'Incident responder',
            'يتعامل مع الحوادث والثغرات والتنبيهات والجلسات ويتابع التصعيد. | Handles incidents, vulnerabilities, alerts and sessions and follows escalation.',
            ['security.dashboard.view', 'security.incidents.manage', 'security.vulnerabilities.manage', 'security.notifications.manage', 'security.sessions.manage', 'security.risk.view', 'security.escalation.view'], 1,
        ],
    ];

    /** وصف القوالب الأصلية (بيتكتب بس لو لسه فاضي) + صلاحيات ناقصة منطقيًا (بتتضاف، مابتتشالش). */
    private array $existing = [
        'hr_manager'      => ['يدير حسابات الموظفين ووظائفهم ونطاقاتهم ويشوف سجل تصرفاتهم. | Manages staff accounts, jobs and scopes and reads their activity log.', []],
        'card_officer'    => ['يصدر ويعيد إصدار ويطبع كروت الهوية ويتابع رسومها. | Issues, re-issues and prints ID cards and follows their fees.', []],
        'student_affairs' => ['ملفات الطلبة وحالتهم، ويشوف الطلبات الإدارية والكروت للقراءة. | Student records and status; reads administrative requests and cards.', []],
        'finance'         => ['يتابع المصاريف ويأكّد المدفوعات والاسترداد ويتابع رسوم الكروت. 2FA إجباري. | Follows fees, confirms payments and refunds and follows card fees. 2FA required.', []],
        'admin_requests'  => ['يراجع الطلبات الإدارية ويعتمد ويصدر المستندات. | Reviews administrative requests and approves and issues documents.', []],
        'admission'       => ['طلبات القبول والانضمام وتسجيل الطلبة الجدد. على مستوى الجامعة بس. | Admission and join requests and registering new students. University-wide only.', ['students.manage']],
        'exam_control'    => ['كنترول الامتحانات: كشوف الدرجات واعتماد وإعلان النتائج ونظام الدرجات. | Exam control: grade sheets, releasing results and the grading scale.', []],
        'it_support'      => ['دعم فني: يشوف حسابات الموظفين والطلبة والتقارير قراءة فقط. | IT support: reads staff and student accounts and reports.', []],
    ];

    public function up(): void
    {
        if (!Schema::hasTable('staff_job_templates') || !Schema::hasTable('permissions')) {
            return;
        }
        $has2fa = Schema::hasColumn('staff_job_templates', 'require_2fa');

        // صلاحية إعدادات الكروت.
        [$slug, $module, $desc] = self::CARD_SETTINGS;
        if (!DB::table('permissions')->where('slug', $slug)->exists()) {
            DB::table('permissions')->insert(['slug' => $slug, 'module' => $module, 'description' => $desc]);
        }
        $permIds = DB::table('permissions')->pluck('id', 'slug');
        $adminId = DB::table('roles')->where('slug', 'admin')->value('id');
        if ($adminId && isset($permIds[$slug]) && !DB::table('role_permission')->where(['role_id' => $adminId, 'permission_id' => $permIds[$slug]])->exists()) {
            DB::table('role_permission')->insert(['role_id' => $adminId, 'permission_id' => $permIds[$slug]]);
        }

        $grant = function (int $templateId, array $perms) use ($permIds) {
            foreach ($perms as $p) {
                if (isset($permIds[$p]) && !DB::table('staff_job_template_permissions')->where(['template_id' => $templateId, 'permission_id' => $permIds[$p]])->exists()) {
                    DB::table('staff_job_template_permissions')->insert(['template_id' => $templateId, 'permission_id' => $permIds[$p]]);
                }
            }
        };

        foreach ($this->existing as $slug => [$description, $extra]) {
            $id = DB::table('staff_job_templates')->whereNull('university_id')->where('slug', $slug)->value('id');
            if (!$id) {
                continue;
            }
            DB::table('staff_job_templates')->where('id', $id)->where(fn ($q) => $q->whereNull('description')->orWhere('description', ''))
                ->update(['description' => mb_substr($description, 0, 255)]);
            $grant((int) $id, $extra);
        }

        foreach ($this->new as $slug => [$ar, $en, $description, $perms, $twoFa]) {
            $id = DB::table('staff_job_templates')->whereNull('university_id')->where('slug', $slug)->value('id');
            if (!$id) {
                $row = [
                    'university_id' => null, 'slug' => $slug, 'name_ar' => $ar, 'name_en' => $en,
                    'description' => mb_substr($description, 0, 255), 'is_system' => 1, 'is_active' => 1,
                ];
                if ($has2fa) {
                    $row['require_2fa'] = $twoFa;
                }
                $id = DB::table('staff_job_templates')->insertGetId($row);
            }
            $grant((int) $id, $perms);
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('staff_job_templates')) {
            return;
        }
        // القوالب الجديدة بس (لو وظيفة اتعيّنت لموظفين، الـ FK بيمنع الحذف — فنسيبها).
        $ids = DB::table('staff_job_templates')->whereNull('university_id')->whereIn('slug', array_keys($this->new))
            ->whereNotIn('id', DB::table('staff_accounts')->whereNotNull('job_template_id')->pluck('job_template_id'))->pluck('id');
        DB::table('staff_job_template_permissions')->whereIn('template_id', $ids)->delete();
        DB::table('staff_job_templates')->whereIn('id', $ids)->delete();
    }
};
