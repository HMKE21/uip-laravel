<?php

namespace Database\Seeders\Demo;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * الجزء 9: حسابات الموظفين (دور employee)
 *
 *  - موظفو الجامعة (نطاق university): مسؤول حسابات، مشرف كروت، مالية، قبول وتسجيل، رئيس شؤون طلبة، مراجع داخلي، دعم فني، كنترول...
 *  - موظفو كل كلية (نطاق faculty): شؤون طلبة، طلبات إدارية، مالية، كروت، كنترول، استقبال، مدخل بيانات، متابعة مصاريف...
 *  - تضييق النطاق (staff_account_scopes): بعض موظفي الجامعة محصورين في كليتين، وبعض موظفي الكليات محصورين في قسم/قسمين.
 *  - حالات الحسابات: نشط (الغالبية) · موقوف بسبب · غير نشط.
 *  - طلبات صلاحيات إضافية (staff_access_requests) بكل الحالات، وإعدادات الحوكمة، وأحداث فصل المهام
 *    (مين أكّد أي دفعة — موظف المالية بتاع الكلية بدل حساب الكلية).
 *
 * الوظائف بتتربط بقوالب النظام الجاهزة (staff_job_templates اللي university_id فيها NULL) بالـ slug.
 * كلمة السر: DEMO_ACCOUNTS_PASSWORD (الافتراضي Demo@12345678) زي باقي الحسابات الوهمية.
 * لازم يشتغل بعد DemoCoreSeeder (الكليات والأقسام)، والأفضل بعد DemoPaymentsSeeder (عشان أحداث فصل المهام).
 */
class DemoStaffSeeder extends Seeder
{
    private const REF = '2026-12-11 12:00:00';

    /** slug => [المسمى عربي, English] */
    private const TITLES = [
        'hr_manager'           => ['مسؤول حسابات الموظفين', 'Staff Accounts Manager'],
        'card_supervisor'      => ['مشرف كروت الهوية', 'ID Card Supervisor'],
        'card_officer'         => ['موظف كروت الهوية', 'ID Card Officer'],
        'finance'              => ['محاسب مصاريف', 'Fees Accountant'],
        'admission'            => ['موظف قبول وتسجيل', 'Admission & Registration Officer'],
        'student_affairs_head' => ['رئيس شؤون الطلبة', 'Head of Student Affairs'],
        'student_affairs'      => ['موظف شؤون طلبة', 'Student Affairs Officer'],
        'admin_requests'       => ['موظف الطلبات الإدارية', 'Administrative Requests Officer'],
        'internal_auditor'     => ['مراجع داخلي', 'Internal Auditor'],
        'it_support'           => ['أخصائي دعم فني', 'IT Support Specialist'],
        'exam_control'         => ['موظف كنترول', 'Exam Control Officer'],
        'results_viewer'       => ['مراقب نتائج', 'Results Monitor'],
        'front_desk'           => ['موظف استقبال وخدمة طلبة', 'Front Desk Officer'],
        'data_entry'           => ['مدخل بيانات طلبة', 'Student Data Entry Clerk'],
        'fees_viewer'          => ['متابع مصاريف', 'Fees Follow-up Clerk'],
    ];

    /** موظفو الجامعة: [slug => العدد] */
    private const UNI_JOBS = [
        'hr_manager' => 2, 'card_supervisor' => 2, 'finance' => 5, 'admission' => 6, 'student_affairs_head' => 2,
        'internal_auditor' => 3, 'it_support' => 4, 'exam_control' => 3, 'results_viewer' => 3,
    ];

    /** موظفو كل كلية: [slug => العدد] */
    private const FAC_JOBS = [
        'student_affairs_head' => 2, 'student_affairs' => 8, 'admin_requests' => 6, 'finance' => 4, 'card_officer' => 3,
        'exam_control' => 3, 'front_desk' => 4, 'data_entry' => 5, 'fees_viewer' => 3,
    ];

    private const SUSPEND_REASONS = ['إجازة بدون مرتب', 'تحقيق إداري جارٍ', 'نقل مؤقت لجهة أخرى', 'إيقاف بناءً على طلب مدير الإدارة'];

    private const ACCESS_REASONS = [
        'محتاج أراجع مصاريف الطلبة المتعثرين لإعداد تقرير الشهر.', 'مطلوب مني متابعة طلبات الإفادات لحد ما زميلي يرجع من الإجازة.',
        'الصلاحية لازمة لإنهاء كشوف الدرجات قبل موعد الاعتماد.', 'محتاج أطبع كروت دفعة الفرقة الأولى الجديدة.',
        'أحتاج الاطلاع على بيانات طلاب قسم آخر لحل مشكلة تحويل.',
    ];

    private int $uniId = 0;
    private int $uniUserId = 0;
    private int $refTs = 0;
    /** @var array<string,int> slug => template id */
    private array $tpl = [];
    private array $counters = [];

    public function run(): void
    {
        DemoKit::seed(20261223);
        DemoKit::flush();
        $this->command?->info('▶ Demo Staff: حسابات الموظفين + الوظائف + النطاقات + طلبات الصلاحيات');

        foreach (['staff_accounts', 'staff_account_scopes', 'staff_job_templates'] as $t) {
            if (!DemoKit::has($t)) {
                $this->command?->error("جدول {$t} غير موجود — شغّل php artisan migrate الأول.");

                return;
            }
        }
        $uni = DB::table('users')->where('email', DemoCatalog::UNIVERSITY_EMAIL)->first();
        if (!$uni) {
            $this->command?->error('حساب الجامعة غير موجود — شغّل DemoCoreSeeder الأول.');

            return;
        }
        $this->uniUserId = (int) $uni->id;
        $this->uniId = (int) DB::table('universities')->where('user_id', $uni->id)->value('id');
        $this->refTs = (int) strtotime(self::REF . ' UTC');

        if (DB::table('staff_accounts')->where('university_id', $this->uniId)->exists()) {
            $this->command?->warn('حسابات الموظفين الوهمية موجودة بالفعل — تم التخطي.');

            return;
        }

        $this->tpl = DB::table('staff_job_templates')->whereNull('university_id')->pluck('id', 'slug')->map(fn ($v) => (int) $v)->all();
        if ($this->tpl === []) {
            $this->command?->error('قوالب الوظائف مش موجودة — شغّل php artisan migrate الأول.');

            return;
        }

        $facs = $this->loadFaculties();
        if ($facs === []) {
            $this->command?->error('مفيش كليات — شغّل DemoCoreSeeder الأول.');

            return;
        }

        DB::transaction(function () use ($facs) {
            $roleId = DemoKit::ensureRole('employee', 'موظف', 'Employee');
            $accounts = $this->seedAccounts($facs, $roleId);
            $this->seedGovernance();
            $this->seedAccessRequests($accounts);
            $this->seedDutyEvents($accounts);
        });
    }

    // ───────────────────────────── loading ─────────────────────────────

    /** @return array<int,array{id:int,user_id:int,short:string,depts:array<int,int>}> */
    private function loadFaculties(): array
    {
        $out = [];
        foreach (DemoCatalog::faculties() as $facKey => $f) {
            $row = DB::table('faculties')->where('university_id', $this->uniId)->where('code', $f['code'])->first(['id', 'user_id']);
            if (!$row) {
                continue;
            }
            $out[(int) $row->id] = [
                'id' => (int) $row->id, 'user_id' => (int) $row->user_id, 'short' => $f['short_ar'], 'code' => $f['code'], 'key' => $facKey,
                'depts' => DB::table('departments')->where('faculty_id', $row->id)->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all(),
            ];
        }

        return $out;
    }

    // ───────────────────────────── accounts ─────────────────────────────

    /** @return array<int,array<string,mixed>> الحسابات اللي اتعملت (للخطوات اللي بعد كده) */
    private function seedAccounts(array $facs, int $roleId): array
    {
        $uid = DemoKit::nextId('users');
        $aid = DemoKit::nextId('staff_accounts');
        $now = DemoKit::now();
        $users = $roles = $accounts = $scopes = $list = [];

        $jobs = [];
        foreach (self::UNI_JOBS as $slug => $n) {
            for ($i = 0; $i < $n; $i++) {
                $jobs[] = ['slug' => $slug, 'scope' => 'university', 'fac' => null];
            }
        }
        foreach ($facs as $f) {
            foreach (self::FAC_JOBS as $slug => $n) {
                for ($i = 0; $i < $n; $i++) {
                    $jobs[] = ['slug' => $slug, 'scope' => 'faculty', 'fac' => $f];
                }
            }
        }

        $facIds = array_keys($facs);
        foreach ($jobs as $j) {
            $slug = $j['slug'];
            if (!isset($this->tpl[$slug])) {
                continue;   // قالب مش موجود في الـ DB (migration أقدم) — نتخطاه
            }
            $gender = DemoKit::gender($slug === 'front_desk' || $slug === 'student_affairs' ? 62 : 42);
            $p = DemoKit::person($gender);
            $email = DemoKit::accountEmail('staff', $j['fac']['key'] ?? 'university');   // staffcomputer1@uipe.com ... / staffuniversity1@uipe.com
            $hire = Carbon::now()->subDays(mt_rand(60, 365 * 9))->startOfDay();
            $yy = $hire->format('y');
            $this->counters[$yy] = ($this->counters[$yy] ?? 0) + 1;
            $empNo = 'E' . $yy . str_pad((string) $this->counters[$yy], 4, '0', STR_PAD_LEFT);

            $state = DemoKit::weighted(['active' => 92, 'suspended' => 4, 'inactive' => 4]);
            $lastAct = $state === 'active' ? Carbon::now()->subDays(mt_rand(0, 9))->subMinutes(mt_rand(0, 1400)) : Carbon::now()->subDays(mt_rand(20, 200));
            [$ti, $te] = self::TITLES[$slug];

            $users[] = [
                'id' => $uid, 'uuid' => DemoKit::uuid(), 'full_name' => $p['full_ar'], 'name_ar' => $p['full_ar'], 'name_en' => $p['full_en'],
                'username' => substr(DemoKit::username($email), 0, 24) . $uid, 'email' => $email, 'phone' => DemoKit::mobile(),
                'password_hash' => DemoKit::passwordHash(), 'avatar_path' => DemoAvatar::random($gender), 'preferred_language' => 'ar',
                'theme_preference' => DemoKit::chance(30) ? 'dark' : 'light', 'status' => $state === 'active' ? 'active' : 'suspended',
                'email_verified_at' => $now, 'last_login_at' => $lastAct->format('Y-m-d H:i:s'),
                'created_at' => $hire->format('Y-m-d H:i:s'), 'updated_at' => $now,
            ];
            $roles[] = ['user_id' => $uid, 'role_id' => $roleId, 'assigned_at' => $hire->format('Y-m-d H:i:s')];

            $facId = $j['fac']['id'] ?? null;
            $creator = $j['fac']['user_id'] ?? $this->uniUserId;
            $suspendedAt = $state === 'suspended' ? Carbon::now()->subDays(mt_rand(3, 90)) : null;
            $accounts[] = [
                'id' => $aid, 'user_id' => $uid, 'scope_type' => $j['scope'], 'university_id' => $this->uniId, 'faculty_id' => $facId,
                'job_template_id' => $this->tpl[$slug], 'job_title_ar' => $ti, 'job_title_en' => $te, 'employee_number' => $empNo,
                'status' => $state === 'active' ? 'active' : $state, 'notes' => DemoKit::chance(20) ? DemoKit::pick(['تعيين جديد بعقد سنوي', 'منقول من كلية أخرى', 'يعمل بنظام الورديات', 'مسؤول عن الفترة المسائية']) : null,
                'created_by' => $creator, 'updated_by' => $creator, 'password_issued_at' => $hire->format('Y-m-d H:i:s'),
                'suspended_at' => $suspendedAt?->format('Y-m-d H:i:s'), 'suspended_by' => $suspendedAt ? $this->uniUserId : null,
                'suspend_reason' => $suspendedAt ? DemoKit::pick(self::SUSPEND_REASONS) : null,
                'last_activity_at' => $lastAct->format('Y-m-d H:i:s'),
                'created_at' => $hire->format('Y-m-d H:i:s'), 'updated_at' => $now,
            ];

            // تضييق النطاق
            if ($j['scope'] === 'university' && $slug === 'admission' && count($facIds) > 2) {
                shuffle($facIds);
                foreach (array_slice($facIds, 0, 2) as $fid) {
                    $scopes[] = ['staff_account_id' => $aid, 'faculty_id' => $fid, 'department_id' => null];
                }
            }
            if ($j['scope'] === 'faculty' && in_array($slug, ['front_desk', 'data_entry', 'student_affairs'], true) && DemoKit::chance(50) && $j['fac']['depts']) {
                $d = $j['fac']['depts'];
                shuffle($d);
                foreach (array_slice($d, 0, mt_rand(1, 2)) as $did) {
                    $scopes[] = ['staff_account_id' => $aid, 'faculty_id' => $facId, 'department_id' => $did];
                }
            }

            $list[] = ['account_id' => $aid, 'user_id' => $uid, 'slug' => $slug, 'scope' => $j['scope'], 'faculty_id' => $facId, 'status' => $state, 'name' => $p['full_ar']];
            $uid++;
            $aid++;
        }

        DemoKit::insertMany('users', $users);
        DemoKit::insertMany('user_roles', $roles);
        DemoKit::insertMany('staff_accounts', $accounts);
        DemoKit::insertMany('staff_account_scopes', $scopes);

        $byScope = ['university' => 0, 'faculty' => 0];
        foreach ($list as $a) {
            $byScope[$a['scope']]++;
        }
        $this->command?->info(sprintf('✓ موظفين: %d (جامعة %d · كليات %d) | نطاقات مقيّدة: %d | الباسورد: %s', count($list), $byScope['university'], $byScope['faculty'], count($scopes), DemoKit::password()));

        return $list;
    }

    // ───────────────────────────── governance ─────────────────────────────

    private function seedGovernance(): void
    {
        if (!DemoKit::has('staff_governance_settings')) {
            return;
        }
        DB::table('staff_governance_settings')->updateOrInsert(['university_id' => $this->uniId], DemoKit::filter('staff_governance_settings', [
            'university_id' => $this->uniId, 'password_max_age_days' => 180, 'separation_of_duties' => 1, 'mfa_finance' => 1, 'mfa_security' => 1,
            'updated_by' => $this->uniUserId, 'updated_at' => DemoKit::now(),
        ]));
    }

    // ───────────────────────────── access requests ─────────────────────────────

    private function seedAccessRequests(array $accounts): void
    {
        if (!DemoKit::has('staff_access_requests')) {
            return;
        }
        $perms = [['fees.view', 'عرض المصاريف', '/staff/fees'], ['students.manage', 'إدارة بيانات الطلبة', '/staff/students'],
            ['idcards.issue', 'إصدار الكروت', '/staff/id-cards'], ['admin_requests.process', 'معالجة الطلبات الإدارية', '/staff/admin-requests'],
            ['reports.view', 'التقارير', '/staff/reports'], ['exams.control.view', 'الكنترول', '/staff/exam-control']];
        $active = array_values(array_filter($accounts, fn ($a) => $a['status'] === 'active'));
        shuffle($active);
        $rows = [];
        foreach (array_slice($active, 0, 14) as $a) {
            [$slug, $label, $path] = DemoKit::pick($perms);
            $status = DemoKit::weighted(['pending' => 35, 'approved' => 35, 'rejected' => 20, 'cancelled' => 10]);
            $created = Carbon::now()->subDays(mt_rand(0, 40))->subHours(mt_rand(0, 20));
            $decided = $status === 'pending' || $status === 'cancelled' ? null : $created->copy()->addHours(mt_rand(1, 48));
            $rows[] = [
                'staff_account_id' => $a['account_id'], 'user_id' => $a['user_id'], 'university_id' => $this->uniId, 'kind' => 'permission',
                'permission_slug' => $slug, 'page_path' => $path, 'page_label' => $label, 'reason' => DemoKit::pick(self::ACCESS_REASONS), 'status' => $status,
                'decided_by' => $decided ? $this->uniUserId : null, 'decided_at' => $decided?->format('Y-m-d H:i:s'),
                'decision_note' => $status === 'rejected' ? 'الصلاحية خارج نطاق وظيفتك الحالية.' : ($status === 'approved' ? 'تمت الموافقة لمدة أسبوعين.' : null),
                'grant_expires_at' => $status === 'approved' ? $decided->copy()->addDays(14)->format('Y-m-d H:i:s') : null,
                'created_at' => $created->format('Y-m-d H:i:s'), 'updated_at' => ($decided ?? $created)->format('Y-m-d H:i:s'),
            ];
        }
        $n = DemoKit::insertMany('staff_access_requests', $rows);
        $this->command?->line("  • طلبات صلاحيات: {$n}");
    }

    // ───────────────────────────── duty events ─────────────────────────────

    /** أحداث فصل المهام: دفعات مؤكَّدة اتأكدت بواسطة موظف المالية بتاع كلية الطالب. */
    private function seedDutyEvents(array $accounts): void
    {
        if (!DemoKit::has('staff_duty_events') || !DemoKit::has('fee_payments')) {
            return;
        }
        $finByFac = [];
        foreach ($accounts as $a) {
            if ($a['slug'] === 'finance' && $a['status'] === 'active') {
                $finByFac[$a['faculty_id'] ?? 0][] = $a['user_id'];
            }
        }
        if ($finByFac === []) {
            return;
        }
        $pays = DB::table('fee_payments as p')->join('students as s', 's.id', '=', 'p.student_id')
            ->where('p.status', 'confirmed')->where('s.university_id', $this->uniId)->where('p.method', '!=', 'cash')
            ->orderByDesc('p.id')->limit(220)->get(['p.student_fee_id', 'p.decided_at', 'p.created_at', 's.faculty_id']);
        $rows = [];
        $seen = [];
        foreach ($pays as $p) {
            if (isset($seen[$p->student_fee_id])) {
                continue;
            }
            $seen[$p->student_fee_id] = 1;
            $pool = $finByFac[(int) $p->faculty_id] ?? ($finByFac[0] ?? null);
            if (!$pool) {
                continue;
            }
            $rows[] = ['university_id' => $this->uniId, 'duty' => 'payment_confirm', 'subject_type' => 'student_fee', 'subject_id' => (int) $p->student_fee_id,
                'user_id' => DemoKit::pick($pool), 'created_at' => $p->decided_at ?: $p->created_at];
        }
        $n = DemoKit::insertMany('staff_duty_events', $rows);
        $this->command?->line("  • أحداث فصل المهام: {$n}");
    }
}
