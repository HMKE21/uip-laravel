<?php

namespace App\Services;

use App\Services\Tenancy\TenantFeatures;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * سياسات خدمات الموظفين (المرحلة C — البند 6).
 *
 * القيود (blocked | read_only) بتتحط على جامعة / كلية / وظيفة / موظف. القيد الأشد من كل المستويات هو اللي بيسري (blocked > read_only).
 * التطبيق: UipAuthMiddleware بيسأل check() لكل ريكوست من role=employee، فالقيد بيسري فورًا على الجلسات المفتوحة.
 * تصنيف المسار → خدمة بيتم بنفس TenantFeatures::classify (مفيش قايمة مسارات تانية نصيانها).
 * read_only = أي ريكوست غير GET/HEAD/OPTIONS على الخدمة بيتقفل (يعني في الشات: يقرا ومايكتبش ولا يعلّم مقروء).
 */
class StaffServicePolicyService
{
    public const SERVICES = ['messaging', 'meetings', 'feed', 'drive', 'mail', 'forms', 'ai'];
    public const MODES = ['blocked', 'read_only'];
    private const RANK = ['read_only' => 1, 'blocked' => 2];
    private const SUBJECTS = ['university', 'faculty', 'job', 'account'];

    /**
     * مسارات مش مفتوحة للموظف غير بصلاحية صريحة (أول segment بعد api/v1 => الصلاحية).
     * المساعد الذكي وجهازي (الملفات والسطح) مش افتراضيين: الجهة اللي أنشأت الحساب هي اللي تفتحهم، أو توافق على طلب الموظف.
     * ده فحص من السيرفر؛ إخفاء الزرار في الواجهة لوحده مش كفاية.
     */
    public const PERMISSION_GATES = [
        'ai-assistant' => 'ai.assistant_use', 'ai-conversations' => 'ai.assistant_use',
        'desktop' => 'mypc.use', 'drive' => 'mypc.use', 'drive-share' => 'mypc.use', 'library-lock' => 'mypc.use',
        'terminal-token' => 'mypc.use', 'vscode-token' => 'mypc.use',
    ];

    public function __construct(private AuditLogService $audit)
    {
    }

    public static function tablesReady(): bool
    {
        static $ready = null;
        return $ready ??= Schema::hasTable('staff_service_policies') && StaffAccountService::tablesReady();
    }

    /** الخدمات اللي بتتقيّد + أسماءها (من نفس كتالوج ميزات المنصة). */
    public function catalog(): array
    {
        $cat = TenantFeatures::catalog();
        return array_map(fn ($k) => [
            'key' => $k,
            'label_ar' => $cat[$k]['label_ar'] ?? $k,
            'label_en' => $cat[$k]['label_en'] ?? $k,
        ], self::SERVICES);
    }

    // ------------------------------------------------------------------ السريان (لكل ريكوست)

    /**
     * القيود السارية على موظف: service => ['mode','source','reason'].
     * كاش 15 ثانية + رقم نسخة بيتغيّر مع أي تعديل، فالتعديل بيظهر فورًا.
     */
    public function effective(int $userId): array
    {
        if (!self::tablesReady()) {
            return [];
        }
        $ver = (int) Cache::get('ssp:ver', 1);
        return Cache::remember("ssp:u:{$ver}:{$userId}", 15, function () use ($userId) {
            $acc = DB::table('staff_accounts')->where('user_id', $userId)->first(['id', 'university_id', 'faculty_id', 'job_template_id', 'scope_type']);
            return $acc ? $this->resolve($acc) : [];
        });
    }

    private function resolve(object $acc): array
    {
        $subjects = [['account', (int) $acc->id]];
        if ($acc->job_template_id) {
            $subjects[] = ['job', (int) $acc->job_template_id];
        }
        if ($acc->scope_type === 'faculty' && $acc->faculty_id) {
            $subjects[] = ['faculty', (int) $acc->faculty_id];
        }
        if ($acc->university_id) {
            $subjects[] = ['university', (int) $acc->university_id];
        }
        $q = DB::table('staff_service_policies')->where(function ($w) use ($subjects) {
            foreach ($subjects as [$type, $id]) {
                $w->orWhere(fn ($x) => $x->where('subject_type', $type)->where('subject_id', $id));
            }
        });
        // سياسة الوظيفة بتخص جامعة واحدة (القالب ممكن يكون قالب نظام مشترك): بنقبلها لجامعة الموظف بس.
        $q->where(fn ($w) => $w->whereNull('university_id')->orWhere('university_id', $acc->university_id ?: 0));
        $out = [];
        foreach ($q->get() as $r) {
            $cur = $out[$r->service] ?? null;
            if (!$cur || self::RANK[$r->mode] > self::RANK[$cur['mode']]) {
                $out[$r->service] = ['mode' => $r->mode, 'source' => $r->subject_type, 'reason' => $r->reason];
            }
        }
        return $out;
    }

    /**
     * فحص ريكوست موظف. null = مسموح، غير كده مصفوفة الرد (code / service / mode / source / reason).
     */
    public function check(int $userId, string $path, string $method): ?array
    {
        if (!self::tablesReady()) {
            return null;
        }
        $p = TenantFeatures::normalizePath($path);
        if ($p !== null && ($need = self::PERMISSION_GATES[explode('/', trim($p, '/'))[0] ?? ''] ?? null)
            && !app(PermissionService::class)->userHasPermission($userId, $need)) {
            return [
                'code' => 'staff_permission_required', 'service' => TenantFeatures::classify($p) ?: $need, 'mode' => 'permission',
                'source' => 'permission', 'reason' => null, 'permission' => $need,
            ];
        }
        $service = $p === null ? null : TenantFeatures::classify($p);
        if (!$service || !in_array($service, self::SERVICES, true)) {
            return null;
        }
        $rule = $this->effective($userId)[$service] ?? null;
        if (!$rule) {
            return null;
        }
        if ($rule['mode'] === 'blocked') {
            return ['code' => 'staff_service_blocked', 'service' => $service, 'mode' => 'blocked', 'source' => $rule['source'], 'reason' => $rule['reason']];
        }
        if (!in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return ['code' => 'staff_service_read_only', 'service' => $service, 'mode' => 'read_only', 'source' => $rule['source'], 'reason' => $rule['reason']];
        }
        return null;
    }

    // ------------------------------------------------------------------ الإدارة

    /** الصفوف المخزّنة لموضوع واحد + القيود السارية (لو الموضوع موظف). */
    public function forSubject(array $actor, string $type, int $id, string $locale = 'ar'): array
    {
        $chk = $this->authorize($actor, $type, $id, $locale);
        if (isset($chk['success'])) {
            return $chk;
        }
        $rows = $this->scoped(DB::table('staff_service_policies')->where('subject_type', $type)->where('subject_id', $id), $chk['university_id'])->get()
            ->mapWithKeys(fn ($r) => [$r->service => ['mode' => $r->mode, 'reason' => $r->reason, 'updated_at' => (string) $r->updated_at]])->all();
        $data = ['subject_type' => $type, 'subject_id' => $id, 'services' => $this->catalog(), 'rules' => (object) $rows];
        if ($type === 'account') {
            $acc = DB::table('staff_accounts')->where('id', $id)->first(['id', 'university_id', 'faculty_id', 'job_template_id', 'scope_type']);
            $data['effective'] = (object) $this->resolve($acc);
        }
        return ['success' => true, 'data' => $data];
    }

    /** تعيين/إلغاء قيد: mode = blocked | read_only | allow (allow بيمسح القيد على المستوى ده بس). */
    public function setRule(array $actor, string $type, int $id, string $service, string $mode, ?string $reason, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        if (!in_array($service, self::SERVICES, true)) {
            return $this->fail($ar ? 'خدمة غير معروفة.' : 'Unknown service.', 422);
        }
        if (!in_array($mode, ['allow', 'blocked', 'read_only'], true)) {
            return $this->fail($ar ? 'نوع القيد غير صالح.' : 'Invalid mode.', 422);
        }
        $chk = $this->authorize($actor, $type, $id, $locale);
        if (isset($chk['success'])) {
            return $chk;
        }
        $universityId = $chk['university_id'];
        $reason = $reason !== null ? mb_substr(trim($reason), 0, 255) : null;
        $old = $this->scoped(DB::table('staff_service_policies')->where('subject_type', $type)->where('subject_id', $id)->where('service', $service), $universityId)->first();

        if ($mode === 'allow') {
            if ($old) {
                DB::table('staff_service_policies')->where('id', $old->id)->delete();
            }
        } else {
            $vals = ['university_id' => $universityId, 'mode' => $mode, 'reason' => $reason ?: null, 'updated_by' => $actor['userId']];
            if ($old) {
                DB::table('staff_service_policies')->where('id', $old->id)->update($vals);
            } else {
                DB::table('staff_service_policies')->insert($vals + ['subject_type' => $type, 'subject_id' => $id, 'service' => $service, 'created_by' => $actor['userId']]);
            }
        }
        Cache::forever('ssp:ver', (int) Cache::get('ssp:ver', 1) + 1);
        $this->audit->record($actor['userId'], 'staff.service_policy', 'StaffServicePolicy', $id,
            ['type' => $type, 'service' => $service, 'mode' => $old->mode ?? 'allow'], ['type' => $type, 'service' => $service, 'mode' => $mode, 'reason' => $reason], $ip);
        return ['success' => true, 'message' => $ar ? 'تم حفظ السياسة.' : 'Policy saved.', 'data' => null];
    }

    /** الخدمات اللي الموظف نفسه مقيّد فيها (للواجهة: تخفي القوايم المقفولة). */
    public function mine(int $userId): array
    {
        $have = app(PermissionService::class)->permissionsForUser($userId);
        // الصلاحيات الصريحة الناقصة (المساعد الذكي / جهازي): الواجهة تخفيهم وتعرض «اطلب الصلاحية».
        $missing = array_values(array_diff(array_unique(array_values(self::PERMISSION_GATES)), $have));
        return ['services' => $this->catalog(), 'restrictions' => (object) $this->effective($userId), 'missing_permissions' => $missing];
    }

    // ------------------------------------------------------------------ الصلاحية على الموضوع

    /**
     * مين يقدر يقيّد إيه:
     *  - أدمن: أي حاجة · جامعة: جامعتها (الجامعة نفسها، كلياتها، وظائف، موظفيها) · كلية: كليتها وموظفيها بس (مش الوظائف ولا الجامعة)
     *  - أمن (security_admin): موظفي الأمن بس · موظف مفوَّض (staff.manage): موظفين داخل نطاقه بس (مش نفسه).
     * @return array{university_id:?int}|array  مصفوفة فيها success=false عند الرفض
     */
    private function authorize(array $actor, string $type, int $id, string $locale): array
    {
        $ar = $locale === 'ar';
        $deny = fn () => $this->fail($ar ? 'هذا الموضوع ليس ضمن نطاقك.' : 'This target is outside your scope.', 404);
        if (!in_array($type, self::SUBJECTS, true) || $id < 1) {
            return $this->fail($ar ? 'نوع الموضوع غير صالح.' : 'Invalid target.', 422);
        }
        $kind = $actor['kind'];
        if (!in_array($kind, ['admin', 'security_admin', 'university', 'faculty', 'employee'], true)) {
            return $this->fail($ar ? 'حسابك غير مسموح له بتقييد الخدمات.' : 'Your account cannot restrict services.', 403);
        }

        if ($type === 'account') {
            $q = DB::table('staff_accounts as sa')->where('sa.id', $id);
            $this->restrictAccounts($q, $actor);
            $row = $q->first(['sa.id', 'sa.university_id', 'sa.user_id']);
            if (!$row) {
                return $deny();
            }
            if ((int) $row->user_id === (int) $actor['userId']) {
                return $this->fail($ar ? 'لا يمكنك تقييد خدمات حسابك بنفسك.' : 'You cannot restrict your own services.', 403);
            }
            return ['university_id' => $row->university_id ? (int) $row->university_id : null];
        }

        if ($type === 'university') {
            if (!in_array($kind, ['admin', 'university'], true) || ($kind === 'university' && (int) $actor['universityId'] !== $id)) {
                return $deny();
            }
            return DB::table('universities')->where('id', $id)->exists() ? ['university_id' => $id] : $deny();
        }

        if ($type === 'faculty') {
            $f = DB::table('faculties')->where('id', $id)->first(['id', 'university_id']);
            if (!$f) {
                return $deny();
            }
            $ok = match ($kind) {
                'admin' => true,
                'university' => (int) $f->university_id === (int) $actor['universityId'],
                'faculty' => (int) $actor['facultyId'] === $id,
                default => false,
            };
            return $ok ? ['university_id' => (int) $f->university_id] : $deny();
        }

        // job: الجامعة والأدمن بس. الوظيفة ممكن تكون قالب نظام مشترك، فالسياسة بتتسجّل بجامعة اللي حطّها.
        if (!in_array($kind, ['admin', 'university'], true)) {
            return $deny();
        }
        $t = DB::table('staff_job_templates')->where('id', $id)->first(['id', 'university_id']);
        if (!$t) {
            return $deny();
        }
        if ($kind === 'university') {
            if ($t->university_id && (int) $t->university_id !== (int) $actor['universityId']) {
                return $deny();
            }
            return ['university_id' => (int) $actor['universityId']];
        }
        return ['university_id' => $t->university_id ? (int) $t->university_id : null];
    }

    /** نفس قيود StaffAccountService::baseQuery على staff_accounts (alias = sa). بتستخدمها خدمة الداشبورد كمان. */
    public function restrictAccounts($q, array $actor): void
    {
        switch ($actor['kind']) {
            case 'admin':
                break;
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
                $q->whereIn('sa.scope_type', $actor['scopeTypes'] ?: ['none']);
                if ($actor['universityId']) {
                    $q->where('sa.university_id', $actor['universityId']);
                }
                if ($actor['facultyIds']) {
                    $q->whereIn('sa.faculty_id', $actor['facultyIds']);
                }
                break;
            default:
                $q->whereRaw('1 = 0'); // أي نوع مش معروف = ولا حاجة
        }
    }

    private function scoped($q, ?int $universityId)
    {
        return $universityId ? $q->where('university_id', $universityId) : $q->whereNull('university_id');
    }

    private function fail(string $message, int $code = 400): array
    {
        return ['success' => false, 'message' => $message, 'code' => $code, 'errors' => null];
    }
}
