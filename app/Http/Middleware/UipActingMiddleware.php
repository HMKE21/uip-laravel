<?php

namespace App\Http\Middleware;

use App\Services\StaffAccountService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * تفويض الموظف (role=employee) على شاشات الجامعة/الكلية الموجودة من غير ما نكرر الكنترولرز (نفس فكرة uip.staff_alias بتاعة المشرف).
 *
 * بيتحط بعد uip.auth و uip.staff:<صلاحية> (الأخير هو اللي بيفحص الصلاحية وحالة الحساب والباسورد المؤقت). لو الدور مش employee بيعدّي زي ما هو.
 *
 * للموظف بيحوّل الريكوست لحساب «صاحب النطاق»:
 *   - نطاق جامعة كاملة            → حساب الجامعة (universities.user_id)
 *   - نطاق كلية (أو جامعة مقيّدة بكلية واحدة) → حساب الكلية (faculties.user_id)
 * فالكنترولرز اللي بتحدد النطاق من (uip_role, uip_user_id) بتشتغل زي ما هي وبتشوف بيانات النطاق ده بس.
 * الأصل بيتحفظ في: uip_original_role = employee، uip_actor_user_id = id الموظف نفسه.
 * AuditLogService::record() بيسجّل الإجراء باسم الموظف (مش حساب الجامعة) ويكتب إنه بيشتغل بالنيابة عن مين.
 *
 * بيقفل (403 scope_not_supported) بدل ما يوسّع الصلاحية بالغلط: نطاق مقيّد بأكتر من كلية، أو بأقسام، أو نطاق أمن/منصة،
 * أو كلية/جامعة ملهاش حساب مرتبط. التضييق بالأقسام/عدة كليات بيتعمل لكل موديول لوحده في دفعات جاية.
 */
class UipActingMiddleware
{
    public function __construct(private StaffAccountService $accounts)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        if ((string) $request->attributes->get('uip_role') !== 'employee') {
            return $next($request);
        }
        $employeeId = (int) $request->attributes->get('uip_user_id');
        $scope = $request->attributes->get('uip_staff_scope') ?: $this->accounts->scopeFor($employeeId);
        if (!$scope || ($scope['status'] ?? '') !== 'active') {
            return $this->deny('Your staff account is not active. Contact your administrator.', 'staff_account_inactive');
        }

        $type = (string) ($scope['scopeType'] ?? '');
        $facultyIds = (array) ($scope['facultyIds'] ?? []);
        $deptIds = (array) ($scope['departmentIds'] ?? []);
        $universityId = (int) ($scope['universityId'] ?? 0);

        if (!in_array($type, ['university', 'faculty'], true) || $universityId < 1 || $deptIds) {
            return $this->deny('This page is not available for your scope yet (department-level or platform scope).', 'scope_not_supported');
        }

        $ownerUserId = null;
        if ($type === 'faculty' || count($facultyIds) === 1) {
            $facultyId = $type === 'faculty' ? (int) ($scope['facultyId'] ?? 0) : (int) $facultyIds[0];
            if ($facultyId < 1 || ($type === 'faculty' && count($facultyIds) > 1)) {
                return $this->deny('This page is not available for your scope yet (more than one faculty).', 'scope_not_supported');
            }
            $ownerUserId = (int) DB::table('faculties')->where('id', $facultyId)->where('university_id', $universityId)->value('user_id');
        } elseif (!$facultyIds) {
            $ownerUserId = (int) DB::table('universities')->where('id', $universityId)->value('user_id');
        } else {
            return $this->deny('This page is not available for your scope yet (more than one faculty).', 'scope_not_supported');
        }
        if ($ownerUserId < 1) {
            return $this->deny('The faculty or university of your scope has no linked account yet. Contact your administrator.', 'scope_not_supported');
        }

        $request->attributes->set('uip_original_role', 'employee');
        $request->attributes->set('uip_actor_user_id', $employeeId);
        $request->attributes->set('uip_acting_for', $ownerUserId);
        $request->attributes->set('uip_role', $type === 'faculty' || count($facultyIds) === 1 ? 'faculty' : 'university');
        $request->attributes->set('uip_user_id', $ownerUserId);

        return $next($request);
    }

    private function deny(string $message, string $code)
    {
        return response()->json(['success' => false, 'message' => $message, 'data' => null, 'errors' => ['code' => $code], 'meta' => (object) []], 403);
    }
}
