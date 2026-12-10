<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Realtime\HealthStore;
use App\Services\Realtime\RealtimeManager;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Request;

/**
 * POST /api/v1/realtime/health-report — تقرير المتصفح عن اتصاله بمزوّد الـ realtime (خطة Pusher الاحتياطي، بند 5).
 *
 * السيرفر لوحده مش بيشوف مشاكل شبكة المستخدم (مثلاً دومين Reverb محجوب عند ناس كتير)، فالمتصفح بيبلّغ:
 *   provider      : reverb | pusher
 *   ok            : الاتصال نجح ولا لأ
 *   handshake_ms  : وقت الـ handshake (اختياري)
 *   reason        : timeout | auth | network | other (لو فشل)
 *
 * صوت واحد لكل مستخدم في الدقيقة (آخر تقرير بيكسب) — فمستخدم واحد ما يقدرش يقلب القرار لوحده، والقرار
 * (بند 6) بيشترط عدد أدنى من المستخدمين المختلفين. الـ reporter بيتخزن hash بس (tenant + user).
 */
class RealtimeHealthReportController extends Controller
{
    private const REASONS = ['timeout', 'auth', 'network', 'other'];

    public function store(Request $request)
    {
        $uid = (int) $request->attributes->get('uip_user_id');
        if (!$uid) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $provider = strtolower(trim((string) $request->input('provider', '')));
        if (!in_array($provider, RealtimeManager::PROVIDERS, true)) {
            return response()->json(['message' => 'Unknown provider.'], 422);
        }

        $ok = filter_var($request->input('ok'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($ok === null) {
            return response()->json(['message' => 'ok must be boolean.'], 422);
        }

        $ms = $request->input('handshake_ms');
        $handshake = is_numeric($ms) ? max(0, min(120000, (int) $ms)) : null;

        $reason = null;
        if (!$ok) {
            $r = strtolower(trim((string) $request->input('reason', 'other')));
            $reason = in_array($r, self::REASONS, true) ? $r : 'other';
        }

        // نفس رقم المستخدم عند عملاء مختلفين = أشخاص مختلفين، فالـ tenant داخل الـ hash.
        HealthStore::clientReport($provider, (TenantContext::id() ?? 0) . ':' . $uid, $ok, $handshake, $reason);

        return response()->noContent();
    }
}
