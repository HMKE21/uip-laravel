<?php

namespace App\Services;

use App\Repositories\UserRepository;
use App\Services\Identity\TokenRevocationService;
use App\Support\BilingualName;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * حسابات الموظفين — المنطق الكامل (المرحلة A).
 *
 * مين يقدر ينشئ/يدير مين (الـ "actor"):
 *   admin            → أي حساب (جامعة/كلية/أمن/منصة)، لازم university_id للجامعة والكلية.
 *   security_admin   → حسابات الأمن بس.
 *   university       → حسابات جامعته (مستوى الجامعة أو مستوى كلية من كلياتها).
 *   faculty          → حسابات كليته بس (مستوى الكلية).
 *   employee + staff.manage → داخل نطاقه هو بس (تفويض)، ومش أكتر من صلاحياته هو.
 *
 * قاعدة الصلاحيات (سقف الصلاحيات): محدش يدّي موظف صلاحية مش عنده هو/مش ضمن سقف دوره، لا من قالب الوظيفة
 * ولا من الاستثناءات. أي مخالفة بتترفض بوضوح (مفيش تقليص صامت).
 *
 * الصلاحيات الفعلية للموظف = صلاحيات وظيفته + الأساسيات − (استثناءات revoke) + (استثناءات grant)، وبتتحسب
 * في PermissionService::permissionsForUser() من jobPermissionSet() هنا. الحساب الموقوف = مفيش صلاحيات خالص.
 */
class StaffAccountService
{
    /**
     * صلاحيات كل موظف نشط (خدمات الحساب العادية) — بتتضاف لو موجودة في الكتالوج.
     * المساعد الذكي (ai.assistant_use) مش هنا عمدًا: مبقاش افتراضي، الجامعة/الكلية هي اللي بتديه لوظيفة أو لموظف بعينه
     * (من قالب الوظيفة أو من الاستثناءات grant).
     */
    public const BASE_PERMISSIONS = ['posts.use'];

    public const SCOPE_TYPES = ['university', 'faculty', 'security', 'platform'];
    public const STATUSES = ['active', 'suspended', 'inactive'];

    /** موديولات الصلاحيات الخاصة بالمنصة/الأمن: مش بتتمنح لموظف جامعة/كلية. */
    private const PLATFORM_MODULES = ['security', 'admin', 'system', 'roles', 'platform', 'tenants', 'tenancy'];
    /** صلاحيات على مستوى الجامعة بس (الكلية مش بتمنحها). */
    private const UNIVERSITY_ONLY = ['admission.manage', 'staff.oversight']; // الاطلاع الرقابي على الشات: الجامعة والأدمن بس (الكلية مش بتمنحه)

    public const MAX_IMPORT_ROWS = 200;

    public function __construct(
        private AuditLogService $audit,
        private UserRepository $users,
        private TokenRevocationService $revocation
    ) {
    }

    // ------------------------------------------------------------------ جاهزية الجداول

    public static function tablesReady(): bool
    {
        static $ready = null;
        return $ready ??= Schema::hasTable('staff_accounts') && Schema::hasTable('staff_job_templates');
    }

    // ------------------------------------------------------------------ الصلاحيات الفعلية (PermissionService بيستدعيها)

    /**
     * @return array{active:bool, slugs:string[]}|null  null = المستخدم مش موظف (PermissionService يكمّل عادي)
     */
    public static function jobPermissionSet(int $userId): ?array
    {
        if (!self::tablesReady()) {
            return null;
        }
        $acc = DB::table('staff_accounts')->where('user_id', $userId)->first(['id', 'status', 'job_template_id']);
        if (!$acc) {
            return null;
        }
        if ($acc->status !== 'active') {
            return ['active' => false, 'slugs' => []];
        }
        $slugs = $acc->job_template_id
            ? DB::table('staff_job_template_permissions as tp')->join('permissions as p', 'p.id', '=', 'tp.permission_id')
                ->join('staff_job_templates as t', 't.id', '=', 'tp.template_id')
                ->where('tp.template_id', $acc->job_template_id)->where('t.is_active', 1)->pluck('p.slug')->all()
            : [];
        $base = DB::table('permissions')->whereIn('slug', self::BASE_PERMISSIONS)->pluck('slug')->all();
        return ['active' => true, 'slugs' => array_values(array_unique(array_merge($slugs, $base)))];
    }

    // ------------------------------------------------------------------ النطاق (Scope) للموظف الحالي

    /**
     * نطاق بيانات الموظف: بتستخدمه أي صفحة شغل (كروت، شؤون طلبة…) بدل ما تكرر لوجيك الجامعة/الكلية.
     * facultyIds / departmentIds فاضيين = بدون تضييق (كل نطاقه).
     *
     * @return array{accountId:int, scopeType:string, universityId:?int, facultyId:?int, facultyIds:int[], departmentIds:int[], status:string}|null
     */
    public function scopeFor(int $userId): ?array
    {
        if (!self::tablesReady()) {
            return null;
        }
        $a = DB::table('staff_accounts')->where('user_id', $userId)->first();
        if (!$a) {
            return null;
        }
        $rows = DB::table('staff_account_scopes')->where('staff_account_id', $a->id)->get(['faculty_id', 'department_id']);
        $facultyIds = $a->scope_type === 'faculty' && $a->faculty_id ? [(int) $a->faculty_id] : [];
        $deptIds = [];
        foreach ($rows as $r) {
            if ($r->faculty_id && $a->scope_type !== 'faculty') {
                $facultyIds[] = (int) $r->faculty_id;
            }
            if ($r->department_id) {
                $deptIds[] = (int) $r->department_id;
            }
        }
        return [
            'accountId' => (int) $a->id, 'scopeType' => $a->scope_type,
            'universityId' => $a->university_id ? (int) $a->university_id : null,
            'facultyId' => $a->faculty_id ? (int) $a->faculty_id : null,
            'facultyIds' => array_values(array_unique($facultyIds)),
            'departmentIds' => array_values(array_unique($deptIds)),
            'status' => $a->status,
        ];
    }

    // ------------------------------------------------------------------ مين اللي بيعمل الإجراء

    /**
     * @return array{kind:string,userId:int,universityId:?int,facultyId:?int,facultyIds:int[],departmentIds:int[],scopeTypes:string[],accountId:?int}|null
     */
    public function actor(int $userId, string $role): ?array
    {
        $base = ['userId' => $userId, 'universityId' => null, 'facultyId' => null, 'facultyIds' => [], 'departmentIds' => [], 'accountId' => null];
        switch ($role) {
            case 'admin':
                return $base + ['kind' => 'admin', 'scopeTypes' => self::SCOPE_TYPES];
            case 'security_admin':
                return $base + ['kind' => 'security_admin', 'scopeTypes' => ['security']];
            case 'university':
                $uid = DB::table('universities')->where('user_id', $userId)->value('id');
                return $uid ? array_merge($base, ['kind' => 'university', 'universityId' => (int) $uid, 'scopeTypes' => ['university', 'faculty']]) : null;
            case 'faculty':
                $f = DB::table('faculties')->where('user_id', $userId)->first(['id', 'university_id']);
                return $f ? array_merge($base, ['kind' => 'faculty', 'universityId' => (int) $f->university_id, 'facultyId' => (int) $f->id, 'facultyIds' => [(int) $f->id], 'scopeTypes' => ['faculty']]) : null;
            case 'employee':
                $s = $this->scopeFor($userId);
                if (!$s || $s['status'] !== 'active') {
                    return null;
                }
                $types = ['university' => ['university', 'faculty'], 'faculty' => ['faculty'], 'security' => ['security'], 'platform' => []][$s['scopeType']] ?? [];
                return array_merge($base, [
                    'kind' => 'employee', 'universityId' => $s['universityId'], 'facultyId' => $s['facultyId'],
                    'facultyIds' => $s['facultyIds'], 'departmentIds' => $s['departmentIds'],
                    'scopeTypes' => $types, 'accountId' => $s['accountId'], 'ownScope' => $s['scopeType'],
                ]);
        }
        return null;
    }

    /** سقف الصلاحيات اللي الـ actor يقدر يمنحها. null = من غير سقف (أدمن). */
    public function ceilingFor(array $actor): ?array
    {
        $all = DB::table('permissions')->get(['slug', 'module']);
        switch ($actor['kind']) {
            case 'admin':
                return null;
            case 'security_admin':
                return $all->where('module', 'security')->pluck('slug')->all();
            case 'university':
                return $all->reject(fn ($p) => in_array($p->module, self::PLATFORM_MODULES, true))->pluck('slug')->all();
            case 'faculty':
                return $all->reject(fn ($p) => in_array($p->module, self::PLATFORM_MODULES, true) || in_array($p->slug, self::UNIVERSITY_ONLY, true))->pluck('slug')->all();
            case 'employee':
                return array_values(array_diff(app(PermissionService::class)->permissionsForUser($actor['userId']), self::BASE_PERMISSIONS));
        }
        return [];
    }

    /** الصلاحية مناسبة لنوع النطاق؟ (موظف جامعة/كلية ما ياخدش صلاحيات أمن والعكس). */
    public function scopeAllows(string $scopeType, string $module, string $slug): bool
    {
        $platformModule = in_array($module, self::PLATFORM_MODULES, true);
        return match ($scopeType) {
            'platform' => true,
            'security' => $module === 'security',
            'faculty'  => !$platformModule && !in_array($slug, self::UNIVERSITY_ONLY, true),
            default    => !$platformModule,
        };
    }

    // ------------------------------------------------------------------ كتالوج الصلاحيات والوظائف (للواجهة)

    /** الصلاحيات المتاحة للـ actor (متجمعة بالموديول) + الوظائف الظاهرة له. */
    public function catalog(array $actor, ?string $scopeType = null): array
    {
        $ceiling = $this->ceilingFor($actor);
        $perms = DB::table('permissions')->orderBy('module')->orderBy('slug')->get(['id', 'slug', 'module', 'description']);
        $out = [];
        foreach ($perms as $p) {
            if ($ceiling !== null && !in_array($p->slug, $ceiling, true)) {
                continue;
            }
            if ($scopeType && !$this->scopeAllows($scopeType, $p->module, $p->slug)) {
                continue;
            }
            $out[$p->module][] = ['slug' => $p->slug, 'description' => $p->description];
        }
        return [
            'permissions' => $out,
            'templates'   => $this->visibleTemplates($actor),
            'scope_types' => $actor['scopeTypes'],
            'actor'       => ['kind' => $actor['kind'], 'university_id' => $actor['universityId'], 'faculty_id' => $actor['facultyId']],
        ];
    }

    /** @return array<int, array<string,mixed>> */
    public function visibleTemplates(array $actor): array
    {
        $q = DB::table('staff_job_templates as t')->where('t.is_active', 1);
        if ($actor['kind'] !== 'admin') {
            $q->where(function ($w) use ($actor) {
                $w->whereNull('t.university_id');
                if ($actor['universityId']) {
                    $w->orWhere('t.university_id', $actor['universityId']);
                }
            });
        }
        $templates = $q->orderBy('t.is_system', 'desc')->orderBy('t.name_ar')->get();
        $perms = DB::table('staff_job_template_permissions as tp')->join('permissions as p', 'p.id', '=', 'tp.permission_id')
            ->whereIn('tp.template_id', $templates->pluck('id'))->get(['tp.template_id', 'p.slug'])->groupBy('template_id');
        $ceiling = $this->ceilingFor($actor);
        return $templates->map(function ($t) use ($perms, $ceiling) {
            $slugs = ($perms[$t->id] ?? collect())->pluck('slug')->all();
            return [
                'id' => (int) $t->id, 'slug' => $t->slug, 'name' => ['ar' => $t->name_ar, 'en' => $t->name_en],
                'description' => $t->description, 'is_system' => (bool) $t->is_system, 'university_id' => $t->university_id ? (int) $t->university_id : null,
                'permissions' => $slugs,
                'usable' => $ceiling === null || !array_diff($slugs, $ceiling),
            ];
        })->all();
    }

    // ------------------------------------------------------------------ خيارات النطاق (للواجهة)

    /**
     * الجامعات والكليات والأقسام اللي الـ actor يقدر يختار منها وهو بينشئ/يعدّل موظف:
     *   admin    → كل الجامعات؛ والكليات بتاعة university_id المبعوت (من غيره: فاضية).
     *   university / employee(جامعة) → كليات جامعته (والموظف المحدّد بكليات: كلياته بس).
     *   faculty / employee(كلية)     → كليته بس.
     *   security_admin → مفيش (نطاق الأمن مش بيتحدد بكلية).
     *
     * @return array{universities:array,faculties:array}
     */
    public function scopeOptions(array $actor, int $universityId = 0): array
    {
        $universities = [];
        if ($actor['kind'] === 'admin') {
            $universities = DB::table('universities')->orderBy('official_name_en')
                ->get(['id', 'official_name_ar', 'official_name_en'])
                ->map(fn ($u) => ['id' => (int) $u->id, 'name' => ['ar' => $u->official_name_ar, 'en' => $u->official_name_en]])->all();
            $uid = $universityId;
        } else {
            $uid = (int) ($actor['universityId'] ?? 0);
        }
        if ($uid < 1 || $actor['kind'] === 'security_admin') {
            return ['universities' => $universities, 'faculties' => []];
        }
        $q = DB::table('faculties')->where('university_id', $uid)->where('status', '!=', 'archived');
        if ($actor['facultyIds']) {
            $q->whereIn('id', $actor['facultyIds']);
        }
        $faculties = $q->orderBy('name_en')->get(['id', 'university_id', 'name_ar', 'name_en']);
        $depts = DB::table('departments')->whereIn('faculty_id', $faculties->pluck('id'))->where('status', '!=', 'inactive')
            ->orderBy('name_en')->get(['id', 'faculty_id', 'name_ar', 'name_en'])->groupBy('faculty_id');
        return [
            'universities' => $universities,
            'faculties' => $faculties->map(fn ($f) => [
                'id' => (int) $f->id, 'university_id' => (int) $f->university_id, 'name' => ['ar' => $f->name_ar, 'en' => $f->name_en],
                'departments' => ($depts[$f->id] ?? collect())->map(fn ($d) => ['id' => (int) $d->id, 'name' => ['ar' => $d->name_ar, 'en' => $d->name_en]])->values()->all(),
            ])->all(),
        ];
    }

    // ------------------------------------------------------------------ الإنشاء

    /**
     * @param array<string,mixed> $in name_ar, name_en, email, phone?, scope_type, university_id? (أدمن), faculty_id?, job_template_id?,
     *   job_title_ar?, job_title_en?, employee_number?, scope_faculty_ids?, scope_department_ids?, notes?, password?, grant?, revoke?
     * @return array{success:bool,message:string,code?:int,errors?:array,data?:array}
     */
    public function create(array $actor, array $in, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        $v = $this->validate($actor, $in, null, $locale);
        if (!$v['success']) {
            return $v;
        }
        $d = $v['data'];

        $names = BilingualName::resolve($in['name_ar'] ?? null, $in['name_en'] ?? null, $locale);
        if (!$names['ok']) {
            return $this->fail($ar ? 'راجع اسم الموظف.' : 'Check the employee name.', 422, $names['errors']);
        }
        $email = mb_strtolower(trim((string) ($in['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->fail($ar ? 'البريد الإلكتروني غير صالح.' : 'Invalid e-mail.', 422, ['email' => 'invalid']);
        }
        if (DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            return $this->fail($ar ? 'هذا البريد الإلكتروني مستخدم بالفعل.' : 'This e-mail is already used.', 422, ['email' => 'taken']);
        }

        $password = trim((string) ($in['password'] ?? ''));
        if ($password !== '') {
            $viol = app(PasswordPolicyService::class)->violations($password);
            if ($viol) {
                return $this->fail(implode(' ', $viol), 422, ['password' => 'weak']);
            }
        } else {
            $password = $this->generatePassword();
        }

        try {
            $result = DB::transaction(function () use ($actor, $d, $names, $email, $password, $in) {
                $user = $this->users->createBareWithRole([
                    'full_name' => $names['full_name'], 'name_ar' => $names['name_ar'], 'name_en' => $names['name_en'],
                    'email' => $email, 'phone' => $this->nullable($in['phone'] ?? null, 30),
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'status' => 'active', 'email_verified_at' => now(),
                ], 'employee');
                DB::table('users')->where('id', $user->id)->update(['must_change_password' => 1]);

                $accountId = DB::table('staff_accounts')->insertGetId([
                    'user_id' => $user->id, 'scope_type' => $d['scope_type'], 'university_id' => $d['university_id'], 'faculty_id' => $d['faculty_id'],
                    'job_template_id' => $d['job_template_id'], 'job_title_ar' => $d['job_title_ar'], 'job_title_en' => $d['job_title_en'],
                    'employee_number' => $d['employee_number'], 'notes' => $d['notes'], 'status' => 'active',
                    'created_by' => $actor['userId'], 'updated_by' => $actor['userId'], 'password_issued_at' => now(),
                ]);
                $this->syncScopes($accountId, $d);
                $this->syncOverrides((int) $user->id, $d['grant'], $d['revoke'], $actor['userId']);
                return ['user_id' => (int) $user->id, 'account_id' => $accountId];
            });
        } catch (\Throwable $e) {
            report($e);
            return $this->fail($ar ? 'تعذّر إنشاء الحساب.' : 'Could not create the account.', 500);
        }

        $this->audit->record($actor['userId'], 'staff.account_create', 'StaffAccount', $result['account_id'], null, [
            'user_id' => $result['user_id'], 'email' => $email, 'scope_type' => $d['scope_type'], 'university_id' => $d['university_id'],
            'faculty_id' => $d['faculty_id'], 'job_template_id' => $d['job_template_id'], 'grant' => $d['grant'], 'revoke' => $d['revoke'],
            'password_source' => trim((string) ($in['password'] ?? '')) !== '' ? 'custom' : 'generated',
        ], $ip);

        return ['success' => true, 'message' => $ar ? 'تم إنشاء حساب الموظف. كلمة المرور مؤقتة — يجب تغييرها عند أول دخول.' : 'Employee account created. Temporary password — must be changed at first sign-in.',
            'data' => ['account' => $this->show($actor, $result['account_id'])['data'] ?? null, 'password' => $password]];
    }

    // ------------------------------------------------------------------ التعديل

    public function update(array $actor, int $accountId, array $in, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        $acc = $this->managed($actor, $accountId, $locale);
        if (is_array($acc)) {
            return $acc;
        }
        $row = $acc;

        // الحقول اللي مش مبعوتة بتفضل زي ما هي.
        $merged = array_merge([
            'scope_type' => $row->scope_type, 'faculty_id' => $row->faculty_id, 'university_id' => $row->university_id,
            'job_template_id' => $row->job_template_id, 'job_title_ar' => $row->job_title_ar, 'job_title_en' => $row->job_title_en,
            'employee_number' => $row->employee_number, 'notes' => $row->notes,
        ], array_intersect_key($in, array_flip([
            'scope_type', 'faculty_id', 'university_id', 'job_template_id', 'job_title_ar', 'job_title_en', 'employee_number', 'notes',
            'scope_faculty_ids', 'scope_department_ids', 'grant', 'revoke',
        ])));
        // أي حقل نطاق/استثناءات مش مبعوت بيفضل زي ما هو (مش بيتمسح).
        if (!array_key_exists('scope_faculty_ids', $merged) || !array_key_exists('scope_department_ids', $merged)) {
            $cur = $this->scopeFor((int) $row->user_id);
            $merged += [
                'scope_faculty_ids' => $cur && $row->scope_type !== 'faculty' ? $cur['facultyIds'] : [],
                'scope_department_ids' => $cur['departmentIds'] ?? [],
            ];
        }
        if (!array_key_exists('grant', $merged) || !array_key_exists('revoke', $merged)) {
            $merged += $this->overrides((int) $row->user_id);
        }
        // لو غيّر نوع النطاق مفيش تغيير للجامعة بدون أدمن.
        if ($actor['kind'] !== 'admin') {
            $merged['university_id'] = $row->university_id;
        }

        $v = $this->validate($actor, $merged, $row, $locale);
        if (!$v['success']) {
            return $v;
        }
        $d = $v['data'];

        $nameUpdate = [];
        if (array_key_exists('name_ar', $in) || array_key_exists('name_en', $in)) {
            $u = DB::table('users')->where('id', $row->user_id)->first(['name_ar', 'name_en']);
            $names = BilingualName::resolve($in['name_ar'] ?? $u->name_ar, $in['name_en'] ?? $u->name_en, $locale);
            if (!$names['ok']) {
                return $this->fail($ar ? 'راجع اسم الموظف.' : 'Check the employee name.', 422, $names['errors']);
            }
            $nameUpdate = BilingualName::columns($names);
        }
        if (array_key_exists('phone', $in)) {
            $nameUpdate['phone'] = $this->nullable($in['phone'], 30);
        }

        $before = ['scope_type' => $row->scope_type, 'faculty_id' => $row->faculty_id, 'job_template_id' => $row->job_template_id, 'job_title_ar' => $row->job_title_ar, 'job_title_en' => $row->job_title_en, 'employee_number' => $row->employee_number];

        DB::transaction(function () use ($actor, $row, $d, $nameUpdate) {
            DB::table('staff_accounts')->where('id', $row->id)->update([
                'scope_type' => $d['scope_type'], 'university_id' => $d['university_id'], 'faculty_id' => $d['faculty_id'],
                'job_template_id' => $d['job_template_id'], 'job_title_ar' => $d['job_title_ar'], 'job_title_en' => $d['job_title_en'],
                'employee_number' => $d['employee_number'], 'notes' => $d['notes'], 'updated_by' => $actor['userId'],
            ]);
            if ($nameUpdate) {
                DB::table('users')->where('id', $row->user_id)->update($nameUpdate);
            }
            $this->syncScopes((int) $row->id, $d);
            $this->syncOverrides((int) $row->user_id, $d['grant'], $d['revoke'], $actor['userId']);
        });

        $this->audit->record($actor['userId'], 'staff.account_update', 'StaffAccount', (int) $row->id, $before, [
            'scope_type' => $d['scope_type'], 'faculty_id' => $d['faculty_id'], 'job_template_id' => $d['job_template_id'], 'job_title_ar' => $d['job_title_ar'],
            'job_title_en' => $d['job_title_en'], 'employee_number' => $d['employee_number'], 'grant' => $d['grant'], 'revoke' => $d['revoke'],
        ], $ip);

        return ['success' => true, 'message' => $ar ? 'تم حفظ التعديلات.' : 'Changes saved.', 'data' => $this->show($actor, (int) $row->id)['data'] ?? null];
    }

    // ------------------------------------------------------------------ الحالة وإعادة الباسورد

    public function setStatus(array $actor, int $accountId, string $status, ?string $reason, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        if (!in_array($status, self::STATUSES, true)) {
            return $this->fail($ar ? 'حالة غير صالحة.' : 'Invalid status.', 422);
        }
        $row = $this->managed($actor, $accountId, $locale);
        if (is_array($row)) {
            return $row;
        }
        if ((int) $row->user_id === $actor['userId']) {
            return $this->fail($ar ? 'لا يمكنك تغيير حالة حسابك بنفسك.' : 'You cannot change your own account status.', 403);
        }
        $reason = $this->nullable($reason, 255);
        $active = $status === 'active';
        DB::table('staff_accounts')->where('id', $row->id)->update([
            'status' => $status, 'updated_by' => $actor['userId'],
            'suspended_at' => $active ? null : now(), 'suspended_by' => $active ? null : $actor['userId'], 'suspend_reason' => $active ? null : $reason,
        ]);
        DB::table('users')->where('id', $row->user_id)->update(['status' => $active ? 'active' : 'suspended']);
        if (!$active) {
            // أي جلسة شغالة للموظف بتتقفل فورًا.
            try {
                $this->revocation->revokeAll((int) $row->user_id, 'staff_' . $status, $actor['userId']);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $this->audit->record($actor['userId'], 'staff.account_status', 'StaffAccount', (int) $row->id, ['status' => $row->status], ['status' => $status, 'reason' => $reason], $ip);
        return ['success' => true, 'message' => $active ? ($ar ? 'تم تفعيل الحساب.' : 'Account activated.') : ($ar ? 'تم إيقاف الحساب وإنهاء جلساته.' : 'Account disabled and its sessions ended.'), 'data' => ['status' => $status]];
    }

    public function resetPassword(array $actor, int $accountId, ?string $custom, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        $row = $this->managed($actor, $accountId, $locale);
        if (is_array($row)) {
            return $row;
        }
        if ((int) $row->user_id === $actor['userId']) {
            return $this->fail($ar ? 'غيّر باسوردك من إعدادات حسابك.' : 'Change your own password from your account settings.', 403);
        }
        $password = trim((string) $custom);
        if ($password !== '') {
            $viol = app(PasswordPolicyService::class)->violations($password);
            if ($viol) {
                return $this->fail(implode(' ', $viol), 422, ['password' => 'weak']);
            }
        } else {
            $password = $this->generatePassword();
        }
        DB::table('users')->where('id', $row->user_id)->update([
            'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 1,
            'failed_login_attempts' => 0, 'locked_until' => null, 'lock_permanent' => 0,
        ]);
        DB::table('staff_accounts')->where('id', $row->id)->update(['password_issued_at' => now(), 'updated_by' => $actor['userId']]);
        try {
            $this->revocation->revokeAll((int) $row->user_id, 'staff_password_reset', $actor['userId']);
        } catch (\Throwable $e) {
            report($e);
        }
        $this->audit->record($actor['userId'], 'staff.password_reset', 'StaffAccount', (int) $row->id, null, ['password_source' => $custom ? 'custom' : 'generated'], $ip);
        return ['success' => true, 'message' => $ar ? 'تم تعيين باسورد مؤقت جديد وإنهاء كل جلسات الموظف.' : 'A new temporary password was set and all sessions ended.', 'data' => ['password' => $password]];
    }

    // ------------------------------------------------------------------ القوائم والتفاصيل

    /** @param array<string,mixed> $f q, scope_type, faculty_id, job_template_id, status, university_id (أدمن) */
    public function list(array $actor, array $f, int $page = 1, int $perPage = 25): array
    {
        $q = $this->baseQuery($actor);
        if ($f['status'] ?? null) {
            $q->where('sa.status', (string) $f['status']);
        }
        if ($f['scope_type'] ?? null) {
            $q->where('sa.scope_type', (string) $f['scope_type']);
        }
        if (!empty($f['faculty_id'])) {
            $q->where('sa.faculty_id', (int) $f['faculty_id']);
        }
        if (!empty($f['job_template_id'])) {
            $q->where('sa.job_template_id', (int) $f['job_template_id']);
        }
        if (!empty($f['university_id']) && $actor['kind'] === 'admin') {
            $q->where('sa.university_id', (int) $f['university_id']);
        }
        if ($term = trim((string) ($f['q'] ?? ''))) {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
            $q->where(function ($w) use ($like) {
                $w->where('u.full_name', 'like', $like)->orWhere('u.name_ar', 'like', $like)->orWhere('u.name_en', 'like', $like)
                    ->orWhere('u.email', 'like', $like)->orWhere('sa.employee_number', 'like', $like);
            });
        }
        $total = (clone $q)->count();
        $perPage = max(5, min(100, $perPage));
        $rows = $q->orderByDesc('sa.id')->forPage(max(1, $page), $perPage)->get($this->listColumns());
        return ['rows' => $rows->map(fn ($r) => $this->present($r))->all(), 'meta' => ['total' => $total, 'page' => max(1, $page), 'per_page' => $perPage]];
    }

    public function show(array $actor, int $accountId): array
    {
        $r = $this->baseQuery($actor)->where('sa.id', $accountId)->first($this->listColumns());
        if (!$r) {
            return $this->fail('Not found.', 404);
        }
        $data = $this->present($r);
        $scope = $this->scopeFor((int) $r->user_id);
        $ov = $this->overrides((int) $r->user_id);
        $data['scope'] = ['faculty_ids' => $scope['facultyIds'] ?? [], 'department_ids' => $scope['departmentIds'] ?? []];
        $data['overrides'] = $ov;
        $data['effective_permissions'] = array_values(array_diff(app(PermissionService::class)->permissionsForUser((int) $r->user_id), []));
        return ['success' => true, 'message' => 'OK', 'data' => $data];
    }

    /** حسابي أنا كموظف: نطاقي + وظيفتي + صلاحياتي (بتتبني عليه قايمة البورتال). */
    public function profile(int $userId, string $locale = 'ar'): ?array
    {
        $r = DB::table('staff_accounts as sa')->join('users as u', 'u.id', '=', 'sa.user_id')
            ->leftJoin('staff_job_templates as t', 't.id', '=', 'sa.job_template_id')
            ->leftJoin('faculties as fa', 'fa.id', '=', 'sa.faculty_id')
            ->leftJoin('universities as un', 'un.id', '=', 'sa.university_id')
            ->where('sa.user_id', $userId)
            ->first(['sa.*', 'u.full_name', 'u.name_ar', 'u.name_en', 'u.email', 'u.must_change_password', 't.name_ar as tpl_ar', 't.name_en as tpl_en',
                'fa.name_ar as fac_ar', 'fa.name_en as fac_en', 'un.official_name_ar as uni_ar', 'un.official_name_en as uni_en']);
        if (!$r) {
            return null;
        }
        $scope = $this->scopeFor($userId);
        $perms = app(PermissionService::class)->permissionsForUser($userId);
        $modules = DB::table('permissions')->whereIn('slug', $perms)->pluck('module', 'slug');
        return [
            'account_id' => (int) $r->id, 'status' => $r->status, 'scope_type' => $r->scope_type,
            'must_change_password' => (bool) $r->must_change_password,
            'name' => ['ar' => $r->name_ar, 'en' => $r->name_en, 'full' => $r->full_name], 'email' => $r->email,
            'job' => ['ar' => $r->job_title_ar ?: $r->tpl_ar, 'en' => $r->job_title_en ?: $r->tpl_en, 'template_id' => $r->job_template_id ? (int) $r->job_template_id : null],
            'university' => $r->university_id ? ['id' => (int) $r->university_id, 'ar' => $r->uni_ar, 'en' => $r->uni_en] : null,
            'faculty' => $r->faculty_id ? ['id' => (int) $r->faculty_id, 'ar' => $r->fac_ar, 'en' => $r->fac_en] : null,
            'scope' => ['faculty_ids' => $scope['facultyIds'] ?? [], 'department_ids' => $scope['departmentIds'] ?? []],
            'permissions' => array_values($perms),
            'modules' => array_values(array_unique($modules->values()->all())),
        ];
    }

    /** تغيير الباسورد بواسطة الموظف نفسه (بيفك must_change_password). */
    public function changeOwnPassword(int $userId, string $current, string $new, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        $user = DB::table('users')->where('id', $userId)->first(['password_hash']);
        if (!$user || !password_verify($current, $user->password_hash)) {
            return $this->fail($ar ? 'كلمة المرور الحالية غير صحيحة.' : 'The current password is wrong.', 422, ['current_password' => 'wrong']);
        }
        if (hash_equals($current, $new)) {
            return $this->fail($ar ? 'يجب أن تختلف كلمة المرور الجديدة عن الحالية.' : 'The new password must differ from the current one.', 422, ['password' => 'same']);
        }
        $policy = app(PasswordPolicyService::class);
        $viol = $policy->violations($new);
        if ($viol) {
            return $this->fail(implode(' ', $viol), 422, ['password' => 'weak']);
        }
        try {
            $policy->assertNotReused($userId, $new);
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage(), 422, ['password' => 'reused']);
        }
        $hash = password_hash($new, PASSWORD_DEFAULT);
        DB::table('users')->where('id', $userId)->update(['password_hash' => $hash]);
        $policy->recordPasswordChange($userId, $hash);
        $this->audit->record($userId, 'staff.password_changed_self', 'User', $userId, null, null, $ip);
        return ['success' => true, 'message' => $ar ? 'تم تغيير الباسورد.' : 'Password changed.'];
    }

    // ------------------------------------------------------------------ الاستيراد الجماعي

    /**
     * @param array<int, array<string,mixed>> $rows كل صف نفس حقول create()
     * @param array<string,mixed> $defaults قيم مشتركة (scope_type, faculty_id, job_template_id…) تتطبق على الصفوف الناقصة
     * @return array{success:bool,message:string,data:array}
     */
    public function import(array $actor, array $rows, array $defaults, bool $dryRun, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        if (!$rows) {
            return $this->fail($ar ? 'مفيش صفوف للاستيراد.' : 'No rows to import.', 422);
        }
        if (count($rows) > self::MAX_IMPORT_ROWS) {
            return $this->fail($ar ? 'الحد الأقصى ' . self::MAX_IMPORT_ROWS . ' موظف في المرة.' : 'At most ' . self::MAX_IMPORT_ROWS . ' employees per import.', 422);
        }
        $seen = [];
        $results = [];
        $ok = 0;
        foreach (array_values($rows) as $i => $row) {
            $row = array_merge($defaults, array_filter((array) $row, fn ($v) => $v !== null && $v !== ''));
            $email = mb_strtolower(trim((string) ($row['email'] ?? '')));
            if ($email !== '' && isset($seen[$email])) {
                $results[] = ['row' => $i + 1, 'email' => $email, 'ok' => false, 'message' => $ar ? 'بريد إلكتروني مكرر في الملف.' : 'Duplicate e-mail in the file.'];
                continue;
            }
            $seen[$email] = true;
            if ($dryRun) {
                $v = $this->validate($actor, $row, null, $locale);
                $err = !$v['success'] ? $v['message'] : $this->preflightRow($row, $email, $locale);
                $results[] = ['row' => $i + 1, 'email' => $email, 'ok' => $err === null, 'message' => $err ?? 'OK'];
                $ok += $err === null ? 1 : 0;
                continue;
            }
            $res = $this->create($actor, $row, $locale, $ip);
            $results[] = ['row' => $i + 1, 'email' => $email, 'ok' => $res['success'], 'message' => $res['message'], 'password' => $res['data']['password'] ?? null];
            $ok += $res['success'] ? 1 : 0;
        }
        return ['success' => true, 'message' => $dryRun ? ($ar ? 'فحص بدون حفظ.' : 'Dry run — nothing saved.') : ($ar ? "تم إنشاء $ok من " . count($rows) . ' حساب.' : "$ok of " . count($rows) . ' accounts created.'),
            'data' => ['dry_run' => $dryRun, 'created' => $dryRun ? 0 : $ok, 'valid' => $ok, 'total' => count($rows), 'results' => $results]];
    }

    private function preflightRow(array $row, string $email, string $locale): ?string
    {
        $ar = $locale === 'ar';
        $names = BilingualName::resolve($row['name_ar'] ?? null, $row['name_en'] ?? null, $locale);
        if (!$names['ok']) {
            return implode(' ', $names['errors']);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $ar ? 'البريد الإلكتروني غير صالح.' : 'Invalid e-mail.';
        }
        if (DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            return $ar ? 'البريد الإلكتروني مستخدم بالفعل.' : 'E-mail already used.';
        }
        return null;
    }

    // ------------------------------------------------------------------ التحقق (مشترك بين الإنشاء والتعديل)

    /**
     * @param object|null $existing صف staff_accounts الحالي في التعديل
     * @return array{success:bool,message:string,code?:int,errors?:array,data?:array}
     */
    private function validate(array $actor, array $in, ?object $existing, string $locale): array
    {
        $ar = $locale === 'ar';
        $scopeType = (string) ($in['scope_type'] ?? '');
        if ($scopeType === '') {
            // إنشاء مبسّط: لو النطاق مش مبعوت ناخد مستوى اللي بينشئ (كلية → كليته، جامعة → الجامعة، أمن → أمن، موظف مفوَّض → نطاقه).
            $scopeType = match ($actor['kind']) {
                'faculty' => 'faculty',
                'university' => !empty($in['faculty_id']) ? 'faculty' : 'university',
                'security_admin' => 'security',
                'employee' => (string) ($actor['ownScope'] ?? ''),
                default => (!empty($in['faculty_id']) ? 'faculty' : (!empty($in['university_id']) ? 'university' : '')),
            };
        }
        if (!in_array($scopeType, self::SCOPE_TYPES, true) || !in_array($scopeType, $actor['scopeTypes'], true)) {
            return $this->fail($ar ? 'نوع النطاق غير مسموح لك.' : 'This scope type is not allowed for you.', 403, ['scope_type' => 'forbidden']);
        }

        // الجامعة / الكلية.
        $universityId = null;
        $facultyId = null;
        if (in_array($scopeType, ['university', 'faculty'], true)) {
            $universityId = $actor['kind'] === 'admin' ? (int) ($in['university_id'] ?? 0) : (int) $actor['universityId'];
            if ($universityId < 1 || !DB::table('universities')->where('id', $universityId)->exists()) {
                return $this->fail($ar ? 'اختر الجامعة.' : 'Select the university.', 422, ['university_id' => 'required']);
            }
        }
        if ($scopeType === 'faculty') {
            $facultyId = $actor['kind'] === 'faculty' ? (int) $actor['facultyId'] : (int) ($in['faculty_id'] ?? 0);
            $okFaculty = $facultyId > 0 && DB::table('faculties')->where('id', $facultyId)->where('university_id', $universityId)->exists();
            if (!$okFaculty) {
                return $this->fail($ar ? 'اختر كلية تابعة للجامعة.' : 'Select a faculty of the university.', 422, ['faculty_id' => 'invalid']);
            }
        }
        // موظف مفوَّض ليه كليات محددة: ميتعداهاش.
        if ($actor['kind'] === 'employee' && $actor['facultyIds'] && $scopeType === 'faculty' && !in_array($facultyId, $actor['facultyIds'], true)) {
            return $this->fail($ar ? 'هذه الكلية خارج نطاقك.' : 'This faculty is outside your scope.', 403, ['faculty_id' => 'forbidden']);
        }
        if ($actor['kind'] === 'employee' && $actor['facultyIds'] && $scopeType === 'university') {
            return $this->fail($ar ? 'نطاقك محدود بكليات، ولا يمكنك إنشاء موظف على مستوى الجامعة.' : 'Your scope is limited to faculties; you cannot create university-level staff.', 403);
        }

        // تضييق النطاق.
        $scopeFaculties = array_values(array_unique(array_map('intval', (array) ($in['scope_faculty_ids'] ?? []))));
        $scopeDepts = array_values(array_unique(array_map('intval', (array) ($in['scope_department_ids'] ?? []))));
        if ($scopeType === 'university' && $scopeFaculties) {
            $valid = DB::table('faculties')->where('university_id', $universityId)->whereIn('id', $scopeFaculties)->count();
            if ($valid !== count($scopeFaculties)) {
                return $this->fail($ar ? 'توجد كلية غير تابعة للجامعة.' : 'A selected faculty is not in the university.', 422, ['scope_faculty_ids' => 'invalid']);
            }
        } else {
            $scopeFaculties = [];
        }
        if ($scopeDepts) {
            $deptQ = DB::table('departments as d')->join('faculties as f', 'f.id', '=', 'd.faculty_id')->whereIn('d.id', $scopeDepts);
            $scopeType === 'faculty' ? $deptQ->where('d.faculty_id', $facultyId) : $deptQ->where('f.university_id', $universityId);
            if ($scopeType === 'security' || $scopeType === 'platform' || $deptQ->count() !== count($scopeDepts)) {
                return $this->fail($ar ? 'في قسم خارج نطاق الموظف.' : 'A selected department is outside the employee scope.', 422, ['scope_department_ids' => 'invalid']);
            }
        }

        // رقم الموظف.
        $number = $this->nullable($in['employee_number'] ?? null, 50);
        if ($number !== null && $universityId) {
            $dup = DB::table('staff_accounts')->where('university_id', $universityId)->where('employee_number', $number)
                ->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))->exists();
            if ($dup) {
                return $this->fail($ar ? 'الرقم الوظيفي مستخدم بالفعل.' : 'This employee number is already used.', 422, ['employee_number' => 'taken']);
            }
        }

        // الوظيفة (قالب الصلاحيات) + السقف.
        $ceiling = $this->ceilingFor($actor);
        $templateId = !empty($in['job_template_id']) ? (int) $in['job_template_id'] : null;
        $templatePerms = [];
        if ($templateId) {
            $tpl = DB::table('staff_job_templates')->where('id', $templateId)->where('is_active', 1)->first();
            $visible = $tpl && ($actor['kind'] === 'admin' || $tpl->university_id === null || (int) $tpl->university_id === (int) $actor['universityId']);
            if (!$visible) {
                return $this->fail($ar ? 'الوظيفة المختارة غير متاحة.' : 'The selected job is not available.', 422, ['job_template_id' => 'invalid']);
            }
            $templatePerms = DB::table('staff_job_template_permissions as tp')->join('permissions as p', 'p.id', '=', 'tp.permission_id')
                ->where('tp.template_id', $templateId)->get(['p.slug', 'p.module']);
            $bad = $templatePerms->filter(fn ($p) => !$this->scopeAllows($scopeType, $p->module, $p->slug)
                || ($ceiling !== null && !in_array($p->slug, $ceiling, true)))->pluck('slug')->all();
            if ($bad) {
                return $this->fail(($ar ? 'هذه الوظيفة تتضمن صلاحيات أعلى من صلاحياتك أو غير مناسبة للنطاق: ' : 'This job has permissions above your own or not valid for the scope: ') . implode(', ', $bad), 403, ['job_template_id' => 'exceeds_ceiling', 'permissions' => $bad]);
            }
        }

        // الاستثناءات: grant لازم ضمن السقف والنطاق، revoke لازم من صلاحيات الوظيفة الفعلية.
        $catalog = DB::table('permissions')->get(['slug', 'module'])->keyBy('slug');
        $grant = array_values(array_unique(array_map('strval', (array) ($in['grant'] ?? []))));
        $revoke = array_values(array_unique(array_map('strval', (array) ($in['revoke'] ?? []))));
        foreach ($grant as $g) {
            if (!isset($catalog[$g]) || !$this->scopeAllows($scopeType, $catalog[$g]->module, $g) || ($ceiling !== null && !in_array($g, $ceiling, true))) {
                return $this->fail(($ar ? 'لا يمكنك منح الصلاحية: ' : 'You cannot grant the permission: ') . $g, 403, ['grant' => $g]);
            }
        }
        foreach ($revoke as $r) {
            if (!isset($catalog[$r])) {
                return $this->fail(($ar ? 'صلاحية غير معروفة: ' : 'Unknown permission: ') . $r, 422, ['revoke' => $r]);
            }
        }
        $grant = array_values(array_diff($grant, $revoke));

        return ['success' => true, 'message' => 'OK', 'data' => [
            'scope_type' => $scopeType, 'university_id' => $universityId, 'faculty_id' => $facultyId, 'job_template_id' => $templateId,
            'job_title_ar' => $this->nullable($in['job_title_ar'] ?? null, 120), 'job_title_en' => $this->nullable($in['job_title_en'] ?? null, 120),
            'employee_number' => $number, 'notes' => $this->nullable($in['notes'] ?? null, 500),
            'scope_faculty_ids' => $scopeFaculties, 'scope_department_ids' => $scopeDepts, 'grant' => $grant, 'revoke' => $revoke,
        ]];
    }

    // ------------------------------------------------------------------ مساعدات داخلية

    /** صف الحساب لو الـ actor يقدر يديره، وإلا مصفوفة فشل. @return object|array */
    private function managed(array $actor, int $accountId, string $locale)
    {
        $ar = $locale === 'ar';
        $row = $this->baseQuery($actor)->where('sa.id', $accountId)->first(['sa.*']);
        if (!$row) {
            return $this->fail($ar ? 'الحساب غير موجود أو خارج نطاقك.' : 'Account not found or outside your scope.', 404);
        }
        return $row;
    }

    /** كل الاستعلامات بتبدأ من هنا: بتقيّد اللي الـ actor يشوفه/يديره. */
    private function baseQuery(array $actor)
    {
        $q = DB::table('staff_accounts as sa')->join('users as u', 'u.id', '=', 'sa.user_id')
            ->leftJoin('staff_job_templates as t', 't.id', '=', 'sa.job_template_id')
            ->leftJoin('faculties as fa', 'fa.id', '=', 'sa.faculty_id');
        switch ($actor['kind']) {
            case 'security_admin':
                $q->where('sa.scope_type', 'security');
                break;
            case 'university':
                $q->where('sa.university_id', $actor['universityId'])->whereIn('sa.scope_type', ['university', 'faculty']);
                break;
            case 'faculty':
                $q->where('sa.scope_type', 'faculty')->where('sa.faculty_id', $actor['facultyId']);
                break;
            case 'employee':
                $q->where('sa.user_id', '!=', $actor['userId'])->whereIn('sa.scope_type', $actor['scopeTypes'] ?: ['none']);
                if ($actor['universityId']) {
                    $q->where('sa.university_id', $actor['universityId']);
                }
                if ($actor['facultyIds']) {
                    $q->whereIn('sa.faculty_id', $actor['facultyIds']);
                }
                break;
        }
        return $q;
    }

    private function listColumns(): array
    {
        return ['sa.id', 'sa.user_id', 'sa.scope_type', 'sa.university_id', 'sa.faculty_id', 'sa.job_template_id', 'sa.job_title_ar', 'sa.job_title_en',
            'sa.employee_number', 'sa.status', 'sa.notes', 'sa.created_by', 'sa.suspended_at', 'sa.suspend_reason', 'sa.last_activity_at', 'sa.created_at',
            'u.full_name', 'u.name_ar', 'u.name_en', 'u.email', 'u.phone', 'u.last_login_at', 'u.must_change_password',
            't.name_ar as tpl_ar', 't.name_en as tpl_en', 'fa.name_ar as fac_ar', 'fa.name_en as fac_en'];
    }

    private function present(object $r): array
    {
        return [
            'id' => (int) $r->id, 'user_id' => (int) $r->user_id, 'status' => $r->status, 'scope_type' => $r->scope_type,
            'name' => ['ar' => $r->name_ar, 'en' => $r->name_en, 'full' => $r->full_name], 'email' => $r->email, 'phone' => $r->phone,
            'employee_number' => $r->employee_number, 'notes' => $r->notes,
            'job' => ['template_id' => $r->job_template_id ? (int) $r->job_template_id : null, 'title' => ['ar' => $r->job_title_ar ?: $r->tpl_ar, 'en' => $r->job_title_en ?: $r->tpl_en],
                'custom_title' => ['ar' => $r->job_title_ar, 'en' => $r->job_title_en]],
            'university_id' => $r->university_id ? (int) $r->university_id : null,
            'faculty' => $r->faculty_id ? ['id' => (int) $r->faculty_id, 'ar' => $r->fac_ar, 'en' => $r->fac_en] : null,
            'must_change_password' => (bool) $r->must_change_password,
            'last_login_at' => $r->last_login_at, 'last_activity_at' => $r->last_activity_at,
            'suspended_at' => $r->suspended_at, 'suspend_reason' => $r->suspend_reason,
            'created_by' => $r->created_by ? (int) $r->created_by : null, 'created_at' => $r->created_at,
        ];
    }

    private function syncScopes(int $accountId, array $d): void
    {
        DB::table('staff_account_scopes')->where('staff_account_id', $accountId)->delete();
        $rows = [];
        foreach ($d['scope_faculty_ids'] as $fid) {
            $rows[] = ['staff_account_id' => $accountId, 'faculty_id' => $fid, 'department_id' => null];
        }
        foreach ($d['scope_department_ids'] as $did) {
            $rows[] = ['staff_account_id' => $accountId, 'faculty_id' => null, 'department_id' => $did];
        }
        if ($rows) {
            DB::table('staff_account_scopes')->insert($rows);
        }
    }

    /** استثناءات الموظف الفردية (grant/revoke) فوق صلاحيات وظيفته. */
    private function syncOverrides(int $userId, array $grant, array $revoke, int $by): void
    {
        // الاستثناءات الدائمة بس: التفويضات المؤقتة (expires_at) بتتدار من شاشة التفويض ومبتتمسحش بتعديل الحساب.
        DB::table('user_permission_overrides')->where('user_id', $userId)->when(StaffDelegationService::ready(), fn ($q) => $q->whereNull('expires_at'))->delete();
        $ids = DB::table('permissions')->whereIn('slug', array_merge($grant, $revoke))->pluck('id', 'slug');
        $rows = [];
        foreach ($grant as $s) {
            if (isset($ids[$s])) {
                $rows[] = ['user_id' => $userId, 'permission_id' => $ids[$s], 'effect' => 'grant', 'granted_by' => $by];
            }
        }
        foreach ($revoke as $s) {
            if (isset($ids[$s])) {
                $rows[] = ['user_id' => $userId, 'permission_id' => $ids[$s], 'effect' => 'revoke', 'granted_by' => $by];
            }
        }
        if ($rows) {
            // استثناء دائم جديد بيحل محل أي تفويض مؤقت على نفس الصلاحية (الجدول فيه unique على user+permission).
            DB::table('user_permission_overrides')->where('user_id', $userId)->whereIn('permission_id', array_column($rows, 'permission_id'))->delete();
            DB::table('user_permission_overrides')->insert($rows);
        }
    }

    /** @return array{grant:string[],revoke:string[]} */
    private function overrides(int $userId): array
    {
        $rows = DB::table('user_permission_overrides as o')->join('permissions as p', 'p.id', '=', 'o.permission_id')->where('o.user_id', $userId)->when(StaffDelegationService::ready(), fn ($q) => $q->whereNull('o.expires_at'))->get(['p.slug', 'o.effect']);
        return ['grant' => $rows->where('effect', 'grant')->pluck('slug')->values()->all(), 'revoke' => $rows->where('effect', 'revoke')->pluck('slug')->values()->all()];
    }

    private function generatePassword(): string
    {
        $min = max(12, (int) (app(PasswordPolicyService::class)->getPolicy()['min_length'] ?? 12));
        $sets = ['ABCDEFGHJKMNPQRSTUVWXYZ', 'abcdefghjkmnpqrstuvwxyz', '23456789', '!@#$%'];
        $chars = [];
        foreach ($sets as $s) {
            $chars[] = $s[random_int(0, strlen($s) - 1)];
        }
        $all = implode('', $sets);
        while (count($chars) < $min) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        shuffle($chars);
        return implode('', $chars);
    }

    private function nullable($v, int $max): ?string
    {
        $v = trim((string) $v);
        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    private function fail(string $message, int $code = 400, array $errors = []): array
    {
        return ['success' => false, 'message' => $message, 'code' => $code, 'errors' => $errors];
    }

    /** آخر نشاط للموظف (بيتحدّث بحد أقصى مرة في الدقيقة). */
    public function touch(int $accountId): void
    {
        $key = 'staff:touch:' . $accountId;
        if (Cache::add($key, 1, 60)) {
            DB::table('staff_accounts')->where('id', $accountId)->update(['last_activity_at' => now()]);
        }
    }
}
