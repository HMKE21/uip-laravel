<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StaffAccountService;
use App\Services\StaffJobTemplateService;
use Illuminate\Http\Request;

/**
 * حسابات الموظفين — إدارة (جامعة / كلية / أمن / أدمن / موظف مفوَّض) + حساب الموظف نفسه.
 *
 *   GET    /staff-accounts/catalog            الصلاحيات المتاحة لي + الوظائف + أنواع النطاق المسموحة
 *   GET    /staff-accounts/scope-options      الجامعات (أدمن) + الكليات والأقسام اللي أقدر أحط الموظف عليها (university_id للأدمن)
 *   GET    /staff-accounts                    قايمة (q, scope_type, faculty_id, job_template_id, status, university_id, page, per_page)
 *   POST   /staff-accounts                    إنشاء (بيرجّع الباسورد المؤقت مرة واحدة)
 *   POST   /staff-accounts/import             استيراد جماعي { rows[], defaults{}, dry_run }
 *   GET    /staff-accounts/{id}   PATCH /staff-accounts/{id}
 *   POST   /staff-accounts/{id}/status        { status: active|suspended|inactive, reason? }
 *   POST   /staff-accounts/{id}/reset-password  { password? }
 *   GET|POST /staff-accounts/jobs   PATCH|DELETE /staff-accounts/jobs/{id}   الوظائف المخصّصة
 *   GET    /staff/me                          حسابي كموظف: نطاقي ووظيفتي وصلاحياتي
 *   POST   /staff/me/password                 { current_password, password } — بيفك إجبار تغيير الباسورد
 */
class StaffAccountApiController extends Controller
{
    public function __construct(private StaffAccountService $accounts, private StaffJobTemplateService $jobs)
    {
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
        return $this->apiError($this->locale($r) === 'ar' ? 'حسابك غير مسموح له بإدارة حسابات الموظفين.' : 'Your account cannot manage staff accounts.', ['code' => 'staff_actor_denied'], 403);
    }

    private function respond(array $res, int $okStatus = 200)
    {
        if ($res['success']) {
            return $this->apiSuccess($res['data'] ?? null, $res['message'] ?? 'OK', $okStatus, $res['meta'] ?? null);
        }
        return $this->apiError($res['message'] ?? 'Error', $res['errors'] ?? null, $res['code'] ?? 422);
    }

    // ------------------------------------------------------------------ الإدارة

    public function catalog(Request $request)
    {
        $actor = $this->actor($request);
        return $actor
            ? $this->apiSuccess($this->accounts->catalog($actor, $request->query('scope_type') ?: null), 'Catalog retrieved successfully.')
            : $this->denied($request);
    }

    public function scopeOptions(Request $request)
    {
        $actor = $this->actor($request);
        return $actor
            ? $this->apiSuccess($this->accounts->scopeOptions($actor, (int) $request->query('university_id', 0)), 'Scope options retrieved successfully.')
            : $this->denied($request);
    }

    public function index(Request $request)
    {
        $actor = $this->actor($request);
        if (!$actor) {
            return $this->denied($request);
        }
        $res = $this->accounts->list($actor, $request->only(['q', 'scope_type', 'faculty_id', 'job_template_id', 'status', 'university_id']), (int) $request->query('page', 1), (int) $request->query('per_page', 25));
        return $this->apiSuccess($res['rows'], 'Staff accounts retrieved successfully.', 200, $res['meta']);
    }

    public function show(Request $request, $id)
    {
        $actor = $this->actor($request);
        return $actor ? $this->respond($this->accounts->show($actor, (int) $id)) : $this->denied($request);
    }

    public function store(Request $request)
    {
        $actor = $this->actor($request);
        return $actor ? $this->respond($this->accounts->create($actor, $request->all(), $this->locale($request), $request->ip()), 201) : $this->denied($request);
    }

    public function update(Request $request, $id)
    {
        $actor = $this->actor($request);
        return $actor ? $this->respond($this->accounts->update($actor, (int) $id, $request->all(), $this->locale($request), $request->ip())) : $this->denied($request);
    }

    public function status(Request $request, $id)
    {
        $actor = $this->actor($request);
        return $actor
            ? $this->respond($this->accounts->setStatus($actor, (int) $id, (string) $request->input('status', ''), $request->input('reason'), $this->locale($request), $request->ip()))
            : $this->denied($request);
    }

    public function resetPassword(Request $request, $id)
    {
        $actor = $this->actor($request);
        return $actor
            ? $this->respond($this->accounts->resetPassword($actor, (int) $id, $request->input('password'), $this->locale($request), $request->ip()))
            : $this->denied($request);
    }

    public function import(Request $request)
    {
        $actor = $this->actor($request);
        if (!$actor) {
            return $this->denied($request);
        }
        return $this->respond($this->accounts->import(
            $actor, (array) $request->input('rows', []), (array) $request->input('defaults', []),
            filter_var($request->input('dry_run', true), FILTER_VALIDATE_BOOLEAN), $this->locale($request), $request->ip()
        ));
    }

    // ------------------------------------------------------------------ الوظائف

    public function jobs(Request $request)
    {
        $actor = $this->actor($request);
        return $actor ? $this->apiSuccess($this->accounts->visibleTemplates($actor), 'Jobs retrieved successfully.') : $this->denied($request);
    }

    public function jobStore(Request $request)
    {
        $actor = $this->actor($request);
        return $actor ? $this->respond($this->jobs->create($actor, $request->all(), $this->locale($request), $request->ip()), 201) : $this->denied($request);
    }

    public function jobUpdate(Request $request, $id)
    {
        $actor = $this->actor($request);
        return $actor ? $this->respond($this->jobs->update($actor, (int) $id, $request->all(), $this->locale($request), $request->ip())) : $this->denied($request);
    }

    public function jobDestroy(Request $request, $id)
    {
        $actor = $this->actor($request);
        return $actor ? $this->respond($this->jobs->delete($actor, (int) $id, $this->locale($request), $request->ip())) : $this->denied($request);
    }

    // ------------------------------------------------------------------ الموظف نفسه

    public function me(Request $request)
    {
        $p = $this->accounts->profile((int) $request->attributes->get('uip_user_id'), $this->locale($request));
        return $p ? $this->apiSuccess($p, 'Staff profile retrieved successfully.')->header('Cache-Control', 'no-store')
            : $this->apiError('This account is not a staff account.', ['code' => 'not_staff'], 404);
    }

    public function changePassword(Request $request)
    {
        $data = $request->validate(['current_password' => 'required|string|max:255', 'password' => 'required|string|max:255']);
        return $this->respond($this->accounts->changeOwnPassword(
            (int) $request->attributes->get('uip_user_id'), $data['current_password'], $data['password'], $this->locale($request), $request->ip()
        ));
    }
}
