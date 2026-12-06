<?php

namespace App\Http\Middleware;

use App\Services\PermissionService;
use App\Services\StaffAccountService;
use App\Services\StaffGovernanceService;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;

/**
 * بوابة الموظف (المرحلة A — البند 4). لازم بعد uip.auth.
 *
 *   ->middleware(['uip.auth', 'uip.staff'])                         // موظف نشط بس
 *   ->middleware(['uip.auth', 'uip.staff:idcards.view'])            // وعنده الصلاحية دي
 *   ->middleware(['uip.auth', 'uip.staff:idcards.view,idcards.issue'])  // أي واحدة منهم تكفي
 *   ->middleware(['uip.auth', 'uip.staff:@pending_ok'])             // يعدّي حتى لو لسه لازم يغيّر الباسورد (me / change-password بس)
 *
 * بيشتغل على role=employee بس. باقي الأدوار (جامعة/كلية/أدمن…) بتعدّي منه زي ما هي وبتتفحص بالـ role بتاعها جوّه الكنترولر،
 * فنفس الـ route يخدم الجامعة والكلية والموظف من غير تكرار. وأي دور مش متغطى في الكنترولر (زي employee) بيتقفل بشكل افتراضي.
 *
 * للموظف بيتحقق من:
 *   1) حسابه موجود ونشط (الموقوف/المعطّل = 403 staff_account_inactive) — وبيتفحص في كل ريكوست فالإيقاف بيسري فورًا.
 *   2) مش لازم يغيّر الباسورد المؤقت (403 password_change_required) إلا لو الـ route متعلّم @pending_ok.
 *   3) عنده واحدة من الصلاحيات المطلوبة (403 permission_denied) — الصلاحيات من وظيفته + الاستثناءات، لحظيًا.
 * وبيحط $request->attributes: uip_staff_scope (نفس مصفوفة StaffAccountService::scopeFor) عشان الكنترولرز تقيّد بياناتها بالنطاق.
 */
class UipStaffMiddleware
{
    public function __construct(private StaffAccountService $accounts, private PermissionService $permissions)
    {
    }

    public function handle(Request $request, Closure $next, string ...$rules)
    {
        if ((string) $request->attributes->get('uip_role') !== 'employee') {
            return $next($request);
        }
        $userId = (int) $request->attributes->get('uip_user_id');

        $pendingOk = false;
        $required = [];
        foreach ($rules as $rule) {
            foreach (explode(',', $rule) as $r) {
                $r = trim($r);
                if ($r === '@pending_ok') {
                    $pendingOk = true;
                } elseif ($r !== '') {
                    $required[] = $r;
                }
            }
        }

        $scope = $this->accounts->scopeFor($userId);
        if (!$scope || $scope['status'] !== 'active') {
            return $this->deny('Your staff account is not active. Contact your administrator.', 403, 'staff_account_inactive');
        }

        if (!$pendingOk && (int) DB::table('users')->where('id', $userId)->value('must_change_password') === 1) {
            return $this->deny('You must change your temporary password before continuing.', 403, 'password_change_required');
        }

        // سياسة عمر الباسورد (الحوكمة): باسورد عدّى الحد = نفس شاشة تغيير الباسورد.
        if (!$pendingOk && StaffGovernanceService::tablesReady() && ($age = StaffGovernanceService::passwordExpiredDays($userId, $scope['universityId'])) !== null) {
            return $this->deny('Your password is ' . $age . ' days old and has expired. Please set a new one.', 403, 'password_change_required');
        }

        if ($required) {
            $allowed = false;
            foreach ($required as $slug) {
                if ($this->permissions->userHasPermission($userId, $slug)) {
                    $allowed = true;
                    break;
                }
            }
            if (!$allowed) {
                return $this->deny('Your job does not include this permission. Ask your administrator.', 403, 'permission_denied', $required[0]);
            }
        }

        $request->attributes->set('uip_staff_scope', $scope);
        $this->accounts->touch($scope['accountId']);

        return $next($request);
    }

    private function deny(string $message, int $status, string $code, ?string $permission = null)
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'data'    => null,
            'errors'  => array_filter(['code' => $code, 'permission' => $permission], fn ($v) => $v !== null),
            'meta'    => (object) [],
        ], $status);
    }
}
