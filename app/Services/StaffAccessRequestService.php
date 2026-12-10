<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * طلبات صلاحية الموظفين.
 *
 * الموظف بيضغط «اطلب الصلاحية» من جوّا الصفحة المقفولة → بيتسجل طلب. الجهة المسؤولة بتشوفه في صندوق الطلبات وبتوافق (دايم أو لمدة) أو ترفض بسبب.
 *  - kind=permission: الموافقة بتمنح الصلاحية كاستثناء grant للموظف (من غير ما تعدّل وظيفته).
 *  - kind=scope: الموظف مقيّد بقسم والصفحة محتاجة نطاق أوسع؛ الموافقة بتشيل تقييد الأقسام عن حسابه (يرجع على مستوى الكلية/الجامعة بتاعته).
 * قاعدة السقف زي باقي النظام: الموافق مينفعش يمنح صلاحية فوق صلاحياته هو. كل قرار بيتسجل في سجل التدقيق وبيوصل إشعار للموظف.
 */
class StaffAccessRequestService
{
    public const MAX_DAYS = 365;

    public function __construct(private StaffAccountService $accounts, private StaffServicePolicyService $policies, private AuditLogService $audit)
    {
    }

    public static function ready(): bool
    {
        static $ready = null;
        return $ready ??= Schema::hasTable('staff_access_requests') && StaffAccountService::tablesReady();
    }

    // ------------------------------------------------------------------ من ناحية الموظف

    public function create(int $userId, array $in, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        $acc = DB::table('staff_accounts')->where('user_id', $userId)->first();
        if (!$acc || $acc->status !== 'active') {
            return $this->fail($ar ? 'حسابك غير نشط.' : 'Your account is not active.', 403);
        }
        $kind = ($in['kind'] ?? 'permission') === 'scope' ? 'scope' : 'permission';
        $slug = $kind === 'permission' ? trim((string) ($in['permission'] ?? '')) : null;
        if ($kind === 'permission') {
            if ($slug === '' || !DB::table('permissions')->where('slug', $slug)->exists()) {
                return $this->fail($ar ? 'الصلاحية المطلوبة غير معروفة.' : 'Unknown permission.', 422, ['permission' => 'invalid']);
            }
            if (in_array($slug, app(PermissionService::class)->permissionsForUser($userId), true)) {
                return $this->fail($ar ? 'هذه الصلاحية مفتوحة لك بالفعل.' : 'You already have this permission.', 422);
            }
        } elseif (!DB::table('staff_account_scopes')->where('staff_account_id', $acc->id)->whereNotNull('department_id')->exists()) {
            return $this->fail($ar ? 'حسابك غير مقيّد بأقسام.' : 'Your account is not limited to departments.', 422);
        }
        $dup = DB::table('staff_access_requests')->where('staff_account_id', $acc->id)->where('status', 'pending')->where('kind', $kind)
            ->when($slug, fn ($q) => $q->where('permission_slug', $slug))->exists();
        if ($dup) {
            return $this->fail($ar ? 'عندك طلب معلّق لنفس الشيء. استنى الرد.' : 'You already have a pending request for this.', 409);
        }
        $reason = mb_substr(trim((string) ($in['reason'] ?? '')), 0, 500);
        $id = DB::table('staff_access_requests')->insertGetId([
            'staff_account_id' => $acc->id, 'user_id' => $userId, 'university_id' => $acc->university_id, 'kind' => $kind,
            'permission_slug' => $slug, 'page_path' => mb_substr((string) ($in['page_path'] ?? ''), 0, 190) ?: null,
            'page_label' => mb_substr((string) ($in['page_label'] ?? ''), 0, 120) ?: null, 'reason' => $reason ?: null, 'status' => 'pending',
        ]);
        $this->audit->record($userId, 'staff.access_request', 'StaffAccessRequest', $id, null, ['kind' => $kind, 'permission' => $slug, 'page' => $in['page_path'] ?? null], $ip);
        $this->notifyApprovers($acc, $ar ? 'طلب صلاحية جديد من موظف' : 'New staff access request', ($in['page_label'] ?? $slug ?? '') . ($reason ? ' — ' . $reason : ''));
        return ['success' => true, 'message' => $ar ? 'اتبعت طلبك. هتوصلك إشعار لما يتراجع.' : 'Request sent. You will be notified.', 'data' => ['id' => $id]];
    }

    public function mine(int $userId): array
    {
        if (!self::ready()) {
            return [];
        }
        return DB::table('staff_access_requests as r')->leftJoin('users as d', 'd.id', '=', 'r.decided_by')
            ->where('r.user_id', $userId)->orderByDesc('r.id')->limit(50)
            ->get(['r.id', 'r.kind', 'r.permission_slug', 'r.page_path', 'r.page_label', 'r.reason', 'r.status', 'r.decision_note', 'r.decided_at', 'r.grant_expires_at', 'r.created_at', 'd.full_name as decided_by_name'])
            ->map(fn ($r) => (array) $r)->all();
    }

    public function cancel(int $userId, int $id, string $locale = 'ar'): array
    {
        $n = DB::table('staff_access_requests')->where('id', $id)->where('user_id', $userId)->where('status', 'pending')->update(['status' => 'cancelled']);
        return $n ? ['success' => true, 'message' => $locale === 'ar' ? 'اتلغى الطلب.' : 'Request cancelled.', 'data' => null]
            : $this->fail($locale === 'ar' ? 'لا يوجد طلب معلّق بهذا الرقم.' : 'No pending request found.', 404);
    }

    // ------------------------------------------------------------------ من ناحية الجهة المسؤولة

    public function inbox(array $actor, array $f, int $page = 1, int $perPage = 25): array
    {
        $page = max(1, $page);
        $perPage = min(100, max(5, $perPage));
        $q = $this->baseQuery($actor);
        if (in_array($f['status'] ?? '', ['pending', 'approved', 'rejected', 'cancelled'], true)) {
            $q->where('r.status', $f['status']);
        }
        $total = (clone $q)->count();
        $rows = $q->orderByRaw("r.status = 'pending' desc")->orderByDesc('r.id')->forPage($page, $perPage)
            ->get(['r.id', 'r.staff_account_id', 'r.kind', 'r.permission_slug', 'r.page_path', 'r.page_label', 'r.reason', 'r.status', 'r.decision_note', 'r.decided_at', 'r.grant_expires_at', 'r.created_at',
                'u.full_name as staff_name', 'u.email as staff_email', 'sa.job_title_ar', 'sa.job_title_en', 'p.description as permission_description'])
            ->map(fn ($r) => (array) $r)->all();
        $pending = $this->baseQuery($actor)->where('r.status', 'pending')->count();
        return ['rows' => $rows, 'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage, 'pending' => $pending]];
    }

    /**
     * قرار على طلب. decision = approve | reject. للموافقة: days (فاضي = دايم، وإلا لحد MAX_DAYS يوم).
     */
    public function decide(array $actor, int $id, string $decision, ?string $note, ?int $days, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        if (!in_array($decision, ['approve', 'reject'], true)) {
            return $this->fail($ar ? 'قرار غير صالح.' : 'Invalid decision.', 422);
        }
        $req = $this->baseQuery($actor)->where('r.id', $id)->first(['r.*', 'sa.scope_type', 'sa.user_id as account_user_id']);
        if (!$req) {
            return $this->fail($ar ? 'الطلب ليس ضمن نطاقك.' : 'Request is outside your scope.', 404);
        }
        if ($req->status !== 'pending') {
            return $this->fail($ar ? 'سبقت مراجعة الطلب.' : 'This request was already decided.', 409);
        }
        if ((int) $req->user_id === (int) $actor['userId']) {
            return $this->fail($ar ? 'لا يمكنك الموافقة على طلبك.' : 'You cannot approve your own request.', 403);
        }
        $note = $note !== null ? mb_substr(trim($note), 0, 300) : null;
        if ($decision === 'reject' && ($note === null || mb_strlen($note) < 3)) {
            return $this->fail($ar ? 'اكتب سبب الرفض.' : 'Give a reason for the rejection.', 422);
        }

        $expires = null;
        if ($decision === 'approve') {
            if ($days !== null && ($days < 1 || $days > self::MAX_DAYS)) {
                return $this->fail($ar ? 'المدة من 1 إلى ' . self::MAX_DAYS . ' يوم.' : 'Duration must be 1 to ' . self::MAX_DAYS . ' days.', 422);
            }
            $expires = $days ? date('Y-m-d H:i:s', strtotime("+{$days} days")) : null;

            if ($req->kind === 'permission') {
                $perm = DB::table('permissions')->where('slug', $req->permission_slug)->first(['id', 'slug', 'module']);
                $ceiling = $this->accounts->ceilingFor($actor);
                if (!$perm || !$this->accounts->scopeAllows((string) $req->scope_type, (string) $perm->module, (string) $perm->slug) || ($ceiling !== null && !in_array($perm->slug, $ceiling, true))) {
                    return $this->fail($ar ? 'لا يمكنك منح هذه الصلاحية (أعلى من صلاحياتك أو غير مناسبة لنطاق الموظف).' : 'You cannot grant this permission (above your own or not valid for the scope).', 403);
                }
                $perm_id = (int) $perm->id;
                $hasExpiry = StaffDelegationService::ready();
                DB::transaction(function () use ($req, $perm_id, $actor, $expires, $hasExpiry, $note) {
                    // لو فيه استثناء دايم قديم (حتى revoke) على نفس الصلاحية بنحوله grant؛ ولو الموافقة لمدة بنحط تاريخ الانتهاء.
                    $vals = ['effect' => 'grant', 'granted_by' => $actor['userId']];
                    if ($hasExpiry) {
                        $vals += ['expires_at' => $expires, 'reason' => $note ?: 'access request #' . $req->id];
                    }
                    DB::table('user_permission_overrides')->updateOrInsert(['user_id' => $req->user_id, 'permission_id' => $perm_id], $vals);
                });
            } else { // scope
                $acc = DB::table('staff_accounts')->where('id', $req->staff_account_id)->first(['id']);
                DB::table('staff_account_scopes')->where('staff_account_id', $acc->id)->whereNotNull('department_id')->delete();
            }
        }

        DB::table('staff_access_requests')->where('id', $id)->update([
            'status' => $decision === 'approve' ? 'approved' : 'rejected', 'decided_by' => $actor['userId'], 'decided_at' => now(),
            'decision_note' => $note ?: null, 'grant_expires_at' => $expires,
        ]);
        $this->audit->record($actor['userId'], 'staff.access_request_' . $decision, 'StaffAccessRequest', $id,
            ['status' => 'pending'], ['status' => $decision, 'kind' => $req->kind, 'permission' => $req->permission_slug, 'expires_at' => $expires, 'note' => $note], $ip);
        $this->notify((int) $req->user_id, $decision === 'approve'
            ? ($ar ? 'تمت الموافقة على طلبك' : 'Your request was approved')
            : ($ar ? 'تم رفض طلبك' : 'Your request was rejected'),
            ($req->page_label ?: $req->permission_slug ?: '') . ($note ? ' — ' . $note : ''), '/staff');
        return ['success' => true, 'message' => $decision === 'approve' ? ($ar ? 'تمت الموافقة وفُتحت الصفحة للموظف.' : 'Approved. Access is now open.') : ($ar ? 'تم رفض الطلب.' : 'Request rejected.'), 'data' => null];
    }

    // ------------------------------------------------------------------ داخلي

    private function baseQuery(array $actor)
    {
        $q = DB::table('staff_access_requests as r')
            ->join('staff_accounts as sa', 'sa.id', '=', 'r.staff_account_id')
            ->join('users as u', 'u.id', '=', 'r.user_id')
            ->leftJoin('permissions as p', 'p.slug', '=', 'r.permission_slug');
        $this->policies->restrictAccounts($q, $actor);
        return $q;
    }

    private function notifyApprovers(object $acc, string $title, string $body): void
    {
        $targets = [];
        if ($acc->created_by) {
            $targets[] = (int) $acc->created_by;
        }
        if ($acc->scope_type === 'faculty' && $acc->faculty_id) {
            $targets[] = (int) DB::table('faculties')->where('id', $acc->faculty_id)->value('user_id');
        } elseif ($acc->scope_type === 'university' && $acc->university_id) {
            $targets[] = (int) DB::table('universities')->where('id', $acc->university_id)->value('user_id');
        }
        foreach (array_unique(array_filter($targets)) as $uid) {
            if ($uid !== (int) $acc->user_id) {
                $this->notify($uid, $title, $body, '/staff-access-requests');
            }
        }
    }

    private function notify(int $userId, string $title, string $body, string $link): void
    {
        try {
            app(NotificationService::class)->notify($userId, 'staff_access_request', $title, $body ?: null, $link);
        } catch (\Throwable $e) {
            report($e); // الإشعار مش لازم يوقّع العملية
        }
    }

    private function fail(string $message, int $code = 400, array $errors = []): array
    {
        return ['success' => false, 'message' => $message, 'code' => $code, 'errors' => $errors ?: null];
    }
}
