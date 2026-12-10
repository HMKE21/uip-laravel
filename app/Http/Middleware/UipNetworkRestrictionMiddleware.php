<?php

namespace App\Http\Middleware;

use App\Services\NetworkAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * IP Restrictions + Country Restrictions + blocked_ips (Security > Policies > Network access).
 *
 * بتتطبق على كل ريكوست /api/* (مش اللوجين بس) بنفس فلسفة UipDeviceRestrictionMiddleware، فأي IP أو دولة ممنوعة
 * بتتردّ 403 قبل ما توصل لأي controller. القرار نفسه في NetworkAccessService (مشترك مع UipGlobalNetworkGuardMiddleware
 * اللي بيغطّي المسارات اللي برّه /api/*).
 *
 * مستثنى بس: OPTIONS (CORS preflight)، GET /api/v1/device-status (الفرونت بيسأل بيه "أنا محظور؟")، وwebhooks سيرفر-لسيرفر
 * المحمية بتوكن (Brevo / Telegram). مفيش أي استثناء تاني.
 *
 * الدولة المجهولة: في "سماح فقط" بتتحظر دايمًا (شوف CountryRestrictionPolicyService). IP فاضي/مش مفهوم تحت سياسة شغّالة بيتحظر.
 * الترتيب: بعد UipTrustedClientIpMiddleware (عشان $request->ip() والدولة الموقّعة يبقوا الحقيقيين) وبعد Cors.
 */
class UipNetworkRestrictionMiddleware
{
    public function __construct(private NetworkAccessService $access)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('OPTIONS') || $request->is('api/v1/device-status', 'api/v1/mail/webhooks/*', 'api/v1/bot/telegram/webhook', 'api/v1/bot/telegram/chat-webhook', 'api/v1/billing/paymob/webhook')) { // webhooks: سيرفر مش متصفح، ومحمي بتوكن
            return $next($request);
        }

        $edge = $request->attributes->get('uip_edge_country');
        $denial = $this->access->denial((string) $request->ip(), is_string($edge) ? $edge : null);
        if ($denial === null) {
            return $next($request);
        }

        $ar = $request->header('X-Locale', 'en') === 'ar';

        return response()->json([
            'success' => false,
            'message' => $ar ? $denial['message_ar'] : $denial['message_en'],
            'data'    => $denial['data'],
            'errors'  => ['code' => $denial['code']],
            'meta'    => (object) [],
        ], 403)->header('Cache-Control', 'no-store');
    }
}
