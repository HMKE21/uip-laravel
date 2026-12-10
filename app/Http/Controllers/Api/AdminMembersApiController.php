<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * العضو العام (الخطوة 6): قايمة الأعضاء للأدمن + المنع من النشر.
 * الإيقاف/التفعيل بيتعملوا من admin/users/{uuid}/suspend|activate (نفس المسار القديم: بيقفل الجلسات ويتسجل في التدقيق).
 * وقف خدمة بعينها = رفض/إيقاف الطلب من admin/member-requests/{id}.
 */
class AdminMembersApiController extends Controller
{
    public function __construct(private AuditLogService $auditLog) {}

    private function memberIds()
    {
        return DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->where('r.slug', 'member')->select('ur.user_id');
    }

    private function activeBans(int ...$ids)
    {
        return DB::table('publish_bans')->whereIn('user_id', $ids)->where('scope', 'all')
            ->where(fn ($q) => $q->whereNull('until')->orWhere('until', '>', now()));
    }

    /** GET /api/v1/admin/members?q=&status=&page= */
    public function index(Request $r)
    {
        $q = trim((string) $r->query('q', ''));
        $status = (string) $r->query('status', '');
        $per = min(max((int) $r->query('per_page', 20), 1), 100);

        $query = DB::table('users as u')->whereIn('u.id', $this->memberIds())->whereNull('u.deleted_at');
        if (in_array($status, ['active', 'pending', 'suspended', 'banned'], true)) $query->where('u.status', $status);
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $query->where(fn ($w) => $w->where('u.full_name', 'like', $like)->orWhere('u.email', 'like', $like)->orWhere('u.phone', 'like', $like));
        }
        $total = (clone $query)->count();
        $users = $query->orderByDesc('u.id')->forPage(max((int) $r->query('page', 1), 1), $per)
            ->get(['u.id', 'u.uuid', 'u.full_name', 'u.email', 'u.phone', 'u.status', 'u.email_verified_at', 'u.created_at', 'u.last_login_at']);

        $ids = $users->pluck('id')->map(fn ($i) => (int) $i)->all();
        $services = $ids ? DB::table('member_service_requests')->whereIn('user_id', $ids)->get(['user_id', 'service', 'status', 'expires_at'])->groupBy('user_id') : collect();
        $bans = $ids ? $this->activeBans(...$ids)->get(['id', 'user_id', 'until', 'reason'])->keyBy('user_id') : collect();

        $rows = $users->map(fn ($u) => [
            'id' => (int) $u->id, 'uuid' => $u->uuid, 'full_name' => $u->full_name, 'email' => $u->email, 'phone' => $u->phone,
            'status' => $u->status, 'email_verified' => $u->email_verified_at !== null, 'created_at' => $u->created_at, 'last_login_at' => $u->last_login_at,
            'services' => ($services[$u->id] ?? collect())->map(fn ($s) => ['service' => $s->service, 'status' => $s->status, 'expires_at' => $s->expires_at])->values(),
            'publish_ban' => isset($bans[$u->id]) ? ['id' => (int) $bans[$u->id]->id, 'until' => $bans[$u->id]->until, 'reason' => $bans[$u->id]->reason] : null,
        ]);

        return $this->apiSuccess($rows->values(), 'OK', 200, ['total' => $total, 'page' => max((int) $r->query('page', 1), 1), 'per_page' => $per]);
    }

    /** POST /api/v1/admin/members/{id}/publish-ban  {days?, reason?}: منع من نشر أي حاجة (منشور/تعليق/ريل). */
    public function ban(Request $r, $id)
    {
        $uid = (int) $id;
        if (!$this->memberIds()->where('ur.user_id', $uid)->exists()) return $this->apiError('Not a member.', null, 404);
        $d = $r->validate(['days' => 'nullable|integer|min:1|max:3650', 'reason' => 'nullable|string|max:255']);
        if ($this->activeBans($uid)->exists()) return $this->apiError('العضو ممنوع من النشر بالفعل.', null, 422);
        $adminId = (int) $r->attributes->get('uip_user_id');
        DB::table('publish_bans')->insert(['user_id' => $uid, 'role' => null, 'scope' => 'all',
            'until' => empty($d['days']) ? null : now()->addDays((int) $d['days']), 'reason' => $d['reason'] ?? null,
            'created_by' => $adminId, 'created_at' => now(), 'updated_at' => now()]);
        $this->auditLog->record($adminId, 'member.publish_ban', 'User', $uid, null, ['days' => $d['days'] ?? null, 'reason' => $d['reason'] ?? null]);
        return $this->apiSuccess(null, 'تم المنع من النشر');
    }

    /** DELETE /api/v1/admin/members/{id}/publish-ban */
    public function unban(Request $r, $id)
    {
        $uid = (int) $id;
        if (!$this->memberIds()->where('ur.user_id', $uid)->exists()) return $this->apiError('Not a member.', null, 404);
        $n = DB::table('publish_bans')->where('user_id', $uid)->where('scope', 'all')->delete();
        $this->auditLog->record((int) $r->attributes->get('uip_user_id'), 'member.publish_unban', 'User', $uid, ['removed' => $n], null);
        return $this->apiSuccess(null, 'تم رفع المنع');
    }
}
