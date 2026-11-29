<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AnonymizerDetectionService;
use Illuminate\Http\Request;

/**
 * GET /api/v1/network-status — عام (من غير auth) ومستثنى من UipAnonymizerBlockMiddleware.
 *
 * الفرونت (AnonymizerGate) بينادي عليه أول ما المنصة تفتح عشان يعرف لو الاتصال الحالي VPN / Proxy / Tor،
 * فيعرض صفحة "الحظر" بدل ما يفتح المنصة. بيرجّع allowed + الأسباب بس (مش الـ IP ولا تفاصيل المزوّدين).
 */
class NetworkStatusController extends Controller
{
    public function __construct(private AnonymizerDetectionService $detector)
    {
    }

    public function show(Request $request)
    {
        $ar = $request->header('X-Locale', 'en') === 'ar';
        $verdict = $this->detector->check((string) $request->ip());
        $allowed = !$verdict['blocked'];

        return response()->json([
            'success' => true,
            'message' => $allowed ? 'OK' : ($ar ? 'الاتصال الحالي غير مسموح.' : 'This connection is not allowed.'),
            'data'    => [
                'allowed' => $allowed,
                'reasons' => $verdict['reasons'],
            ],
            'meta'    => (object) [],
        ])->header('Cache-Control', 'no-store');
    }
}
