<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StaffAccessRequestService;
use App\Services\StaffAccountService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * طلبات صلاحية الموظفين + تفضيلات الموظف الشخصية.
 *
 *  موظف:   POST /staff/me/access-requests   { permission | kind=scope, page_path?, page_label?, reason? }
 *          GET  /staff/me/access-requests   طلباتي وحالتها
 *          POST /staff/me/access-requests/{id}/cancel
 *          GET|PUT /staff/me/preferences    تفضيلاتي (إخفاء عناصر القائمة، الإشعارات)
 *  جهة مسؤولة (جامعة/كلية/أمن/أدمن/موظف مفوَّض staff.manage):
 *          GET  /staff-access-requests      صندوق الطلبات (status, page, per_page)
 *          POST /staff-access-requests/{id}/decision  { decision: approve|reject, note?, days? }
 */
class StaffAccessRequestApiController extends Controller
{
    /** العناصر اللي الموظف يقدر يخفيها من قايمته (خدمات اختيارية؛ شغله الأساسي مش منها). */
    public const HIDEABLE = ['deen', 'mypc', 'forms', 'feed', 'network', 'smart_forms', 'drive', 'mail'];
    public const NOTIFY_KEYS = ['access_requests', 'announcements', 'messages', 'meetings'];

    public function __construct(private StaffAccessRequestService $requests, private StaffAccountService $accounts)
    {
    }

    private function locale(Request $r): string
    {
        return $r->header('X-Locale', $r->input('locale', 'ar')) === 'en' ? 'en' : 'ar';
    }

    private function respond(array $res, int $okStatus = 200)
    {
        if ($res['success']) {
            return $this->apiSuccess($res['data'] ?? null, $res['message'] ?? 'OK', $okStatus, $res['meta'] ?? null);
        }
        return $this->apiError($res['message'] ?? 'Error', $res['errors'] ?? null, $res['code'] ?? 422);
    }

    // ------------------------------------------------------------------ الموظف

    public function create(Request $request)
    {
        $data = $request->validate([
            'kind' => 'nullable|in:permission,scope', 'permission' => 'nullable|string|max:100', 'page_path' => 'nullable|string|max:190',
            'page_label' => 'nullable|string|max:120', 'reason' => 'nullable|string|max:500',
        ]);
        return $this->respond($this->requests->create((int) $request->attributes->get('uip_user_id'), $data, $this->locale($request), $request->ip()), 201);
    }

    public function mine(Request $request)
    {
        return $this->apiSuccess($this->requests->mine((int) $request->attributes->get('uip_user_id')), 'Requests retrieved successfully.')->header('Cache-Control', 'no-store');
    }

    public function cancel(Request $request, $id)
    {
        return $this->respond($this->requests->cancel((int) $request->attributes->get('uip_user_id'), (int) $id, $this->locale($request)));
    }

    public function preferences(Request $request)
    {
        return $this->apiSuccess($this->loadPrefs((int) $request->attributes->get('uip_user_id')), 'Preferences retrieved successfully.')->header('Cache-Control', 'no-store');
    }

    public function savePreferences(Request $request)
    {
        $request->validate([
            'hidden' => 'nullable|array|max:20', 'hidden.*' => 'string|in:' . implode(',', self::HIDEABLE),
            'notify' => 'nullable|array', 'notify.*' => 'boolean',
        ]);
        $uid = (int) $request->attributes->get('uip_user_id');
        if (!Schema::hasTable('staff_preferences')) {
            return $this->apiError('Preferences are not available yet.', ['code' => 'not_ready'], 503);
        }
        $cur = $this->loadPrefs($uid);
        if ($request->has('hidden')) {
            $cur['hidden'] = array_values(array_unique(array_map('strval', (array) $request->input('hidden', []))));
        }
        if ($request->has('notify')) {
            foreach (self::NOTIFY_KEYS as $k) {
                if (array_key_exists($k, (array) $request->input('notify'))) {
                    $cur['notify'][$k] = (bool) $request->input("notify.$k");
                }
            }
        }
        DB::table('staff_preferences')->updateOrInsert(['user_id' => $uid], ['data' => json_encode($cur, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        return $this->apiSuccess($cur, $this->locale($request) === 'ar' ? 'تم حفظ تفضيلاتك.' : 'Preferences saved.');
    }

    private function loadPrefs(int $uid): array
    {
        $def = ['hidden' => [], 'notify' => array_fill_keys(self::NOTIFY_KEYS, true), 'hideable' => self::HIDEABLE];
        if (!Schema::hasTable('staff_preferences')) {
            return $def;
        }
        $raw = DB::table('staff_preferences')->where('user_id', $uid)->value('data');
        $d = $raw ? (json_decode($raw, true) ?: []) : [];
        return [
            'hidden' => array_values(array_intersect((array) ($d['hidden'] ?? []), self::HIDEABLE)),
            'notify' => array_merge($def['notify'], array_map('boolval', (array) ($d['notify'] ?? []))),
            'hideable' => self::HIDEABLE,
        ];
    }

    // ------------------------------------------------------------------ الجهة المسؤولة

    private function actor(Request $r): ?array
    {
        return $this->accounts->actor((int) $r->attributes->get('uip_user_id'), (string) $r->attributes->get('uip_role'));
    }

    public function inbox(Request $request)
    {
        $actor = $this->actor($request);
        if (!$actor) {
            return $this->apiError('Your account cannot review access requests.', ['code' => 'staff_actor_denied'], 403);
        }
        $res = $this->requests->inbox($actor, $request->only(['status']), (int) $request->query('page', 1), (int) $request->query('per_page', 25));
        return $this->apiSuccess($res['rows'], 'Access requests retrieved successfully.', 200, $res['meta']);
    }

    public function decide(Request $request, $id)
    {
        $actor = $this->actor($request);
        if (!$actor) {
            return $this->apiError('Your account cannot review access requests.', ['code' => 'staff_actor_denied'], 403);
        }
        $data = $request->validate(['decision' => 'required|in:approve,reject', 'note' => 'nullable|string|max:300', 'days' => 'nullable|integer|min:1|max:365']);
        return $this->respond($this->requests->decide($actor, (int) $id, $data['decision'], $data['note'] ?? null, isset($data['days']) ? (int) $data['days'] : null, $this->locale($request), $request->ip()));
    }
}
