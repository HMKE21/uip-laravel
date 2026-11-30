<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenHomeService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * قسم الدين — بند 6: الرئيسية. GET /api/v1/deen/home[?date=YYYY-MM-DD]
 * الحالة العامة للقسم (إيه المتاح) + آية اليوم وذكر اليوم. ثابت لكل المستخدمين في نفس اليوم (مفيش بيانات شخصية)،
 * فبيتقدّم مع ETag. الإعدادات الشخصية على الجهاز وبتتزامن اختياريًا (مجموعات prefs / audio / prayer / adhkar / tasbih).
 */
class DeenHomeController extends Controller
{
    public function __construct(private DeenHomeService $home)
    {
    }

    public function show(Request $request): Response
    {
        $date = DeenHomeService::resolveDate($request->query('date') !== null ? (string) $request->query('date') : null);
        $etag = $this->home->version($date);
        $probe = response('')->setEtag($etag);
        $probe->headers->set('Cache-Control', 'private, max-age=1800');
        if ($probe->isNotModified($request)) {
            return $probe;
        }
        $res = $this->apiSuccess($this->home->payload($date));
        $res->header('Cache-Control', 'private, max-age=1800');
        $res->setEtag($etag);

        return $res;
    }
}
