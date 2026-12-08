<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UIPullJob;
use App\Services\AuditLogService;
use App\Services\UIPullAdminSettings;
use App\Services\UIPullBinary;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Admin → UIPull Control (/api/v1/admin/uipull/control/*) — محمي بـ uip.auth + uip.admin.
 *
 *   GET    overview               أرقام النهارده + آخر 7 أيام + أكتر المواقع + أكتر أسباب الفشل + مؤشر حظر IP + حالة الأداة
 *   GET    settings               كل الإعدادات (override الأدمن فوق .env)
 *   PUT    settings               {values:{key:value}}  (null = رجّع للافتراضي)
 *   DELETE settings               يمسح كل الـ overrides
 *   GET    users?q=               بحث عن مستخدم (اسم / إيميل / username / ID) + استهلاكه النهارده + تخصيصه
 *   GET    users/{id}             تفاصيل مستخدم + آخر 20 تحميل
 *   PUT    users/{id}/limits      {daily_limit?, blocked?, reason?, note?}
 *   DELETE users/{id}/limits      يرجّع المستخدم للحدود العامة
 *   (logins/*)             تسجيل دخول المواقع: AdminUIPullLoginsApiController
 *   GET    jobs                   سجل كل التحميلات (فلتر: user_id, status, host, error_code, page, per_page)
 *
 * كل تغيير بيتسجّل في audit logs بإجراء admin.uipull.* (مع القيمة القديمة والجديدة).
 */
class AdminUIPullControlApiController extends Controller
{
    public function __construct(private AuditLogService $auditLog, private UIPullBinary $binary)
    {
    }

    private function adminId(Request $request): int
    {
        return (int) $request->attributes->get('uip_user_id');
    }

    private function log(Request $request, string $action, $subjectId = null, ?array $old = null, ?array $new = null, string $subjectType = 'UIPull'): void
    {
        $this->auditLog->record($this->adminId($request), 'admin.uipull.' . $action, $subjectType, $subjectId, $old, $new, $request->ip());
    }

    // ───────────────────────── نظرة عامة ─────────────────────────

    public function overview()
    {
        $today = now()->startOfDay();
        $week = now()->subDays(6)->startOfDay();
        $day = now()->subDay();

        $byStatus = UIPullJob::query()->where('created_at', '>=', $today)->select('status', DB::raw('COUNT(*) c'))->groupBy('status')->pluck('c', 'status')->all();

        $perDay = UIPullJob::query()->where('created_at', '>=', $week)
            ->select(DB::raw('DATE(created_at) d'), DB::raw('COUNT(*) c'))->groupBy('d')->orderBy('d')->pluck('c', 'd')->all();
        $days = [];
        for ($i = 6; $i >= 0; $i--) {
            $d = now()->subDays($i)->toDateString();
            $days[] = ['date' => $d, 'count' => (int) ($perDay[$d] ?? 0)];
        }

        $topHosts = UIPullJob::query()->where('created_at', '>=', $week)
            ->select('host', DB::raw('COUNT(*) c'))->groupBy('host')->orderByDesc('c')->limit(8)->get()
            ->map(fn ($r) => ['host' => (string) $r->host, 'count' => (int) $r->c])->all();

        $topErrors = UIPullJob::query()->where('created_at', '>=', $week)->where('status', 'failed')->whereNotNull('error_code')
            ->select('error_code', DB::raw('COUNT(*) c'))->groupBy('error_code')->orderByDesc('c')->limit(8)->get()
            ->map(fn ($r) => ['code' => (string) $r->error_code, 'count' => (int) $r->c])->all();

        // مؤشر حظر IP السيرفر: نسبة الفشل بسبب "الموقع طلب تسجيل دخول / بيحدّ الطلبات" من كل المنتهي في آخر 24 ساعة.
        $finished24 = UIPullJob::query()->where('created_at', '>=', $day)->whereIn('status', ['done', 'failed'])->count();
        $blocked24 = UIPullJob::query()->where('created_at', '>=', $day)->where('status', 'failed')->whereIn('error_code', ['login_required', 'rate_limited'])->count();

        $ready = $this->binary->available();

        return $this->apiSuccess([
            'today' => [
                'total'  => (int) array_sum($byStatus),
                'done'   => (int) ($byStatus['done'] ?? 0),
                'failed' => (int) ($byStatus['failed'] ?? 0),
                'active' => (int) (($byStatus['queued'] ?? 0) + ($byStatus['running'] ?? 0)),
                'users'  => (int) UIPullJob::query()->where('created_at', '>=', $today)->distinct()->count('user_id'),
            ],
            'last_7_days'   => $days,
            'top_hosts'     => $topHosts,
            'top_errors'    => $topErrors,
            'ip_block'      => [
                'finished_24h' => $finished24,
                'blocked_24h'  => $blocked24,
                'rate'         => $finished24 > 0 ? round($blocked24 / $finished24, 3) : null,
            ],
            'tool'          => [
                'ready'   => $ready,
                'version' => $ready ? Cache::remember('uipull:ytdlp_version', now()->addMinutes(10), fn () => $this->binary->version()) : null,
                'proxy'   => trim((string) config('uipull.proxy', '')) !== '',
                'cookies' => trim((string) config('uipull.cookies_file', '')) !== '',
                'logins'  => $this->enabledLogins(),
            ],
            'enabled'       => (bool) config('uipull.enabled'),
        ]);
    }

    /** عدد تسجيلات الدخول المفعّلة للمواقع (Site logins). 0 لو الجدول لسه مش موجود. */
    private function enabledLogins(): int
    {
        try {
            return (int) \App\Models\UIPullSiteLogin::query()->where('enabled', true)->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    // ───────────────────────── الإعدادات ─────────────────────────

    public function settings()
    {
        return $this->apiSuccess(UIPullAdminSettings::snapshot());
    }

    public function updateSettings(Request $request)
    {
        $values = $request->input('values');
        if (!is_array($values) || !$values) {
            return $this->apiError('values is required.', null, 422);
        }
        $result = UIPullAdminSettings::setMany($values);
        if ($result['errors']) {
            return $this->apiError(reset($result['errors']), $result['errors'], 422);
        }
        if ($result['changed']) {
            $this->log($request, 'settings_updated', null, array_map(fn ($c) => $c['old'], $result['changed']), array_map(fn ($c) => $c['new'], $result['changed']), 'UIPullSettings');
        }

        return $this->apiSuccess(UIPullAdminSettings::snapshot(), 'Settings saved.');
    }

    public function resetSettings(Request $request)
    {
        $n = UIPullAdminSettings::resetAll();
        $this->log($request, 'settings_reset', null, ['overrides_removed' => $n], null, 'UIPullSettings');

        return $this->apiSuccess(UIPullAdminSettings::snapshot(), 'All UIPull settings were reset to their defaults.');
    }

    // ───────────────────────── المستخدمين ─────────────────────────

    private function userRow(object $u, ?int $usedToday = null): array
    {
        $l = UIPullAdminSettings::limitsFor((int) $u->id);

        return [
            'id'          => (int) $u->id,
            'name'        => (string) $u->full_name,
            'email'       => (string) $u->email,
            'username'    => $u->username ?? null,
            'used_today'  => $usedToday ?? (int) UIPullJob::query()->where('user_id', $u->id)->where('created_at', '>=', now()->startOfDay())->count(),
            'daily_limit' => $l['daily_limit'],
            'source'      => $l['source'],
            'blocked'     => $l['blocked'],
            'reason'      => $l['reason'],
            'note'        => $l['note'],
            'has_override' => $l['has_override'],
        ];
    }

    public function users(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $only = (string) $request->query('only', ''); // overrides | blocked | heavy
        $query = DB::table('users')->select('users.id', 'users.full_name', 'users.email', 'users.username');

        if ($q !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $query->where(function ($w) use ($like, $q) {
                $w->where('full_name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('username', 'like', $like);
                if (ctype_digit($q)) {
                    $w->orWhere('users.id', (int) $q);
                }
            });
        } elseif ($only === 'overrides' || $only === 'blocked') {
            $query->whereIn('users.id', DB::table('uipull_user_limits')->when($only === 'blocked', fn ($x) => $x->where('blocked', true))->select('user_id'));
        } elseif ($only === 'heavy') {
            $ids = UIPullJob::query()->where('created_at', '>=', now()->startOfDay())
                ->select('user_id', DB::raw('COUNT(*) c'))->groupBy('user_id')->orderByDesc('c')->limit(30)->pluck('c', 'user_id')->all();
            $query->whereIn('users.id', array_keys($ids) ?: [0]);
        } else {
            return $this->apiSuccess(['items' => []]);
        }

        $rows = $query->orderBy('users.id')->limit(30)->get();
        UIPullAdminSettings::prime($rows->pluck('id')->all());
        $used = UIPullJob::query()->whereIn('user_id', $rows->pluck('id')->all())->where('created_at', '>=', now()->startOfDay())
            ->select('user_id', DB::raw('COUNT(*) c'))->groupBy('user_id')->pluck('c', 'user_id')->all();

        return $this->apiSuccess(['items' => $rows->map(fn ($u) => $this->userRow($u, (int) ($used[$u->id] ?? 0)))->values()->all()]);
    }

    private function findUser(int $id): ?object
    {
        return DB::table('users')->select('id', 'full_name', 'email', 'username')->where('id', $id)->first();
    }

    private function userDetail(int $id): ?array
    {
        $u = $this->findUser($id);
        if (!$u) {
            return null;
        }

        return $this->userRow($u) + [
            'jobs' => UIPullJob::query()->where('user_id', $id)->orderByDesc('id')->limit(20)->get()->map(fn ($j) => $this->jobRow($j))->all(),
        ];
    }

    public function user(int $id)
    {
        $d = $this->userDetail($id);

        return $d ? $this->apiSuccess($d) : $this->apiError('User not found.', null, 404);
    }

    public function setLimits(Request $request, int $id)
    {
        if (!$this->findUser($id)) {
            return $this->apiError('User not found.', null, 404);
        }
        $in = $request->only(['daily_limit', 'blocked', 'reason', 'note']);
        if (!$in) {
            return $this->apiError('Nothing to update.', null, 422);
        }
        if ($id === $this->adminId($request) && !empty($in['blocked']) && filter_var($in['blocked'], FILTER_VALIDATE_BOOLEAN)) {
            return $this->apiError('You cannot block your own account.', null, 422);
        }
        $res = UIPullAdminSettings::setUserLimits($id, $in, $this->adminId($request));
        if ($res['errors']) {
            return $this->apiError(reset($res['errors']), $res['errors'], 422);
        }
        if ($res['old'] !== $res['new']) {
            $this->log($request, 'limits_updated', $id, $res['old'], $res['new'], 'UIPullUser');
        }

        return $this->apiSuccess($this->userDetail($id), 'Limits saved.');
    }

    public function resetLimits(Request $request, int $id)
    {
        if (!$this->findUser($id)) {
            return $this->apiError('User not found.', null, 404);
        }
        $res = UIPullAdminSettings::resetUserLimits($id);
        $this->log($request, 'limits_reset', $id, $res['old'], $res['new'], 'UIPullUser');

        return $this->apiSuccess($this->userDetail($id), 'The user now follows the default limits.');
    }

    // ───────────────────────── السجل ─────────────────────────

    private function jobRow(UIPullJob $j, ?string $name = null): array
    {
        return [
            'id'          => (int) $j->id,
            'user_id'     => (int) $j->user_id,
            'user_name'   => $name,
            'host'        => (string) $j->host,
            'url'         => mb_substr((string) $j->url, 0, 300),
            'title'       => $j->title,
            'kind'        => $j->kind,
            'quality'     => $j->quality,
            'format'      => $j->format,
            'status'      => $j->status,
            'size_bytes'  => $j->size_bytes,
            'error_code'  => $j->error_code,
            'error'       => $j->error,
            'created_at'  => optional($j->created_at)->toIso8601String(),
            'finished_at' => optional($j->finished_at)->toIso8601String(),
        ];
    }

    public function jobs(Request $request)
    {
        $per = max(1, min(100, (int) $request->query('per_page', 30)));
        $page = max(1, (int) $request->query('page', 1));
        $q = UIPullJob::query();
        if ($request->filled('user_id')) {
            $q->where('user_id', (int) $request->query('user_id'));
        }
        if ($request->filled('status') && in_array((string) $request->query('status'), ['queued', 'running', 'done', 'failed', 'canceled'], true)) {
            $q->where('status', (string) $request->query('status'));
        }
        if ($request->filled('host')) {
            $q->where('host', strtolower(trim((string) $request->query('host'))));
        }
        if ($request->filled('error_code')) {
            $q->where('error_code', (string) $request->query('error_code'));
        }
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('id')->forPage($page, $per)->get();
        $names = DB::table('users')->whereIn('id', $rows->pluck('user_id')->unique()->all())->pluck('full_name', 'id')->all();

        return $this->apiSuccess([
            'items' => $rows->map(fn ($j) => $this->jobRow($j, $names[$j->user_id] ?? null))->all(),
            'meta'  => ['page' => $page, 'per_page' => $per, 'total' => $total, 'has_more' => $page * $per < $total],
        ]);
    }
}
