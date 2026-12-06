<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Comms\CommConfigService;
use App\Services\Comms\CommDeliveryService;
use App\Services\Comms\CommSecurityEvents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * UIPE Communication Gateway — البند 5: استقبال تقارير التسليم (DLR) من مزوّدي الـ SMS.
 *
 *   GET|POST /api/v1/comms/dlr/{driver}/{scope}/{sig}      (من غير تسجيل دخول — بيتأمّن بتوقيع الرابط)
 *
 * الرابط الغلط/المزوّر → 403 + حدث webhook_invalid (مرة كل 10 دقايق لكل IP). التقرير السليم دايمًا 200
 * (حتى لو الرسالة مش لاقيها) عشان المزوّد ميفضلش يعيد المحاولة. مفيش بيانات أرقام بترجع في الرد.
 */
class CommsWebhookController extends Controller
{
    public function __construct(private CommDeliveryService $delivery, private CommSecurityEvents $events, private CommConfigService $config)
    {
    }

    public function receive(Request $r, string $driver, string $scope, string $sig)
    {
        if (!CommDeliveryService::verifySig($driver, $scope, $sig)) {
            return $this->reject($r, 'bad signature');
        }

        $in = $r->all();
        // Brevo/TextBee ممكن يبعتوا مصفوفة أحداث.
        $items = (isset($in[0]) && is_array($in[0])) ? array_slice($in, 0, 50) : [$in];

        if ($driver === 'twilio' && config('comms.monitoring.dlr.twilio_verify_signature')) {
            $uni = str_starts_with($scope, 'u') ? (int) substr($scope, 1) : null;
            $token = (string) ($this->config->resolve($uni)['credentials']['auth_token'] ?? '');
            $url = CommDeliveryService::callbackUrl('twilio', $scope) ?? $r->fullUrl();
            if ($token === '' || !CommDeliveryService::twilioSignatureOk($url, $r->post(), $token, (string) $r->header('X-Twilio-Signature'))) {
                return $this->reject($r, 'bad twilio signature');
            }
        }

        $events = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                array_push($events, ...CommDeliveryService::parse($driver, $item));
            }
        }
        $updated = $events ? $this->delivery->apply($driver, $scope, $events) : 0;

        return response()->json(['ok' => true, 'updated' => $updated]);
    }

    private function reject(Request $r, string $why)
    {
        $ip = substr(hash_hmac('sha256', (string) $r->ip(), (string) config('app.key')), 0, 16);
        if (Cache::add('comm_evt_webhook:' . $ip, 1, now()->addMinutes(10))) {
            $this->events->record('webhook_invalid', 'A delivery-report webhook was rejected (' . $why . ').', ['reason' => $why, 'ip' => $ip], 'warning');
        }

        return response()->json(['ok' => false, 'error' => 'Forbidden.'], 403);
    }
}
