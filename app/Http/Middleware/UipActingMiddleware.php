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
 * موظف مقيّد بقسم/أقسام (الإصلاح): بقى بيشتغل على شغله (الكروت، رسوم الكروت، الطلاب) من غير ما يتقفل عليه كل حاجة.
 * التضييق بالقسم بيتفرض هنا مركزيًا وبشكل صارم:
 *   - القوائم (الكروت/الطلاب/الرسوم): فلتر الأقسام بيتحط غصب على الريكوست (حتى لو الموظف بعت فلتر تاني).
 *   - أي حاجة على طالب أو كارت بعينه: لازم الطالب يكون في أقسام الموظف وإلا 403 outside_department.
 *   - العمليات الجماعية: بالمعرّفات بس بعد التحقق منها واحد واحد (وعملية «كل الناقصين» مقفولة لأنها مش بتتفلتر بالقسم).
 *   - أي مسار تاني مش متغطى بالتضييق = بيتقفل بدل ما يوسّع الصلاحية بالغلط (403 scope_not_supported).
 * نطاق الأمن/المنصة، أو أكتر من كلية، لسه بيتقفل (التضييق بيتعمل لكل موديول لوحده).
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
        $deptIds = array_values(array_unique(array_map('intval', (array) ($scope['departmentIds'] ?? []))));
        $universityId = (int) ($scope['universityId'] ?? 0);

        if (!in_array($type, ['university', 'faculty'], true) || $universityId < 1) {
            return $this->deny('This page is not available for your scope yet (platform or security scope).', 'scope_not_supported');
        }

        // موظف مقيّد بأقسام: الأقسام لازم تتبع كلية واحدة (دي كليته). لو نطاقه جامعة من غير كلية نحدد الكلية من أقسامه.
        if ($deptIds) {
            $deptFaculties = DB::table('departments as d')->join('faculties as f', 'f.id', '=', 'd.faculty_id')
                ->whereIn('d.id', $deptIds)->where('f.university_id', $universityId)->pluck('d.faculty_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
            if (!$deptFaculties || count($deptFaculties) > 1) {
                return $this->deny('Your departments belong to more than one faculty. Ask your administrator to split the account.', 'scope_not_supported');
            }
            if ($type === 'university') {
                if ($facultyIds && $facultyIds !== $deptFaculties) {
                    return $this->deny('This page is not available for your scope yet (more than one faculty).', 'scope_not_supported');
                }
                $facultyIds = $deptFaculties;
            } elseif ((int) ($scope['facultyId'] ?? 0) !== $deptFaculties[0]) {
                return $this->deny('Your departments are outside your faculty. Contact your administrator.', 'scope_not_supported');
            }
        }

        $ownerUserId = null;
        if ($type === 'faculty' || count($facultyIds) === 1) {
            $facultyId = $type === 'faculty' ? (int) ($scope['facultyId'] ?? 0) : (int) $facultyIds[0];
            if ($facultyId < 1 || ($type === 'faculty' && count((array) ($scope['facultyIds'] ?? [])) > 1)) {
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

        if ($deptIds) {
            if ($denied = $this->enforceDepartments($request, $deptIds)) {
                return $denied;
            }
            $request->attributes->set('uip_staff_department_ids', $deptIds);
        }

        $request->attributes->set('uip_original_role', 'employee');
        $request->attributes->set('uip_actor_user_id', $employeeId);
        $request->attributes->set('uip_acting_for', $ownerUserId);
        $request->attributes->set('uip_role', $type === 'faculty' || count($facultyIds) === 1 ? 'faculty' : 'university');
        $request->attributes->set('uip_user_id', $ownerUserId);

        return $next($request);
    }

    // ------------------------------------------------------------------ التضييق بالأقسام

    /** null = مسموح (والفلاتر اتحطت غصب)، غير كده رد الرفض. */
    private function enforceDepartments(Request $request, array $deptIds)
    {
        $path = trim((string) $request->path(), '/');
        $path = preg_replace('#^api/(?:v\d+/)?#', '', $path);
        $method = strtoupper($request->method());
        $seg = $path === '' ? [] : explode('/', $path);
        $root = $seg[0] ?? '';
        $rest = array_slice($seg, 1);
        $n = count($rest);

        if ($root === 'students') {
            if ($n === 0 && $method === 'GET') {
                return $this->forceFilter($request, $deptIds);
            }
            if ($n === 1 && $rest[0] === 'facets' && $method === 'GET') {
                return $this->forceFilter($request, $deptIds);
            }
            if ($n === 1 && $rest[0] === 'ids' && $method === 'POST') {
                return $this->forceFilter($request, $deptIds);
            }
            if ($n >= 1 && ctype_digit($rest[0]) && $method === 'GET' && ($n === 1 || ($n === 2 && $rest[1] === 'file'))) {
                return $this->studentsInDepartments([(int) $rest[0]], $deptIds);
            }
            return $this->outside();
        }

        if ($root === 'id-cards') {
            if ($n === 0 && $method === 'GET') {
                return $this->forceFilter($request, $deptIds);
            }
            if ($n === 1 && $rest[0] === 'fees' && $method === 'GET') {
                return null; // IdCardApiController::fees بيقرا uip_staff_department_ids ويفلتر بيها
            }
            if ($n === 1 && $rest[0] === 'settings' && $method === 'GET') {
                return null; // إعدادات الكارت للقراءة بس (مفيهاش بيانات طلاب)
            }
            if ($n === 2 && $rest[0] === 'student' && ctype_digit($rest[1]) && $method === 'GET') {
                return $this->studentsInDepartments([(int) $rest[1]], $deptIds);
            }
            if ($n === 3 && $rest[0] === 'student' && ctype_digit($rest[1]) && $rest[2] === 'request' && $method === 'POST') {
                return $this->studentsInDepartments([(int) $rest[1]], $deptIds);
            }
            if ($n === 2 && ctype_digit($rest[0]) && (($rest[1] === 'preview' && $method === 'GET') || ($rest[1] === 'void' && $method === 'POST'))) {
                return $this->cardsInDepartments([(int) $rest[0]], $deptIds);
            }
            if ($n === 1 && in_array($rest[0], ['bulk-issue', 'prepare'], true) && $method === 'POST') {
                if ($request->boolean('all_needing')) {
                    return $this->deny('Bulk issue for «all needing cards» is not available with a department-limited account. Select students from the list.', 'department_bulk_not_allowed');
                }
                $ids = array_values(array_filter(array_map('intval', (array) $request->input('student_ids', []))));
                if (!$ids) {
                    return $this->deny('Select at least one student.', 'department_bulk_not_allowed');
                }
                return $this->studentsInDepartments($ids, $deptIds);
            }
            if ($n === 1 && $rest[0] === 'print' && $method === 'POST') {
                $ids = array_values(array_filter(array_map('intval', (array) $request->input('card_ids', []))));
                return $ids ? $this->cardsInDepartments($ids, $deptIds) : $this->outside();
            }
            return $this->outside();
        }

        return $this->outside();
    }

    /** فلتر الأقسام غصب: بيمسح أي فلتر قسم بعته الموظف ويحط أقسامه. */
    private function forceFilter(Request $request, array $deptIds)
    {
        $filters = $request->input('filters');
        $filters = is_array($filters) ? $filters : [];
        unset($filters['department'], $filters['department_id']);
        $filters['department_ids'] = $deptIds;
        $request->merge(['filters' => $filters, 'department_ids' => $deptIds, 'department_id' => null, 'department' => null]);
        // لو الموظف طلب أقسام نفسه جوه أقسامه بنسيبها، غير كده بتتطبق أقسامه كلها (الفلتر الأوسع اتمسح فوق).
        return null;
    }

    private function studentsInDepartments(array $studentIds, array $deptIds)
    {
        $studentIds = array_values(array_unique($studentIds));
        $ok = DB::table('students')->whereIn('id', $studentIds)->whereIn('department_id', $deptIds)->count();
        return $ok === count($studentIds) ? null : $this->deny('This student is outside your departments.', 'outside_department');
    }

    private function cardsInDepartments(array $cardIds, array $deptIds)
    {
        $cardIds = array_values(array_unique($cardIds));
        $ok = DB::table('student_id_cards as c')->join('students as s', 's.id', '=', 'c.student_id')
            ->whereIn('c.id', $cardIds)->whereIn('s.department_id', $deptIds)->count();
        return $ok === count($cardIds) ? null : $this->deny('This card is outside your departments.', 'outside_department');
    }

    private function outside()
    {
        return $this->deny('This page is not available for a department-limited account yet. You can request access from the page.', 'scope_not_supported');
    }

    private function deny(string $message, string $code)
    {
        return response()->json(['success' => false, 'message' => $message, 'data' => null, 'errors' => ['code' => $code], 'meta' => (object) []], 403);
    }
}
