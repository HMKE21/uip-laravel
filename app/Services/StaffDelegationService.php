<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * صلاحيات مؤقتة بتاريخ انتهاء (المرحلة D — البند 10): تفويض أيام الإجازة أو مهمة محددة.
 * بتتخزّن كـ user_permission_overrides (effect=grant) + expires_at + reason، وPermissionService بيتجاهلها بعد الانتهاء من نفسه.
 * القواعد: مدير بيفوّض داخل نطاقه وفي حدود صلاحياته هو بس · حد أقصى ٩٠ يوم · مش على نفسه · مش فوق صلاحية دائمة موجودة.
 */
class StaffDelegationService
{
    public const MAX_DAYS = 90;

    public function __construct(private AuditLogService $audit, private StaffAccountService $accounts, private StaffServicePolicyService $policies)
    {
    }

    public static function ready(): bool
    {
        static $ready = null;
        return $ready ??= Schema::hasTable('user_permission_overrides') && Schema::hasColumn('user_permission_overrides', 'expires_at');
    }

    public function list(array $actor, int $accountId, string $locale = 'ar'): array
    {
        $acc = $this->managed($actor, $accountId, $locale);
        if (isset($acc['success'])) {
            return $acc;
        }
        $rows = DB::table('user_permission_overrides as o')->join('permissions as p', 'p.id', '=', 'o.permission_id')
            ->leftJoin('users as g', 'g.id', '=', 'o.granted_by')
            ->where('o.user_id', $acc['user_id'])->whereNotNull('o.expires_at')->where('o.expires_at', '>', now()->subDays(30))
            ->orderByDesc('o.expires_at')
            ->get(['p.slug', 'p.description', 'o.expires_at', 'o.reason', 'o.created_at', 'g.full_name as granted_by_name'])
            ->map(fn ($r) => [
                'permission' => $r->slug, 'description' => $r->description, 'expires_at' => (string) $r->expires_at, 'reason' => $r->reason,
                'granted_at' => (string) $r->created_at, 'granted_by' => $r->granted_by_name, 'active' => strtotime((string) $r->expires_at) > time(),
            ])->all();
        return ['success' => true, 'data' => ['items' => $rows, 'max_days' => self::MAX_DAYS, 'grantable' => $this->grantable($actor, $acc)]];
    }

    /** @param string[] $permissions */
    public function grant(array $actor, int $accountId, array $permissions, ?string $expiresAt, ?string $reason, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        $acc = $this->managed($actor, $accountId, $locale);
        if (isset($acc['success'])) {
            return $acc;
        }
        $permissions = array_values(array_unique(array_filter(array_map('strval', $permissions))));
        if (!$permissions) {
            return $this->fail($ar ? 'اختار صلاحية واحدة على الأقل.' : 'Pick at least one permission.', 422);
        }
        $ts = $expiresAt ? strtotime($expiresAt) : false;
        if (!$ts || $ts <= time()) {
            return $this->fail($ar ? 'يجب أن يكون تاريخ الانتهاء في المستقبل.' : 'The end date must be in the future.', 422);
        }
        if ($ts > strtotime('+' . self::MAX_DAYS . ' days')) {
            return $this->fail($ar ? 'أقصى مدة للتفويض ' . self::MAX_DAYS . ' يوم.' : 'A delegation can last at most ' . self::MAX_DAYS . ' days.', 422);
        }
        $reason = $reason !== null ? mb_substr(trim($reason), 0, 255) : null;
        if ($reason === null || mb_strlen($reason) < 3) {
            return $this->fail($ar ? 'اكتب سبب التفويض.' : 'Give a reason for the delegation.', 422);
        }
        $allowed = array_column($this->grantable($actor, $acc), 'slug');
        $bad = array_diff($permissions, $allowed);
        if ($bad) {
            return $this->fail(($ar ? 'لا يمكنك تفويض: ' : 'You cannot delegate: ') . implode(', ', $bad), 403);
        }
        $ids = DB::table('permissions')->whereIn('slug', $permissions)->pluck('id', 'slug');
        $exp = date('Y-m-d H:i:s', $ts);
        DB::transaction(function () use ($ids, $acc, $exp, $reason, $actor) {
            foreach ($ids as $slug => $pid) {
                DB::table('user_permission_overrides')->updateOrInsert(
                    ['user_id' => $acc['user_id'], 'permission_id' => $pid],
                    ['effect' => 'grant', 'granted_by' => $actor['userId'], 'expires_at' => $exp, 'reason' => $reason]
                );
            }
        });
        $this->audit->record($actor['userId'], 'staff.delegation_granted', 'StaffAccount', $acc['id'], null, ['permissions' => $permissions, 'expires_at' => $exp, 'reason' => $reason], $ip);
        return ['success' => true, 'message' => $ar ? 'تم التفويض حتى ' . $exp . '.' : 'Delegated until ' . $exp . '.', 'data' => null];
    }

    public function revoke(array $actor, int $accountId, string $permission, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        $acc = $this->managed($actor, $accountId, $locale);
        if (isset($acc['success'])) {
            return $acc;
        }
        $pid = DB::table('permissions')->where('slug', $permission)->value('id');
        $n = $pid ? DB::table('user_permission_overrides')->where('user_id', $acc['user_id'])->where('permission_id', $pid)->whereNotNull('expires_at')->delete() : 0;
        if (!$n) {
            return $this->fail($ar ? 'لا يوجد تفويض مؤقت بهذه الصلاحية.' : 'No temporary delegation for that permission.', 404);
        }
        $this->audit->record($actor['userId'], 'staff.delegation_revoked', 'StaffAccount', $acc['id'], ['permission' => $permission], null, $ip);
        return ['success' => true, 'message' => $ar ? 'تم إلغاء التفويض.' : 'Delegation revoked.', 'data' => null];
    }

    // ------------------------------------------------------------------ مساعدات

    /** الصلاحيات اللي الـ actor يقدر يفوّضها للحساب ده: في حدود سقفه، ومناسبة لنطاق الموظف، ومش ممنوعة عليه صراحة. @return array<int,array{slug:string,description:?string}> */
    private function grantable(array $actor, array $acc): array
    {
        $ceiling = $this->accounts->ceilingFor($actor);
        $q = DB::table('permissions')->orderBy('module')->orderBy('slug')->get(['slug', 'module', 'description']);
        $revoked = DB::table('user_permission_overrides as o')->join('permissions as p', 'p.id', '=', 'o.permission_id')
            ->where('o.user_id', $acc['user_id'])->where('o.effect', 'revoke')->whereNull('o.expires_at')->pluck('p.slug')->all();
        $permanent = DB::table('user_permission_overrides as o')->join('permissions as p', 'p.id', '=', 'o.permission_id')
            ->where('o.user_id', $acc['user_id'])->where('o.effect', 'grant')->whereNull('o.expires_at')->pluck('p.slug')->all();
        $out = [];
        foreach ($q as $p) {
            if (($ceiling !== null && !in_array($p->slug, $ceiling, true)) || in_array($p->slug, $revoked, true) || in_array($p->slug, $permanent, true)) {
                continue;
            }
            if (!$this->accounts->scopeAllows($acc['scope_type'], $p->module, $p->slug)) {
                continue;
            }
            $out[] = ['slug' => $p->slug, 'module' => $p->module, 'description' => $p->description];
        }
        return $out;
    }

    /** @return array{id:int,user_id:int,scope_type:string}|array fail */
    private function managed(array $actor, int $accountId, string $locale): array
    {
        $ar = $locale === 'ar';
        if (!self::ready()) {
            return $this->fail($ar ? 'تحتاج هذه الميزة إلى تشغيل migration الحوكمة.' : 'Run the governance migration first.', 503);
        }
        $q = DB::table('staff_accounts as sa')->where('sa.id', $accountId);
        $this->policies->restrictAccounts($q, $actor);
        $row = $q->first(['sa.id', 'sa.user_id', 'sa.scope_type']);
        if (!$row) {
            return $this->fail($ar ? 'الحساب غير موجود أو خارج نطاقك.' : 'Account not found or outside your scope.', 404);
        }
        if ((int) $row->user_id === (int) $actor['userId']) {
            return $this->fail($ar ? 'لا يمكنك التفويض لنفسك.' : 'You cannot delegate to yourself.', 403);
        }
        return ['id' => (int) $row->id, 'user_id' => (int) $row->user_id, 'scope_type' => $row->scope_type];
    }

    private function fail(string $message, int $code = 400): array
    {
        return ['success' => false, 'message' => $message, 'code' => $code, 'errors' => null];
    }
}
