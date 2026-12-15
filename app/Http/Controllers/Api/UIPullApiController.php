<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DriveAdminSettings;
use App\Services\UIPullAdminSettings;
use App\Services\UIPullBinary;
use App\Services\UIPullJobService;
use App\Services\UIPullLogins;
use App\Services\UIPullService;
use App\Support\DriveException;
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
 *   GET    /uipull/jobs             سجل تحميلات الطالب + الحصة
 *   POST   /uipull/jobs             {url, kind: video|audio|image|file|subtitle, quality?, format?, item?}  => يبدأ تحميل في الخلفية (202)
 *                                   format: للفيديو الحاوية (mp4|mkv|webm)، للصوت الصيغة، للترجمة كود اللغة
 *   POST   /uipull/jobs/batch       {kind: auto|video|audio|image|file, quality?, format?, items: [{url, title?, thumbnail?, duration_sec?}]}
 *                                   تحميل جماعي (قايمة تشغيل / عدة روابط) من غير تحليل مسبق (202)
 *   GET    /uipull/jobs/{id}        حالة تحميل واحد (للـ polling لو الـ websocket مش شغّال)
 *   POST   /uipull/jobs/{id}/cancel يلغي تحميل شغّال
 *   POST   /uipull/jobs/{id}/retry  يعيد تحميل فاشل/ملغي (بيتحسب من الحصة)
 *   DELETE /uipull/jobs/{id}        يمسح صف من السجل (مش الملف في جهازي)
 *   DELETE /uipull/jobs             يمسح كل المنتهي من السجل
 *
 * التقدّم لحظي عن طريق الـ websocket (topic 'uipull').
 */
class UIPullApiController extends Controller
{
    public function __construct(private UIPullService $svc, private UIPullBinary $binary, private UIPullJobService $jobs)
    {
    }

    /**
     * نفس فحص My PC، وبعده فحص UIPull نفسه (الأدمن قفله / الدور مش مسموح / المستخدم ممنوع): null = مسموح.
     * `config` بتعدّي فحص UIPull عشان تقدر ترجّع للواجهة سبب القفل بدل خطأ عام.
     */
    private function deny(Request $request, bool $write = false, bool $uipull = true)
    {
        $uid = (int) $request->attributes->get('uip_user_id');
        $role = (string) $request->attributes->get('uip_role');
        $d = DriveAdminSettings::denial($uid, $role, $write);
        if (!$d && $uipull) {
            $d = UIPullAdminSettings::denial($uid, $role);
        }

        return $d ? $this->apiError($d[0], ['code' => $d[2]], $d[1]) : null;
    }

    public function config(Request $request)
    {
        if ($r = $this->deny($request, false, false)) {
            return $r;
        }
        $uid = (int) $request->attributes->get('uip_user_id');
        $den = UIPullAdminSettings::denial($uid, (string) $request->attributes->get('uip_role'));

        $ready = $this->binary->available();
        // نسخة الأداة بتتخزّن 10 دقايق: تشغيل process في كل فتحة صفحة تكلفة ملهاش لازمة.
        $version = $ready ? Cache::remember('uipull:ytdlp_version', now()->addMinutes(10), fn () => $this->binary->version()) : null;

        return $this->apiSuccess([
            'enabled'  => $den === null && (bool) config('uipull.enabled'),
            'denied'   => $den ? ['code' => $den[2], 'message' => $den[0]] : null,
            'tool'     => [
                'ready'        => $ready,
                'auto_install' => (bool) config('uipull.auto_install'),
                'version'      => $version,
            ],
            'quota'    => $this->svc->quota($uid),
            'folder'   => (string) config('uipull.folder'),
            'audio_formats'  => array_values((array) config('uipull.audio_formats')),
            'audio_lossless' => array_values((array) config('uipull.audio_lossless')),
            'audio_bitrates' => array_values((array) config('uipull.audio_bitrates')),
            'video_containers' => array_values((array) config('uipull.video_containers')),
            'batch_max'      => (int) config('uipull.batch_max', 50),
            'playlists'      => (bool) config('uipull.playlists', true),
        ]);
    }

    public function analyze(Request $request)
    {
        if ($r = $this->deny($request)) {
            return $r;
        }
        $data = $request->validate(['url' => ['required', 'string', 'max:2000']]);
        $uid = (int) $request->attributes->get('uip_user_id');

        UIPullLogins::as($uid); // حساب المنصة الشخصي بتاع المستخدم (لو رابطه) بيتجرّب الأول في التحليل
        try {
            $result = $this->svc->analyze((string) $data['url'], $uid);
        } catch (UIPullException $e) {
            return $this->apiError($e->getMessage(), ['code' => $e->errorCode()], $e->httpStatus());
        } finally {
            UIPullLogins::as(null);
        }

        return $this->apiSuccess($result + ['quota' => $this->svc->quota($uid)]);
    }

    // ───────────────────────── التحميل والسجل (بند 3 + 4) ─────────────────────────

    public function jobs(Request $request)
    {
        if ($r = $this->deny($request)) {
            return $r;
        }
        $uid = (int) $request->attributes->get('uip_user_id');

        return $this->apiSuccess([
            'jobs'  => $this->jobs->listFor($uid, (int) $request->query('limit', 50)),
            'quota' => $this->svc->quota($uid),
        ]);
    }

    public function show(Request $request, int $id)
    {
        if ($r = $this->deny($request)) {
            return $r;
        }
        $uid = (int) $request->attributes->get('uip_user_id');
        try {
            return $this->apiSuccess($this->jobs->present($this->jobs->find($uid, $id)));
        } catch (UIPullException $e) {
            return $this->fail($e);
        }
    }

    public function store(Request $request)
    {
        if ($r = $this->deny($request, true)) {
            return $r;
        }
        $data = $request->validate([
            'url'     => ['required', 'string', 'max:2000'],
            'kind'    => ['required', 'string', 'in:video,audio,image,file,subtitle'],
            'quality' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'format'  => ['nullable', 'string', 'max:8'],
            'item'    => ['nullable', 'string', 'max:2000'], // kind=file: رابط الملف المختار من قايمة التحليل
        ]);
        $uid = (int) $request->attributes->get('uip_user_id');

        try {
            $job = $this->jobs->create($uid, $data);
        } catch (UIPullException $e) {
            return $this->fail($e);
        } catch (DriveException $e) {
            return $this->apiError($e->getMessage(), ['code' => 'drive'], $e->getCode() ?: 422);
        }

        return $this->apiSuccess([
            'job'   => $this->jobs->present($job),
            'quota' => $this->svc->quota($uid),
        ], 'أُضيف إلى قائمة الانتظار.', 202);
    }

    /** تحميل جماعي: قايمة تشغيل أو عدة روابط. الرد بيرجع فورًا والتحميل بيحصل في الخلفية، وبيتنفّذ منه max_active في وقت واحد. */
    public function batch(Request $request)
    {
        if ($r = $this->deny($request, true)) {
            return $r;
        }
        $data = $request->validate([
            'kind'                  => ['required', 'string', 'in:auto,video,audio,image,file'],
            'quality'               => ['nullable', 'integer', 'min:0', 'max:10000'],
            'format'                => ['nullable', 'string', 'max:8'],
            'items'                 => ['required', 'array', 'min:1', 'max:200'],
            'items.*.url'           => ['required', 'string', 'max:2000'],
            'items.*.title'         => ['nullable', 'string', 'max:300'],
            'items.*.thumbnail'     => ['nullable', 'string', 'max:2000'],
            'items.*.duration_sec'  => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ]);
        $uid = (int) $request->attributes->get('uip_user_id');

        try {
            $res = $this->jobs->createBatch($uid, (array) $data['items'], (string) $data['kind'], isset($data['quality']) ? (int) $data['quality'] : null, isset($data['format']) ? (string) $data['format'] : null);
        } catch (UIPullException $e) {
            return $this->fail($e);
        } catch (DriveException $e) {
            return $this->apiError($e->getMessage(), ['code' => 'drive'], $e->getCode() ?: 422);
        }

        if ($res['jobs'] === [] && $res['failed'] !== []) { // كل الروابط مرفوضة: خطأ واضح بدل نجاح فاضي
            return $this->apiError($res['failed'][0]['reason'], ['code' => 'invalid_url', 'failed' => $res['failed']], 422);
        }

        return $this->apiSuccess($res + ['quota' => $this->svc->quota($uid)], 'أُضيفت إلى قائمة الانتظار.', 202);
    }

    public function cancel(Request $request, int $id)
    {
        if ($r = $this->deny($request)) {
            return $r;
        }
        $uid = (int) $request->attributes->get('uip_user_id');
        try {
            return $this->apiSuccess($this->jobs->present($this->jobs->cancel($uid, $id)), 'أُلغي التحميل.');
        } catch (UIPullException $e) {
            return $this->fail($e);
        }
    }

    public function retry(Request $request, int $id)
    {
        if ($r = $this->deny($request, true)) {
            return $r;
        }
        $uid = (int) $request->attributes->get('uip_user_id');
        try {
            $job = $this->jobs->retry($uid, $id);
        } catch (UIPullException $e) {
            return $this->fail($e);
        } catch (DriveException $e) {
            return $this->apiError($e->getMessage(), ['code' => 'drive'], $e->getCode() ?: 422);
        }

        return $this->apiSuccess(['job' => $this->jobs->present($job), 'quota' => $this->svc->quota($uid)], 'أُضيف إلى قائمة الانتظار.', 202);
    }

    public function destroy(Request $request, int $id)
    {
        if ($r = $this->deny($request)) {
            return $r;
        }
        $uid = (int) $request->attributes->get('uip_user_id');
        try {
            $this->jobs->remove($uid, $id);
        } catch (UIPullException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess(null, 'حُذف من السجل.');
    }

    public function clear(Request $request)
    {
        if ($r = $this->deny($request)) {
            return $r;
        }
        $uid = (int) $request->attributes->get('uip_user_id');

        return $this->apiSuccess(['removed' => $this->jobs->clearFinished($uid)], 'حُذف السجل.');
    }

    private function fail(UIPullException $e)
    {
        return $this->apiError($e->getMessage(), ['code' => $e->errorCode()], $e->httpStatus());
    }
}
