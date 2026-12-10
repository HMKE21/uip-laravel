<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenComplaintService;
use App\Services\Deen\DeenReviewException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * قسم الدين — الشكاوى والبلاغات (جهة المشتكي). /api/v1/deen/complaints/*
 * مفتوح للزوار من غير حساب (DeenPublicAccess). لو الطلب معاه توكن صالح بنعرّف صاحبه، بس مبنحفظش هويته إلا لو اختار يظهر نفسه (identify=1).
 *
 * الحماية: rate limit على الـ routes + بصمة IP مشفّرة وحد يومي/ساعي في السيرفس + honeypot (حقل website لازم يفضل فاضي)
 * + أقل وقت لتعبئة الفورم (started_at). الشكل (multipart): fields[surah]=2 ، links[]=https://… ، files[]=… .
 */
class DeenComplaintController extends Controller
{
    public function __construct(private DeenComplaintService $complaints)
    {
    }

    private function run(callable $fn, string $message = 'OK', int $status = 200): JsonResponse
    {
        try {
            return $this->apiSuccess($fn(), $message, $status)->header('Cache-Control', 'no-store');
        } catch (DeenReviewException $e) {
            return $this->apiError($e->getMessage(), ['code' => $e->errorCode], $e->httpStatus);
        }
    }

    private function invalid(\Illuminate\Contracts\Validation\Validator $v): JsonResponse
    {
        return $this->apiError($v->errors()->first(), $v->errors()->toArray(), 422);
    }

    /**
     * بصمة الجهاز لمنع الإساءة: IP + المتصفح + اللغة (زي AppServiceProvider). لو الـ IP الحقيقي مش واصل من البروكسي (UIP_PROXY_SECRET)
     * مبيبقاش كل الزوار على نفس الـ bucket. السيرفس بيشفّرها (HMAC) ومبيحفظش IP خام.
     */
    private function fingerprint(Request $request): string
    {
        return implode('|', [(string) $request->ip(), (string) $request->userAgent(), (string) $request->header('Accept-Language', '')]);
    }

    /** GET /meta — القوالب والحقول والحدود (للفورم). */
    public function meta(Request $request): JsonResponse
    {
        return $this->apiSuccess($this->complaints->meta())->header('Cache-Control', 'public, max-age=300');
    }

    /** POST / — تقديم شكوى. */
    public function store(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'template'         => 'required|string|max:32',
            'priority'         => 'nullable|string|in:normal,urgent',
            'title'            => 'required|string|max:400',
            'description'      => 'required|string|max:20000',
            'fields'           => 'nullable|array',
            'links'            => 'nullable|array|max:20',
            'links.*'          => 'nullable|string|max:500',
            'page_url'         => 'nullable|string|max:400',
            'locale'           => 'nullable|string|in:ar,en',
            'reporter_name'    => 'nullable|string|max:400',
            'reporter_email'   => 'nullable|string|max:400',
            'reporter_contact' => 'nullable|string|max:400',
            'identify'         => 'nullable|boolean',
            'website'          => 'nullable|string|max:200',   // honeypot
            'started_at'       => 'nullable|integer',          // ms (Date.now()) وقت فتح الفورم
            'files'            => 'nullable|array|max:20',
            'files.*'          => 'file',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        // honeypot: بوت. بنرد برد "ناجح" شكلاً من غير ما نحفظ حاجة عشان ميعرفش إنه اتكشف.
        if (trim((string) $request->input('website', '')) !== '') {
            return $this->apiSuccess(['code' => 'DC-' . strtoupper(substr(bin2hex(random_bytes(5)), 0, 8)), 'status' => 'new', 'priority' => 'normal', 'anonymous' => true], 'Received', 201);
        }
        $started = (int) $request->input('started_at', 0);
        $minFill = (int) config('deen_complaints.limits.min_fill_seconds', 4);
        if ($started > 0 && (time() - intdiv($started, 1000)) < $minFill) {
            return $this->apiError('انتظر بضع ثوانٍ أثناء كتابة الشكوى ثم أرسلها.', ['code' => 'too_fast'], 429);
        }

        $in = $request->only(['template', 'priority', 'title', 'description', 'fields', 'links', 'page_url', 'locale', 'reporter_name', 'reporter_email', 'reporter_contact']);
        $in['identify'] = $request->boolean('identify');
        $viewerId = (int) $request->attributes->get('uip_user_id') ?: null;

        return $this->run(fn () => $this->complaints->submit($in, (array) $request->file('files', []), $viewerId, $this->fingerprint($request)), 'Received', 201);
    }

    /** GET /track/{code} — حالة الشكوى والردود العامة. */
    public function track(Request $request, string $code): JsonResponse
    {
        return $this->run(fn () => $this->complaints->track($code));
    }

    /** POST /track/{code}/reply — رد المشتكي (توضيح) مع مرفقات اختيارية. */
    public function reply(Request $request, string $code): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'body'    => 'required|string|max:20000',
            'files'   => 'nullable|array|max:20',
            'files.*' => 'file',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->complaints->reporterReply($code, (string) $request->input('body'), (array) $request->file('files', [])), 'Sent', 201);
    }
}
