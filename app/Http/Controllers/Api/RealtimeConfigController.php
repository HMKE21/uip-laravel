<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Realtime\RealtimeCredentials;
use App\Services\Realtime\RealtimeManager;
use App\Services\Tenancy\TenantContext;
use App\Support\PlatformPolicy;
use Illuminate\Http\Request;

/**
 * GET /api/v1/realtime/config — PUBLIC connection info for the WebSocket providers (Reverb / Pusher).
 *
 * Why this exists: the browser used to read VITE_REVERB_* at BUILD time. When those were missing on Vercel the
 * client silently fell back to `wss://<frontend-host>:8080` (a Vercel domain has no WebSocket server) and every
 * meeting / live update failed. Now the API tells the browser where to connect, so no frontend rebuild is needed.
 *
 * بند 4:
 *  - 'providers' : قايمة مرتبة (primary ثم backup) حسب وضع التشغيل. 'active' = أولهم.
 *  - 'enabled/key/host/port/scheme' فوق: بيانات Reverb زي ما هي، عشان الفرونت الحالي يفضل شغال لحد بند 7.
 *
 * Only PUBLIC values are returned — never a secret or an app id.
 *
 * أمان: الـ key والـ host مش بيترجّعوا لأي حد من الإنترنت. لازم Bearer صالح (route: uip.auth.optional).
 * الزائر غير المسجّل بياخد { enabled:false } + channel_prefix بس. الضيف في اجتماع بياخد بيانات الاتصال من
 * GET meetings/{uuid}/realtime (محمية بـ guest_token) مش من هنا.
 * ملحوظة صريحة: المتصفح لازم يعرف الـ key والـ host عشان يفتح الـ WebSocket، فهو هيظهر لأي مستخدم مسجّل في تبويب WS.
 * ده مفتاح عام by design (زي Pusher key)؛ الحماية الحقيقية في الـ secret وتوقيع realtime/auth لكل قناة خاصة.
 */
class RealtimeConfigController extends Controller
{
    public function show(Request $request)
    {
        // أمان (طبقة 2): لو التشفير شغّال على المنصة، الـ key والـ host ما بيتسلّموش إلا لكلاينت عمل handshake
        // (الرد بيتشفّر AES-GCM في UipResponseEncryptionMiddleware). curl/سكربت/أداة سحب بتاخد رد فاضي.
        // لو الأدمن قفل التشفير (Platform Policy) بنرجع للسلوك العادي: مستخدم مسجّل فقط.
        $mustBeEncrypted = PlatformPolicy::encryptionOn();
        $encrypted = (bool) $request->attributes->get('uip_enc_active', false);

        if ($request->attributes->get('uip_user_id') === null || ($mustBeEncrypted && !$encrypted)) {
            return response()->json([
                'enabled'        => false,
                'providers'      => [],
                'channel_prefix' => TenantContext::channelPrefix(),
            ])->header('Cache-Control', 'private, no-store')->header('Vary', 'Authorization, X-Tenant-Domain', false);
        }

        $reverb = RealtimeCredentials::publicConfig(RealtimeManager::REVERB);
        $opts = (array) config('broadcasting.connections.reverb.options', []);
        $scheme = strtolower((string) ($opts['scheme'] ?? 'https')) === 'http' ? 'http' : 'https';

        $providers = [];
        foreach (RealtimeManager::clientProviders() as $name) {
            $entry = RealtimeCredentials::publicConfig($name);
            if ($entry === null) {
                continue;
            }
            $entry['role'] = $providers === [] ? 'primary' : 'backup';
            $providers[] = $entry;
        }

        return response()->json([
            'enabled' => $reverb !== null,
            'key'     => (string) config('broadcasting.connections.reverb.key'),
            'host'    => $reverb['host'] ?? '',
            'port'    => $reverb['port'] ?? (int) ($opts['port'] ?? ($scheme === 'https' ? 443 : 80)),
            'scheme'  => $reverb['scheme'] ?? $scheme,
            'mode'      => RealtimeManager::settings()['mode'],
            'active'    => $providers[0]['name'] ?? null,
            'providers' => $providers,
            // الخطوة 5: بادئة أسماء القنوات للعميل ('t5.' أو ''). الفرونت: Echo.private(prefix + 'App.Models.User.' + id).
            'channel_prefix' => TenantContext::channelPrefix(),
            // مدة قصيرة: لو حصل failover المتصفح لازم يعرف بسرعة. الـ Vary: X-Tenant-Domain بيتحط في UipCorsMiddleware.
        ])->header('Cache-Control', 'private, max-age=15')
          ->header('Vary', 'Authorization, X-Tenant-Domain', false);
    }
}
