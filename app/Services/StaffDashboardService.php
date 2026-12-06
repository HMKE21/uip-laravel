<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * داشبورد الموظف (المرحلة C — البند 7): نشاطه وأداؤه من سجل التصرفات (audit_logs)، وداشبورد المدير على فريقه.
 *  - own($userId)               داشبورد الموظف نفسه
 *  - ofAccount($actor, $id)     داشبورد موظف تاني للمدير/الجامعة — قراءة فقط ومتسجّل في السجل (staff.dashboard_viewed)
 *  - team($actor, $filters)     فريق المدير: صف لكل موظف (إجراءات اليوم/٧ أيام/٣٠ يوم، آخر نشاط) + إجماليات
 * عدّادات الشغل نفسها (طلبات كروت/إدارية/مصاريف) بتجيبها صفحات الشغل من endpoints المحمية بصلاحياتها، فمش بنكررها هنا.
 * الإجراءات اللي الموظف عملها بالنيابة عن الجامعة/الكلية بتتسجّل باسمه (AuditLogService)، فبتتحسب له هنا.
 */
class StaffDashboardService
{
    private const DAYS = 14;
    private const ACCOUNT_COLUMNS = ['sa.id', 'sa.user_id', 'sa.scope_type', 'sa.status', 'sa.job_title_ar', 'sa.job_title_en', 'sa.last_activity_at',
        't.name_ar as job_ar', 't.name_en as job_en', 'u.full_name', 'u.last_login_at', 'u.last_login_ip'];

    public function __construct(private StaffServicePolicyService $policies, private AuditLogService $audit)
    {
    }

    public function own(int $userId): ?array
    {
        $acc = DB::table('staff_accounts as sa')->join('users as u', 'u.id', '=', 'sa.user_id')
            ->leftJoin('staff_job_templates as t', 't.id', '=', 'sa.job_template_id')
            ->where('sa.user_id', $userId)->first(self::ACCOUNT_COLUMNS);
        return $acc ? $this->build($acc) : null;
    }

    public function ofAccount(array $actor, int $accountId, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        $q = DB::table('staff_accounts as sa')->join('users as u', 'u.id', '=', 'sa.user_id')
            ->leftJoin('staff_job_templates as t', 't.id', '=', 'sa.job_template_id')->where('sa.id', $accountId);
        $this->policies->restrictAccounts($q, $actor);
        $acc = $q->first(self::ACCOUNT_COLUMNS);
        if (!$acc || (int) $acc->user_id === (int) $actor['userId']) {
            return ['success' => false, 'message' => $ar ? 'الحساب مش موجود أو برا نطاقك.' : 'Account not found or outside your scope.', 'code' => 404, 'errors' => null];
        }
        // اطلاع المدير على داشبورد موظف بيتسجّل (مين شاف داشبورد مين) — مش اطلاع صامت.
        $this->audit->record($actor['userId'], 'staff.dashboard_viewed', 'StaffAccount', (int) $acc->id, null, ['employee_user_id' => (int) $acc->user_id], $ip);
        return ['success' => true, 'data' => $this->build($acc) + ['read_only' => true, 'name' => $acc->full_name]];
    }

    public function team(array $actor, array $f = []): array
    {
        $q = DB::table('staff_accounts as sa')->join('users as u', 'u.id', '=', 'sa.user_id')
            ->leftJoin('staff_job_templates as t', 't.id', '=', 'sa.job_template_id')
            ->leftJoin('faculties as fa', 'fa.id', '=', 'sa.faculty_id');
        $this->policies->restrictAccounts($q, $actor);
        $q->where('sa.user_id', '!=', $actor['userId']);
        if (!empty($f['status']) && in_array($f['status'], ['active', 'suspended', 'inactive'], true)) {
            $q->where('sa.status', $f['status']);
        }
        if (!empty($f['faculty_id'])) {
            $q->where('sa.faculty_id', (int) $f['faculty_id']);
        }
        if (!empty($f['job_template_id'])) {
            $q->where('sa.job_template_id', (int) $f['job_template_id']);
        }
        $rows = $q->orderBy('u.full_name')->limit(500)->get(['sa.id', 'sa.user_id', 'sa.status', 'sa.scope_type', 'sa.job_title_ar', 'sa.job_title_en',
            'sa.last_activity_at', 'u.full_name', 'u.email', 'u.last_login_at', 't.name_ar as job_ar', 't.name_en as job_en',
            'fa.name_ar as faculty_ar', 'fa.name_en as faculty_en']);

        $ids = $rows->pluck('user_id')->map(fn ($v) => (int) $v)->all();
        $now = now();
        $counts = [];
        if ($ids) {
            $d7 = $now->copy()->subDays(7)->toDateTimeString();
            $d1 = $now->copy()->startOfDay()->toDateTimeString();
            $agg = DB::table('audit_logs')->whereIn('user_id', $ids)->where('created_at', '>=', $now->copy()->subDays(30))
                ->groupBy('user_id')
                ->selectRaw('user_id, COUNT(*) as d30, SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) as d7, SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) as d1', [$d7, $d1])
                ->get();
            foreach ($agg as $c) {
                $counts[(int) $c->user_id] = ['d1' => (int) $c->d1, 'd7' => (int) $c->d7, 'd30' => (int) $c->d30];
            }
        }
        $members = $rows->map(function ($r) use ($counts) {
            $c = $counts[(int) $r->user_id] ?? ['d1' => 0, 'd7' => 0, 'd30' => 0];
            return [
                'account_id' => (int) $r->id, 'name' => $r->full_name, 'email' => $r->email, 'status' => $r->status, 'scope_type' => $r->scope_type,
                'job' => ['ar' => $r->job_title_ar ?: $r->job_ar, 'en' => $r->job_title_en ?: $r->job_en],
                'faculty' => ['ar' => $r->faculty_ar, 'en' => $r->faculty_en],
                'last_activity_at' => $r->last_activity_at, 'last_login_at' => $r->last_login_at,
                'actions_today' => $c['d1'], 'actions_7d' => $c['d7'], 'actions_30d' => $c['d30'],
            ];
        })->values()->all();

        $totals = [
            'members' => count($members),
            'active' => count(array_filter($members, fn ($m) => $m['status'] === 'active')),
            'idle_7d' => count(array_filter($members, fn ($m) => $m['status'] === 'active' && $m['actions_7d'] === 0)),
            'actions_today' => array_sum(array_column($members, 'actions_today')),
            'actions_7d' => array_sum(array_column($members, 'actions_7d')),
            'actions_30d' => array_sum(array_column($members, 'actions_30d')),
        ];
        return ['members' => $members, 'totals' => $totals, 'series' => $ids ? $this->series($ids) : $this->emptySeries()];
    }

    // ------------------------------------------------------------------ بناء داشبورد موظف

    private function build(object $acc): array
    {
        $uid = (int) $acc->user_id;
        $base = fn () => DB::table('audit_logs')->where('user_id', $uid);
        $now = now();

        $top = $base()->where('created_at', '>=', $now->copy()->subDays(30))->groupBy('action')->orderByDesc('n')->limit(8)
            ->selectRaw('action, COUNT(*) as n')->get()->map(fn ($r) => ['action' => $r->action, 'count' => (int) $r->n])->all();
        $recent = $base()->orderByDesc('id')->limit(15)->get(['action', 'subject_type', 'subject_id', 'ip_address', 'created_at'])
            ->map(fn ($r) => ['action' => $r->action, 'subject_type' => $r->subject_type, 'subject_id' => $r->subject_id, 'ip' => $r->ip_address, 'at' => (string) $r->created_at])->all();

        return [
            'account_id' => (int) $acc->id,
            'status' => $acc->status,
            'job' => ['ar' => $acc->job_title_ar ?: $acc->job_ar, 'en' => $acc->job_title_en ?: $acc->job_en],
            'scope_type' => $acc->scope_type,
            'last_activity_at' => $acc->last_activity_at,
            'last_login_at' => $acc->last_login_at,
            'last_login_ip' => $acc->last_login_ip,
            'active_sessions' => DB::table('user_sessions')->where('user_id', $uid)->where('is_active', 1)->count(),
            'counters' => [
                'today' => $base()->where('created_at', '>=', $now->copy()->startOfDay())->count(),
                'd7' => $base()->where('created_at', '>=', $now->copy()->subDays(7))->count(),
                'd30' => $base()->where('created_at', '>=', $now->copy()->subDays(30))->count(),
                'all' => $base()->count(),
            ],
            'series' => $this->series([$uid]),
            'top_actions' => $top,
            'recent' => $recent,
            'restrictions' => (object) $this->policies->effective($uid),
        ];
    }

    /** إجراءات كل يوم آخر ١٤ يوم لمجموعة موظفين (الأيام الفاضية = 0). */
    private function series(array $userIds): array
    {
        $from = now()->subDays(self::DAYS - 1)->startOfDay();
        $rows = DB::table('audit_logs')->whereIn('user_id', $userIds)->where('created_at', '>=', $from)
            ->groupBy(DB::raw('DATE(created_at)'))->selectRaw('DATE(created_at) as d, COUNT(*) as n')->get()->pluck('n', 'd');
        $out = [];
        for ($i = 0; $i < self::DAYS; $i++) {
            $d = $from->copy()->addDays($i)->toDateString();
            $out[] = ['date' => $d, 'count' => (int) ($rows[$d] ?? 0)];
        }
        return $out;
    }

    private function emptySeries(): array
    {
        $from = now()->subDays(self::DAYS - 1)->startOfDay();
        return array_map(fn ($i) => ['date' => $from->copy()->addDays($i)->toDateString(), 'count' => 0], range(0, self::DAYS - 1));
    }
}
