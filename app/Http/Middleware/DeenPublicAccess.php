<?php

namespace App\Http\Middleware;

use App\Services\UipJwtService;
use Closure;
use Illuminate\Http\Request;

/**
 * بوابة محتوى قسم الدين المفتوح للزوار (المصحف، الأذكار، المواقيت، الحديث، المكتبة، الحلقات المسجّلة للمشاهدة…).
 *
 * - DEEN_PUBLIC=true (الافتراضي): الطلب بيعدّي من غير تسجيل دخول. المحتوى كله ثابت ومفيهوش بيانات مستخدم.
 *   لو الطلب معاه توكن صالح، بنعرّف صاحبه (uip_user_id) بس عشان الأجزاء اللي بتخصه (زي علامات تقدّم المشاهدة في الحلقات المسجّلة)
 *   تشتغل زي ما هي — من غير بوابات الحساب (جامعة/2FA…) لأن المحتوى العام مش بيحتاجها. توكن بايظ أو منتهي = زائر عادي، مش 401.
 * - DEEN_PUBLIC=false: بيرجع للسلوك القديم بالظبط (uip.auth ثم صلاحية deen.use)، فالزائر ياخد 401.
 *
 * بوابة الميزة للعملاء المعزولين (TenantFeatureGate على prefix `deen`) بتفضل شغّالة قبل الميدلوير ده في الحالتين.
 * اللي بيخص حساب شخص (المزامنة، الخصوصية، الحلقات المباشرة، تقدّم المشاهدة، المراجعة والإدارة) مش بيعدّي من هنا أبدًا.
 */
class DeenPublicAccess
{
    public function handle(Request $request, Closure $next)
    {
        if ((bool) config('deen.public', true)) {
            $this->identify($request);

            return $next($request);
        }

        return app(UipAuthMiddleware::class)->handle(
            $request,
            fn (Request $r) => app(UipPermissionMiddleware::class)->handle($r, $next, 'deen.use')
        );
    }

    /** تعريف اختياري: توكن صالح وجلسته شغّالة → uip_user_id. أي مشكلة → زائر. */
    private function identify(Request $request): void
    {
        $header = (string) $request->header('Authorization', '');
        if (!str_starts_with($header, 'Bearer ')) {
            return;
        }
        try {
            $claims = UipJwtService::decodeAccess(substr($header, 7));
            if (!$claims || !isset($claims['sub'])) {
                return;
            }
            $sid = isset($claims['sid']) ? (int) $claims['sid'] : 0;
            if ($sid && !app(\App\Services\UserSessionService::class)->isActive($sid)) {
                return;
            }
            $request->attributes->set('uip_user_id', (int) $claims['sub']);
            $request->attributes->set('uip_role', (string) ($claims['role'] ?? ''));
        } catch (\Throwable $e) {
            // a visitor: nothing to identify
        }
    }
}
