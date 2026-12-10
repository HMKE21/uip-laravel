<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StaffAccountService;
use App\Services\StaffAuditService;
use App\Services\StaffChatOversightService;
use App\Services\StaffDelegationService;
use App\Services\StaffGovernanceService;
use Illuminate\Http\Request;

/**
 * الرقابة والحوكمة (المرحلة D — البنود 8 و9 و10).
 *
 *  سجل الموظفين (staff.audit):      GET /staff-audit/log · /export · /sessions · /integrity · POST /sessions/{id}/revoke · /accounts/{id}/revoke-sessions
 *  الاطلاع الرقابي (staff.oversight): GET /staff-oversight · POST /staff-oversight · POST /{id}/close · GET /{id}/conversations · GET /{id}/conversations/{cid}
 *  الحوكمة (staff.manage):          GET/PUT /staff-governance/settings
 *  التفويض المؤقت (staff.manage):   GET/POST/DELETE /staff-delegations/{accountId}
 */
class StaffGovernanceApiController extends Controller
{
    public function __construct(
        private StaffAccountService $accounts,
        private StaffAuditService $audit,
        private StaffChatOversightService $oversight,
        private StaffGovernanceService $governance,
        private StaffDelegationService $delegations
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
        return $this->apiError($this->locale($r) === 'ar' ? 'حسابك غير مسموح له بالرقابة على الموظفين.' : 'Your account cannot oversee staff.', ['code' => 'staff_actor_denied'], 403);
    }

    private function respond(array $res, int $okStatus = 200)
    {
        if ($res['success']) {
            return $this->apiSuccess($res['data'] ?? null, $res['message'] ?? 'OK', $okStatus, $res['meta'] ?? null);
        }
        return $this->apiError($res['message'] ?? 'Error', $res['errors'] ?? null, $res['code'] ?? 422);
    }

    private function filters(Request $r): array
    {
        return array_filter([
            'view' => $r->query('view') === 'on' ? 'on' : 'by',
            'account_id' => $r->query('account_id'), 'faculty_id' => $r->query('faculty_id'), 'job_template_id' => $r->query('job_template_id'),
            'action' => $r->query('action'), 'q' => $r->query('q'), 'from' => $r->query('from'), 'to' => $r->query('to'), 'state' => $r->query('state'),
        ], fn ($v) => $v !== null && $v !== '');
    }

    // ------------------------------------------------------------------ سجل الموظفين (8)

    public function log(Request $request)
    {
        $a = $this->actor($request);
        return $a ? $this->respond($this->audit->log($a, $this->filters($request), (int) $request->query('page', 1), (int) $request->query('per_page', 30), $this->locale($request))) : $this->denied($request);
    }

    public function export(Request $request)
    {
        $a = $this->actor($request);
        if (!$a) {
            return $this->denied($request);
        }
        $res = $this->audit->export($a, $this->filters($request), $this->locale($request), $request->ip());
        if (!$res['success']) {
            return $this->respond($res);
        }
        return response($res['data']['csv'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $res['data']['filename'] . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function sessions(Request $request)
    {
        $a = $this->actor($request);
        return $a ? $this->respond($this->audit->sessions($a, $this->filters($request), (int) $request->query('page', 1), (int) $request->query('per_page', 30), $this->locale($request))) : $this->denied($request);
    }

    public function integrity(Request $request)
    {
        $a = $this->actor($request);
        return $a ? $this->respond($this->audit->integrity($a, $this->locale($request))) : $this->denied($request);
    }

    // ------------------------------------------------------------------ تحكّم الجامعة (9)

    public function revokeSession(Request $request, $id)
    {
        $a = $this->actor($request);
        return $a ? $this->respond($this->audit->revokeSession($a, (int) $id, $this->locale($request), $request->ip())) : $this->denied($request);
    }

    public function revokeAllSessions(Request $request, $id)
    {
        $a = $this->actor($request);
        return $a ? $this->respond($this->audit->revokeAll($a, (int) $id, $this->locale($request), $request->ip())) : $this->denied($request);
    }

    public function oversightGrants(Request $request)
    {
        $a = $this->actor($request);
        return $a ? $this->respond($this->oversight->grants($a, $this->locale($request))) : $this->denied($request);
    }

    public function oversightOpen(Request $request)
    {
        $a = $this->actor($request);
        return $a ? $this->respond($this->oversight->open($a, (int) $request->input('account_id'), $request->only(['reason', 'date_from', 'date_to', 'minutes']), $this->locale($request), $request->ip()), 201) : $this->denied($request);
    }

    public function oversightClose(Request $request, $id)
    {
        $a = $this->actor($request);
        return $a ? $this->respond($this->oversight->revoke($a, (int) $id, $this->locale($request), $request->ip())) : $this->denied($request);
    }

    public function oversightConversations(Request $request, $id)
    {
        $a = $this->actor($request);
        return $a ? $this->respond($this->oversight->conversations($a, (int) $id, $this->locale($request), $request->ip())) : $this->denied($request);
    }

    public function oversightThread(Request $request, $id, $cid)
    {
        $a = $this->actor($request);
        return $a ? $this->respond($this->oversight->thread($a, (int) $id, (int) $cid, (int) $request->query('page', 1), (int) $request->query('per_page', 50), $this->locale($request), $request->ip())) : $this->denied($request);
    }

    // ------------------------------------------------------------------ الحوكمة (10)

    public function settings(Request $request)
    {
        $a = $this->actor($request);
        return $a ? $this->respond($this->governance->getSettings($a, $request->query('university_id') ? (int) $request->query('university_id') : null, $this->locale($request))) : $this->denied($request);
    }

    public function saveSettings(Request $request)
    {
        $a = $this->actor($request);
        return $a ? $this->respond($this->governance->saveSettings($a, $request->input('university_id') ? (int) $request->input('university_id') : null,
            $request->only(['password_max_age_days', 'separation_of_duties', 'mfa_finance', 'mfa_security']), $this->locale($request), $request->ip())) : $this->denied($request);
    }

    public function delegations(Request $request, $accountId)
    {
        $a = $this->actor($request);
        return $a ? $this->respond($this->delegations->list($a, (int) $accountId, $this->locale($request))) : $this->denied($request);
    }

    public function delegate(Request $request, $accountId)
    {
        $a = $this->actor($request);
        return $a ? $this->respond($this->delegations->grant($a, (int) $accountId, (array) $request->input('permissions', []), $request->input('expires_at'), $request->input('reason'), $this->locale($request), $request->ip()), 201) : $this->denied($request);
    }

    public function undelegate(Request $request, $accountId)
    {
        $a = $this->actor($request);
        return $a ? $this->respond($this->delegations->revoke($a, (int) $accountId, (string) $request->input('permission', $request->query('permission', '')), $this->locale($request), $request->ip())) : $this->denied($request);
    }
}
