<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenReminderCatalog;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * قسم الدين — F4: كتالوج التذكيرات. GET /api/v1/deen/reminders/catalog
 * ثابت لكل المستخدمين (مفيش أي بيانات شخصية ولا استعلام داتا بيز) فبيتقدّم مع ETag و Cache-Control،
 * والتذكيرات نفسها (اللي اتفعّل منها وإمتى) بتتجدول على الجهاز بس ومبتوصلش للسيرفر.
 */
class DeenReminderController extends Controller
{
    public function catalog(Request $request): Response
    {
        $catalog = DeenReminderCatalog::fromConfig();
        $res = $this->apiSuccess($catalog->toArray());
        $res->header('Cache-Control', 'private, max-age=' . max(60, (int) config('deen.cache_ttl', 3600)));
        $res->setEtag($catalog->version());
        $res->isNotModified($request);

        return $res;
    }
}
