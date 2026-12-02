<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogService;
use App\Services\Deen\DeenAdminUsers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * قسم الدين — بند 6 (إضافة): تفاصيل المستخدمين وراء أرقام الداش بورد. /api/v1/deen/admin/users*
 *
 * قراءة بس، deen.manage فقط (محدّدة على الـ routes): فيها إيميلات و IP. فتح صفحة مستخدم واحد بيتسجّل في سجل نشاط الأدمن (deen.users.view).
 * مفيش محتوى مزامنة ولا أي بيانات عبادات هنا — شوف DeenAdminUsers.
 */
class DeenAdminUsersController extends Controller
{
    public function __construct(private DeenAdminUsers $users, private AuditLogService $audit)
    {
    }

    private function notReady(): ?JsonResponse
    {
        return DeenAdminUsers::ready() ? null : $this->apiError('Sync tables are missing. Run php artisan migrate.', ['code' => 'deen_sync_not_ready'], 503);
    }

    public function index(Request $request): JsonResponse
    {
        if ($r = $this->notReady()) {
            return $r;
        }
        $s = fn (string $k) => is_string($request->query($k)) && $request->query($k) !== '' ? (string) $request->query($k) : null;
        $out = $this->users->list(['segment' => $s('segment'), 'q' => $s('q')], (int) $request->query('page', 1), (int) $request->query('per_page', 30));

        return $this->apiSuccess(['items' => $out['items'], 'counts' => $out['counts'], 'segment' => $out['segment']], 'OK', 200,
            ['total' => $out['total'], 'page' => $out['page'], 'per_page' => $out['per_page']])->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if ($r = $this->notReady()) {
            return $r;
        }
        $u = $this->users->show($id);
        if ($u === null) {
            return $this->apiError('User not found.', ['code' => 'user_not_found'], 404);
        }
        $this->audit->record((int) $request->attributes->get('uip_user_id') ?: null, 'deen.users.view', 'user', $id, null, ['target_user' => $id], $request->ip());

        return $this->apiSuccess($u)->header('Cache-Control', 'no-store');
    }
}
