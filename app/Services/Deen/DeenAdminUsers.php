<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — بند 6 (إضافة): تفاصيل المستخدمين اللي وراء أرقام الداش بورد (المزامنون / النشطون).
 *
 * بيانات حساب ونشاط تقني بس، من سجلات المنصة نفسها (users + user_sessions + حالة المزامنة): الاسم، الإيميل، الحالة، آخر دخول،
 * الجلسات (IP / جهاز / مكان / آخر نشاط)، حالة المزامنة (من أمتى، آخر مرة، عدد التغييرات، عدد الأجهزة، أعداد المستندات حسب النوع).
 *
 * مستبعد عمدًا: محتوى المزامنة (مشفّر ومبنقراهوش أبدًا) وأي حاجة عن العبادات أو القراءة أو الحفظ (مفتاح المستند مش بيتعرض، أعداد بس).
 * الـ IP بيظهر في صفحة المستخدم الواحد بس (مش في القايمة)، والفتح بيتسجّل في سجل نشاط الأدمن من الـ controller.
 */
final class DeenAdminUsers
{
    public const SEGMENTS = ['synced', 'active_7d', 'active_30d', 'sensitive', 'ever'];

    /** أحداث الحساب المعروفة [en, ar] — بتظهر كخط زمني بالاسم والوقت بس (مفيش قيم). */
    public const EVENTS = [
        'deen.sync.settings' => ['Changed sync settings', 'غيّر إعدادات المزامنة'],
        'deen.sync.wipe'     => ['Deleted the server copy', 'مسح نسخة السيرفر'],
        'deen.privacy.export' => ['Exported own data', 'صدّر بياناته'],
        'deen.privacy.erase' => ['Erased own data', 'مسح بياناته'],
    ];

    private const T_SYNC = 'deen_sync_state';

    public static function ready(): bool
    {
        return Schema::hasTable(self::T_SYNC) && Schema::hasTable('users');
    }

    /** المستخدمين حسب الشريحة. @param array{segment?:?string,q?:?string} $f */
    public function list(array $f, int $page = 1, int $perPage = 30): array
    {
        $page = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        $segment = in_array($f['segment'] ?? null, self::SEGMENTS, true) ? $f['segment'] : 'synced';

        $q = DB::table(self::T_SYNC . ' as s')->join('users as u', 'u.id', '=', 's.user_id');
        match ($segment) {
            'synced'     => $q->where('s.enabled', true),
            'active_7d'  => $q->where('s.enabled', true)->where('s.last_sync_at', '>=', now()->subDays(7)),
            'active_30d' => $q->where('s.enabled', true)->where('s.last_sync_at', '>=', now()->subDays(30)),
            'sensitive'  => $q->where('s.enabled', true)->where('s.sensitive', true),
            default      => null,
        };
        if (!empty($f['q'])) {
            $term = mb_substr(trim((string) $f['q']), 0, 80);
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
            $hasUsername = Schema::hasColumn('users', 'username');
            $q->where(function ($w) use ($like, $term, $hasUsername) {
                $w->where('u.full_name', 'like', $like)->orWhere('u.email', 'like', $like);
                if ($hasUsername) {
                    $w->orWhere('u.username', 'like', $like);
                }
                if (ctype_digit($term)) {
                    $w->orWhere('u.id', (int) $term);
                }
            });
        }

        $total = (int) (clone $q)->count('s.user_id');
        $rows = $q->select('u.id', 'u.full_name', 'u.email', 'u.status', 'u.last_login_at',
                's.enabled', 's.sensitive', 's.seq', 's.last_sync_at', 's.created_at as sync_since')
            ->orderByRaw('s.last_sync_at IS NULL')->orderByDesc('s.last_sync_at')->orderByDesc('u.id')
            ->forPage($page, $perPage)->get();

        $roles = $this->roles($rows->pluck('id')->all());

        return [
            'items' => $rows->map(fn ($r) => [
                'id'            => (int) $r->id,
                'name'          => $r->full_name,
                'email'         => $r->email,
                'role'          => $roles[(int) $r->id] ?? null,
                'status'        => $r->status,
                'last_login_at' => $r->last_login_at,
                'sync'          => [
                    'enabled'      => (bool) $r->enabled,
                    'sensitive'    => (bool) $r->sensitive,
                    'changes'      => (int) $r->seq,
                    'last_sync_at' => $r->last_sync_at,
                    'since'        => $r->sync_since,
                ],
            ])->all(),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'segment'  => $segment,
            'counts'   => $this->counts(),
        ];
    }

    /** أعداد الشرايح (نفس أرقام الداش بورد). @return array<string,int> */
    public function counts(): array
    {
        $base = fn () => DB::table(self::T_SYNC . ' as s')->join('users as u', 'u.id', '=', 's.user_id');
        $en = fn () => $base()->where('s.enabled', true);

        return [
            'ever'       => (int) $base()->count('s.user_id'),
            'synced'     => (int) $en()->count('s.user_id'),
            'active_7d'  => (int) $en()->where('s.last_sync_at', '>=', now()->subDays(7))->count('s.user_id'),
            'active_30d' => (int) $en()->where('s.last_sync_at', '>=', now()->subDays(30))->count('s.user_id'),
            'sensitive'  => (int) $en()->where('s.sensitive', true)->count('s.user_id'),
        ];
    }

    /** مستخدم واحد بالتفصيل، أو null لو مش موجود / مش في جدول المزامنة. @return array<string,mixed>|null */
    public function show(int $id): ?array
    {
        $u = DB::table('users')->where('id', $id)->first();
        if (!$u) {
            return null;
        }
        $sync = DB::table(self::T_SYNC)->where('user_id', $id)->first();

        return [
            'id'            => (int) $u->id,
            'uuid'          => $u->uuid ?? null,
            'name'          => $u->full_name,
            'email'         => $u->email,
            'username'      => $u->username ?? null,
            'role'          => $this->roles([$id])[$id] ?? null,
            'status'        => $u->status,
            'language'      => $u->preferred_language ?? null,
            'joined_at'     => $u->created_at,
            'last_login_at' => $u->last_login_at,
            'last_login_ip' => $u->last_login_ip,
            'sync'          => $sync ? [
                'enabled'      => (bool) $sync->enabled,
                'sensitive'    => (bool) $sync->sensitive,
                'changes'      => (int) $sync->seq,
                'resets'       => max(0, (int) $sync->epoch - 1),
                'last_sync_at' => $sync->last_sync_at,
                'since'        => $sync->created_at,
            ] : null,
            'sync_docs'     => $this->syncDocs($id),
            'sessions'      => $this->sessions($id),
            'circles'       => $this->circles($id),
            'events'        => $this->events($id),
        ];
    }

    /** أعداد بس: مستندات حسب النوع + عدد الأجهزة. المحتوى والمفاتيح مبتتقراش. */
    private function syncDocs(int $id): array
    {
        $out = ['total' => 0, 'devices' => 0, 'by_collection' => []];
        if (!Schema::hasTable('deen_sync_docs')) {
            return $out;
        }
        $rows = DB::table('deen_sync_docs')->where('user_id', $id)->where('deleted', false)
            ->selectRaw('collection, COUNT(*) as n')->groupBy('collection')->orderBy('collection')->get();
        foreach ($rows as $r) {
            $out['by_collection'][(string) $r->collection] = (int) $r->n;
            $out['total'] += (int) $r->n;
        }
        $out['devices'] = (int) DB::table('deen_sync_docs')->where('user_id', $id)->whereNotNull('device_id')->distinct()->count('device_id');

        return $out;
    }

    /** آخر الجلسات من سجل المنصة (IP / جهاز / مكان / آخر نشاط). @return list<array<string,mixed>> */
    private function sessions(int $id): array
    {
        if (!Schema::hasTable('user_sessions')) {
            return [];
        }

        return DB::table('user_sessions')->where('user_id', $id)
            ->orderByDesc('last_activity_at')->limit(20)
            ->get(['id', 'ip_address', 'device_label', 'location_label', 'user_agent', 'is_active', 'created_at', 'last_activity_at'])
            ->map(fn ($s) => [
                'id'            => (int) $s->id,
                'ip'            => $s->ip_address,
                'device'        => $s->device_label,
                'location'      => $s->location_label,
                'user_agent'    => $s->user_agent !== null ? mb_substr((string) $s->user_agent, 0, 160) : null,
                'active'        => (bool) $s->is_active,
                'created_at'    => $s->created_at,
                'last_activity' => $s->last_activity_at,
            ])->all();
    }

    /** أعداد الحلقات والحلقات المسجّلة (مفيش أسماء حلقات ولا دروس). */
    private function circles(int $id): array
    {
        $out = ['member_of' => 0, 'recorded_started' => 0, 'recorded_completed' => 0];
        if (Schema::hasTable('deen_halaqat_members')) {
            $out['member_of'] = (int) DB::table('deen_halaqat_members')->where('user_id', $id)->where('status', 'active')->count();
        }
        if (Schema::hasTable('deen_recorded_progress')) {
            $out['recorded_started'] = (int) DB::table('deen_recorded_progress')->where('user_id', $id)->count();
            $out['recorded_completed'] = (int) DB::table('deen_recorded_progress')->where('user_id', $id)->whereNotNull('completed_at')->count();
        }

        return $out;
    }

    /** أحداث حسابه في الدين (مزامنة / خصوصية) بالاسم والوقت بس. @return list<array<string,mixed>> */
    private function events(int $id): array
    {
        if (!Schema::hasTable('audit_logs')) {
            return [];
        }

        return DB::table('audit_logs')->where('user_id', $id)->whereIn('action', array_keys(self::EVENTS))
            ->orderByDesc('id')->limit(30)->get(['id', 'action', 'created_at'])
            ->map(fn ($e) => [
                'id'         => (int) $e->id,
                'action'     => $e->action,
                'label'      => ['en' => self::EVENTS[$e->action][0], 'ar' => self::EVENTS[$e->action][1]],
                'created_at' => $e->created_at,
            ])->all();
    }

    /** @param list<int|string> $ids @return array<int,string> أول دور لكل مستخدم */
    private function roles(array $ids): array
    {
        if ($ids === [] || !Schema::hasTable('user_roles')) {
            return [];
        }
        $out = [];
        $rows = DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->whereIn('ur.user_id', $ids)->orderBy('ur.assigned_at')->get(['ur.user_id', 'r.slug']);
        foreach ($rows as $r) {
            $out[(int) $r->user_id] ??= (string) $r->slug;
        }

        return $out;
    }
}
