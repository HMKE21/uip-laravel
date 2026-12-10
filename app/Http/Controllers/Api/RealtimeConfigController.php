<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Realtime\RealtimeCredentials;
use App\Services\Realtime\RealtimeManager;
use App\Services\Tenancy\TenantContext;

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
 */
class RealtimeConfigController extends Controller
{
    public function show()
    {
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
        ])->header('Cache-Control', 'public, max-age=15');
    }
}
