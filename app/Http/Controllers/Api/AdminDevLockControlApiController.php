<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\UipHideForbiddenMiddleware;
use App\Services\AuditLogService;
use App\Services\DevLock\DevLockPolicy;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Admin → Developer tools lock (قفل أدوات المطوّر). Everything under /api/v1/admin/devlock/*, protected by uip.auth + uip.admin.
 *
 *   GET    /                 settings (+ .env defaults), roles, active + recent grants, summary
 *   PUT    /settings         { shortcut, unlock_min, role_rules } — null / "" = back to the .env default
 *   POST   /grants           { user: id | e-mail, mode: allow|open|deny, unlock_min?, duration_minutes? (null = until revoked), note? }
 *   DELETE /grants/{id}      revoke
 *   GET    /events           who unlocked / locked in the browser (paged)
 *   GET    /users?q=         account search for the grant form
 *
 * Platform-wide: a workspace (tenant) session gets 404, like the other platform controls. Admin actions go to audit_logs as admin.devlock.*.
 */
class AdminDevLockControlApiController extends Controller
{
    public function __construct(private AuditLogService $auditLog)
    {
    }

    private function adminId(Request $r): int
    {
        return (int) $r->attributes->get('uip_user_id');
    }

    private function denied()
    {
        return TenantContext::active() ? UipHideForbiddenMiddleware::notFound() : null;
    }

    private function log(Request $r, string $action, $subjectId = null, ?array $old = null, ?array $new = null): void
    {
        $this->auditLog->record($this->adminId($r), 'admin.devlock.' . $action, 'DevLock', $subjectId, $old, $new, $r->ip());
    }

    public function index(Request $request)
    {
        if ($d = $this->denied()) {
            return $d;
        }
        DevLockPolicy::forget();
        $s = DevLockPolicy::settings();
        $envRoles = (array) config('devlock.roles', ['admin']);

        $grants = DevLockPolicy::grants()->all();
        $ids = array_values(array_unique(array_map(fn ($g) => (int) $g->user_id, $grants)));
        $users = $ids ? DB::table('users')->whereIn('id', $ids)->get(['id', 'full_name', 'email'])->keyBy('id') : collect();
        $now = time();

        $rows = array_map(function ($g) use ($users, $now) {
            $u = $users[$g->user_id] ?? null;
            $exp = $g->expires_at ? strtotime((string) $g->expires_at) : null;
            $status = $g->revoked_at ? 'revoked' : (($exp !== null && $exp <= $now) ? 'expired' : 'active');

            return [
                'id'         => (int) $g->id,
                'user_id'    => (int) $g->user_id,
                'user_name'  => $u->full_name ?? null,
                'user_email' => $u->email ?? null,
                'mode'       => $g->mode,
                'unlock_min' => $g->unlock_min !== null ? (int) $g->unlock_min : null,
                'expires_at' => $g->expires_at,
                'revoked_at' => $g->revoked_at,
                'note'       => $g->note,
                'status'     => $status,
                'created_at' => $g->created_at,
            ];
        }, $grants);

        $roles = DB::table('roles')->orderBy('id')->get(['slug', 'name_ar', 'name_en'])
            ->map(fn ($r) => ['slug' => $r->slug, 'name_ar' => $r->name_ar, 'name_en' => $r->name_en])->all();

        return $this->apiSuccess([
            'settings' => [
                'shortcut'   => $s['shortcut'],
                'unlock_min' => $s['unlock_min'],
                'role_rules' => (object) $s['role_rules'],
            ],
            'defaults' => [
                'shortcut'   => (string) config('devlock.shortcut', 'ctrl+shift+2'),
                'unlock_min' => (int) config('devlock.unlock_min', 10),
                'env_roles'  => $envRoles,
            ],
            'roles'    => $roles,
            'grants'   => $rows,
            'summary'  => [
                'active_grants' => count(array_filter($rows, fn ($g) => $g['status'] === 'active')),
                'open_now'      => count(array_filter($rows, fn ($g) => $g['status'] === 'active' && $g['mode'] === 'open')),
            ],
        ], 'Developer-tools lock retrieved successfully.');
    }

    public function updateSettings(Request $request)
    {
        if ($d = $this->denied()) {
            return $d;
        }
        $in = $request->only(['shortcut', 'unlock_min', 'role_rules']);
        $old = DevLockPolicy::settings();
        try {
            $changed = DevLockPolicy::saveSettings($in, $this->adminId($request));
        } catch (InvalidArgumentException $e) {
            $msg = $e->getMessage() === 'shortcut'
                ? 'Shortcut must look like ctrl+y or ctrl+shift+2 (letters, digits and +).'
                : 'Unlock minutes must be a number between 1 and 240.';

            return $this->apiError($msg, [$e->getMessage() => [$msg]], 422);
        }
        $this->log($request, 'settings', null, $old, DevLockPolicy::settings());

        return $this->apiSuccess(['changed' => $changed], 'Saved.');
    }

    public function addGrant(Request $request)
    {
        if ($d = $this->denied()) {
            return $d;
        }
        $mode = strtolower((string) $request->input('mode'));
        if (!in_array($mode, DevLockPolicy::MODES, true)) {
            return $this->apiError('Choose allow, open or deny.', ['mode' => ['Invalid mode.']], 422);
        }

        $ref = trim((string) $request->input('user'));
        $user = null;
        if ($ref !== '') {
            $q = DB::table('users')->whereNull('deleted_at');
            $user = ctype_digit($ref) ? $q->where('id', (int) $ref)->first(['id', 'full_name', 'email']) : $q->where('email', $ref)->first(['id', 'full_name', 'email']);
        }
        if (!$user) {
            return $this->apiError('Account not found.', ['user' => ['No account with that id or e-mail.']], 422);
        }

        $minutes = $request->input('duration_minutes');
        $expires = null;
        if ($minutes !== null && $minutes !== '') {
            if (!is_numeric($minutes) || (int) $minutes < 1 || (int) $minutes > 525600) {
                return $this->apiError('Duration must be 1 minute to 1 year, or empty for "until I revoke it".', ['duration_minutes' => ['Invalid duration.']], 422);
            }
            $expires = now()->addMinutes((int) $minutes);
        }

        $id = DevLockPolicy::addGrant((int) $user->id, $mode, $request->input('unlock_min') !== null ? (int) $request->input('unlock_min') : null, $expires, $request->input('note'), $this->adminId($request));
        $this->log($request, 'grant.add', $id, null, ['user_id' => (int) $user->id, 'mode' => $mode, 'expires_at' => $expires ? $expires->toDateTimeString() : null]);

        return $this->apiSuccess(['id' => $id], 'Saved.', 201);
    }

    public function revokeGrant(Request $request, int $id)
    {
        if ($d = $this->denied()) {
            return $d;
        }
        $ok = DevLockPolicy::revokeGrant($id, $this->adminId($request));
        if ($ok) {
            $this->log($request, 'grant.revoke', $id);
        }

        return $this->apiSuccess(['revoked' => $ok], $ok ? 'Revoked.' : 'Already revoked.');
    }

    public function events(Request $request)
    {
        if ($d = $this->denied()) {
            return $d;
        }
        $per = max(10, min(100, (int) $request->query('per_page', 30)));
        $page = DevLockPolicy::db()->table('devlock_events')->orderByDesc('id')->paginate($per, ['*'], 'page', max(1, (int) $request->query('page', 1)));
        $ids = $page->pluck('user_id')->unique()->all();
        $names = $ids ? DB::table('users')->whereIn('id', $ids)->pluck('full_name', 'id')->all() : [];

        return $this->apiSuccess([
            'items' => $page->getCollection()->map(fn ($e) => [
                'id' => (int) $e->id, 'user_id' => (int) $e->user_id, 'user_name' => $names[$e->user_id] ?? null,
                'event' => $e->event, 'ip' => $e->ip, 'user_agent' => $e->user_agent, 'created_at' => $e->created_at,
            ])->all(),
            'meta'  => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ], 'OK');
    }

    public function users(Request $request)
    {
        if ($d = $this->denied()) {
            return $d;
        }
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return $this->apiSuccess([]);
        }
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
        $rows = DB::table('users')->whereNull('deleted_at')
            ->where(fn ($w) => $w->where('full_name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('id', ctype_digit($q) ? (int) $q : 0))
            ->limit(10)->get(['id', 'full_name', 'email']);

        return $this->apiSuccess($rows->map(fn ($u) => ['id' => (int) $u->id, 'name' => $u->full_name, 'email' => $u->email])->all());
    }
}
