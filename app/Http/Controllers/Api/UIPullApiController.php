<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DriveAdminSettings;
use App\Services\UIPullBinary;
use App\Services\UIPullService;
use App\Support\UIPullException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * UIPull — تحميل فيديو/صوت/صورة من لينك إلى "جهازي" (My PC). التحميلات بتتحفظ في ملفات الطالب نفسها، فبتخضع لنفس
 * قواعد My PC: الدور المسموح + حالة الحساب (active/readonly/blocked) + مفتاح الأدمن (DriveAdminSettings::denial).
 *
 *   GET  /uipull/config    الميزة شغالة؟ الأداة جاهزة؟ الحصة المتبقية للطالب + الحدود (حجم/مدة)
 *   POST /uipull/analyze   {url}  => عنوان + صورة مصغّرة + مدة + الأنواع المتاحة (فيديو بجودات / صوت / صورة)
 *
 * (التحميل الفعلي ومتابعة التقدم والسجل = البند 3 و4.)
 */
class UIPullApiController extends Controller
{
    public function __construct(private UIPullService $svc, private UIPullBinary $binary)
    {
    }

    /** نفس فحص My PC: null = مسموح. */
    private function deny(Request $request, bool $write = false)
    {
        $d = DriveAdminSettings::denial((int) $request->attributes->get('uip_user_id'), (string) $request->attributes->get('uip_role'), $write);

        return $d ? $this->apiError($d[0], ['code' => $d[2]], $d[1]) : null;
    }

    public function config(Request $request)
    {
        if ($r = $this->deny($request)) {
            return $r;
        }
        $uid = (int) $request->attributes->get('uip_user_id');

        $ready = $this->binary->available();
        // نسخة الأداة بتتخزّن 10 دقايق: تشغيل process في كل فتحة صفحة تكلفة ملهاش لازمة.
        $version = $ready ? Cache::remember('uipull:ytdlp_version', now()->addMinutes(10), fn () => $this->binary->version()) : null;

        return $this->apiSuccess([
            'enabled'  => (bool) config('uipull.enabled'),
            'tool'     => [
                'ready'        => $ready,
                'auto_install' => (bool) config('uipull.auto_install'),
                'version'      => $version,
            ],
            'quota'    => $this->svc->quota($uid),
            'folder'   => (string) config('uipull.folder'),
            'audio_formats'  => array_values((array) config('uipull.audio_formats')),
            'audio_bitrates' => array_values((array) config('uipull.audio_bitrates')),
        ]);
    }

    public function analyze(Request $request)
    {
        if ($r = $this->deny($request)) {
            return $r;
        }
        $data = $request->validate(['url' => ['required', 'string', 'max:2000']]);
        $uid = (int) $request->attributes->get('uip_user_id');

        try {
            $result = $this->svc->analyze((string) $data['url']);
        } catch (UIPullException $e) {
            return $this->apiError($e->getMessage(), ['code' => $e->errorCode()], $e->httpStatus());
        }

        return $this->apiSuccess($result + ['quota' => $this->svc->quota($uid)]);
    }
}
