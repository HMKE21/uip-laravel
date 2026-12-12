<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Services\AccountAccessPolicyService;
use App\Support\SecurityLog;
use Illuminate\Http\Request;

/**
 * قواعد الوصول للحساب (الإعدادات ▸ الأمان والأجهزة) — شوف AccountAccessPolicyService.
 *   GET  /api/v1/auth/access-rules
 *   POST /api/v1/auth/access-rules { single_primary?, ip_mode?: off|password|all, ip_rules?: string[], add_current_ip? }  — اللي مش مبعوت مبيتغيّرش
 * الحفظ بيتمنع من جهاز مربوط بـ QR (UipPrimaryDeviceMiddleware::DENY): الجهاز الأساسي بس هو اللي بيتحكم.
 */
class AccountAccessController extends Controller
{
    public function __construct(private AccountAccessPolicyService $policy)
    {
    }

    private function ar(Request $r): bool
    {
        return $r->header('X-Locale', 'en') === 'ar';
    }

    public function show(Request $request)
    {
        return $this->apiSuccess($this->policy->forUser(
            (int) $request->attributes->get('uip_user_id'),
            (string) $request->attributes->get('uip_role'),
            $request->ip()
        ));
    }

    public function save(Request $request)
    {
        $uid = (int) $request->attributes->get('uip_user_id');
        $role = (string) $request->attributes->get('uip_role');
        $ar = $this->ar($request);

        $input = [];
        foreach (['single_primary', 'ip_mode', 'ip_rules', 'add_current_ip'] as $k) {
            if ($request->has($k)) {
                $input[$k] = $request->input($k);
            }
        }

        $res = $this->policy->save($uid, $role, $request->ip(), $input);
        if (!$res['ok']) {
            $msg = match ($res['code']) {
                'staff'            => $ar ? 'حسابات الإدارة لا تدخل بالـ QR، فلا يمكن تفعيل "جهاز أساسي واحد" عليها.' : 'Staff accounts cannot sign in by QR, so the single main device rule is not available for them.',
                'invalid_ip'       => ($ar ? 'عنوان IP غير صالح: ' : 'Invalid IP address: ') . ($res['bad'] ?? ''),
                'rules_required'   => $ar ? 'أضف عنوان IP واحدًا على الأقل قبل تفعيل القيد.' : 'Add at least one IP address before turning the restriction on.',
                'current_ip_missing' => $ar ? 'عنوانك الحالي (' . $request->ip() . ') غير موجود في القائمة، وسيُقفل عليك الحساب. أضِفه أو فعّل "أضف عنواني الحالي".' : 'Your current address (' . $request->ip() . ') is not in the list and you would lock yourself out. Add it, or tick "Add my current address".',
                'too_many'         => $ar ? 'الحد الأقصى ' . AccountAccessPolicyService::MAX_RULES . ' عنوانًا.' : 'You can add up to ' . AccountAccessPolicyService::MAX_RULES . ' addresses.',
                default            => $ar ? 'بيانات غير صالحة.' : 'Invalid input.',
            };

            return $this->apiError($msg, ['code' => $res['code']], 422);
        }

        $before = $res['before'];
        $after = $res['data'];
        SecurityLog::write('Account access rules changed', [
            'user_id'        => $uid,
            'ip'             => $request->ip(),
            'single_primary' => [$before['single_primary'], $after['single_primary']],
            'ip_mode'        => [$before['ip_mode'], $after['ip_mode']],
            'ip_rules_count' => [count($before['ip_rules']), count($after['ip_rules'])],
        ]);

        return $this->apiSuccess($after);
    }
}
