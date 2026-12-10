<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StaffAccountService;
use App\Services\StaffDashboardService;
use App\Services\StaffServicePolicyService;
use Illuminate\Http\Request;

/**
 * خدمات الموظف وداشبورده (المرحلة C — البندين 6 و7).
 *
 *   GET  /staff-services/{type}/{id}        القيود المخزّنة على موضوع (university|faculty|job|account) + القيود السارية لو موظف
 *   PUT  /staff-services/{type}/{id}        { service, mode: blocked|read_only|allow, reason? }
 *   GET  /staff-dashboard/team              داشبورد المدير على فريقه (status, faculty_id, job_template_id)
 *   GET  /staff-dashboard/accounts/{id}     داشبورد موظف بعينه — قراءة فقط ومتسجّل في السجل
 *   GET  /staff/me/dashboard                داشبوردي كموظف
 *   GET  /staff/me/services                 الخدمات المقيّدة عليّ (الواجهة تخفي المقفول)
 */
class StaffServicesApiController extends Controller
{
    public function __construct(
        private StaffAccountService $accounts,
        private StaffServicePolicyService $policies,
        private StaffDashboardService $dashboards
    ) {
    }

    private function locale(Request $r): string
    {
        return $r->header('X-Locale', $r->input('locale', 'ar')) === 'en' ? 'en' : 'ar';
    }

    private function actor(Request $r): ?array
    {
        return $this->accounts->actor((int) $r->attributes->get('uip_user_id'), (string) $r->attributes->get('uip_role'));
    }

    private function denied(Request $r)
    {
        return $this->apiError($this->locale($r) === 'ar' ? 'حسابك غير مسموح له بإدارة خدمات الموظفين.' : 'Your account cannot manage staff services.', ['code' => 'staff_actor_denied'], 403);
    }

    private function respond(array $res, int $okStatus = 200)
    {
        if ($res['success']) {
            return $this->apiSuccess($res['data'] ?? null, $res['message'] ?? 'OK', $okStatus, $res['meta'] ?? null);
        }
        return $this->apiError($res['message'] ?? 'Error', $res['errors'] ?? null, $res['code'] ?? 422);
    }

    // ------------------------------------------------------------------ سياسات الخدمات

    public function show(Request $request, string $type, $id)
    {
        $actor = $this->actor($request);
        return $actor ? $this->respond($this->policies->forSubject($actor, $type, (int) $id, $this->locale($request))) : $this->denied($request);
    }

    public function set(Request $request, string $type, $id)
    {
        $actor = $this->actor($request);
        if (!$actor) {
            return $this->denied($request);
        }
        $data = $request->validate([
            'service' => 'required|string|max:40',
            'mode' => 'required|string|max:20',
            'reason' => 'nullable|string|max:255',
        ]);
        return $this->respond($this->policies->setRule($actor, $type, (int) $id, $data['service'], $data['mode'], $data['reason'] ?? null, $this->locale($request), $request->ip()));
    }

    // ------------------------------------------------------------------ الداشبورد

    public function team(Request $request)
    {
        $actor = $this->actor($request);
        return $actor
            ? $this->apiSuccess($this->dashboards->team($actor, $request->only(['status', 'faculty_id', 'job_template_id'])), 'Team dashboard retrieved successfully.')
            : $this->denied($request);
    }

    public function account(Request $request, $id)
    {
        $actor = $this->actor($request);
        return $actor ? $this->respond($this->dashboards->ofAccount($actor, (int) $id, $this->locale($request), $request->ip())) : $this->denied($request);
    }

    // ------------------------------------------------------------------ للموظف نفسه

    public function myDashboard(Request $request)
    {
        $d = $this->dashboards->own((int) $request->attributes->get('uip_user_id'));
        return $d ? $this->apiSuccess($d, 'Dashboard retrieved successfully.')->header('Cache-Control', 'no-store')
            : $this->apiError('This account is not a staff account.', ['code' => 'not_staff'], 404);
    }

    public function myServices(Request $request)
    {
        return $this->apiSuccess($this->policies->mine((int) $request->attributes->get('uip_user_id')), 'Services retrieved successfully.')
            ->header('Cache-Control', 'no-store');
    }
}
