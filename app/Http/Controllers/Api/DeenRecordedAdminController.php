<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenRecordedService;
use App\Services\Deen\DeenReviewException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * قسم الدين — إدارة الحلقات المسجّلة (سلاسل دروس من يوتيوب). /api/v1/deen/recorded-admin/*
 * القراءة: deen.manage أو deen.review. أي تعديل: deen.manage (محدّدة على الـ routes).
 * الكنترولر بيتحقق من شكل المدخلات بس؛ المنطق والتحقق من يوتيوب في DeenRecordedService.
 */
class DeenRecordedAdminController extends Controller
{
    private const SERIES_RULES = [
        'title'        => 'sometimes|nullable|string|max:400',
        'speaker_name' => 'sometimes|nullable|string|max:400',
        'speaker_bio'  => 'sometimes|nullable|string|max:5000',
        'description'  => 'sometimes|nullable|string|max:8000',
        'category'     => 'sometimes|string|max:24',
        'level'        => 'sometimes|string|max:16',
        'language'     => 'sometimes|string|max:8',
        'cover_url'    => 'sometimes|nullable|string|max:600',
        'featured'     => 'sometimes|boolean',
        'sort_order'   => 'sometimes|integer|min:0|max:100000',
    ];

    public function __construct(private DeenRecordedService $svc)
    {
    }

    private function actor(Request $request): ?int
    {
        return (int) $request->attributes->get('uip_user_id') ?: null;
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

    private function seriesInput(Request $request): array
    {
        return $request->only(array_keys(self::SERIES_RULES));
    }

    // ------------------------------------------------------------------ السلاسل

    public function overview(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->svc->overview());
    }

    public function index(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'filter' => 'nullable|string|max:16', 'q' => 'nullable|string|max:120', 'category' => 'nullable|string|max:24',
            'page' => 'nullable|integer|min:1|max:10000', 'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->svc->listAdmin($request->query()));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->run(fn () => $this->svc->showAdmin($id));
    }

    public function store(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), self::SERIES_RULES);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->svc->createSeries($this->seriesInput($request), $this->actor($request), $request->ip()), 'Created', 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), self::SERIES_RULES);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->svc->updateSeries($id, $this->seriesInput($request), $this->actor($request), $request->ip()));
    }

    /** publish | unpublish | archive | restore (القيد على الـ route). */
    public function action(Request $request, int $id, string $action): JsonResponse
    {
        return $this->run(fn () => $this->svc->transitionSeries($id, $action, $this->actor($request), $request->ip()));
    }

    // ------------------------------------------------------------------ الدروس

    /** معاينة روابط (عنوان/قناة/صالح؟) من غير ما تتحفظ. body: { urls: [..], series_id?: int } */
    public function preview(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'urls' => 'required|array|min:1|max:100', 'urls.*' => 'required|string|max:500', 'series_id' => 'nullable|integer|min:1',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->svc->previewVideos($request->input('urls'), $request->input('series_id') ? (int) $request->input('series_id') : null));
    }

    /** إضافة دروس. body: { urls: [..] } أو { items: [{url, title?, description?, start_seconds?, end_seconds?, status?}] } */
    public function addLessons(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'urls'                => 'required_without:items|array|min:1|max:50',
            'urls.*'              => 'required|string|max:500',
            'items'               => 'required_without:urls|array|min:1|max:50',
            'items.*.url'         => 'required|string|max:500',
            'items.*.title'       => 'nullable|string|max:600',
            'items.*.description' => 'nullable|string|max:5000',
            'items.*.start_seconds' => 'nullable|integer|min:0|max:172800',
            'items.*.end_seconds' => 'nullable|integer|min:1|max:172800',
            'items.*.status'      => 'nullable|in:published,hidden',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        $items = $request->has('items')
            ? (array) $request->input('items')
            : array_map(fn ($u) => ['url' => $u], (array) $request->input('urls'));

        return $this->run(fn () => $this->svc->addLessons($id, array_values($items), $this->actor($request), $request->ip()), 'OK', 201);
    }

    /**
     * إضافة حلقة واحدة مباشرة (من غير سلسلة جاهزة). body: { url, title?, description?, speaker_name?, category?, level?, language?,
     * cover_url?, start_seconds?, end_seconds?, publish?: bool (الافتراضي true), series_id? (لو عايزها داخل سلسلة موجودة) }
     */
    public function quickAdd(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'url'           => 'required|string|max:500',
            'title'         => 'nullable|string|max:600',
            'description'   => 'nullable|string|max:5000',
            'speaker_name'  => 'nullable|string|max:400',
            'speaker_bio'   => 'nullable|string|max:5000',
            'category'      => 'nullable|string|max:24',
            'level'         => 'nullable|string|max:16',
            'language'      => 'nullable|string|max:8',
            'cover_url'     => 'nullable|string|max:600',
            'featured'      => 'nullable|boolean',
            'start_seconds' => 'nullable|integer|min:0|max:172800',
            'end_seconds'   => 'nullable|integer|min:1|max:172800',
            'series_id'     => 'nullable|integer|min:1',
            'publish'       => 'nullable|boolean',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        $in = $request->only(['url', 'title', 'description', 'speaker_name', 'speaker_bio', 'category', 'level', 'language', 'cover_url', 'featured', 'start_seconds', 'end_seconds', 'series_id', 'publish']);

        return $this->run(fn () => $this->svc->quickAddLesson($in, $this->actor($request), $request->ip()), 'Created', 201);
    }

    /** استيراد قائمة تشغيل لسلسلة موجودة. body: { playlist_url } */
    public function importIntoSeries(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), ['playlist_url' => 'required|string|max:500']);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->svc->importPlaylist($id, (string) $request->input('playlist_url'), [], $this->actor($request), $request->ip()), 'OK', 201);
    }

    /** استيراد قائمة تشغيل كسلسلة جديدة (draft). body: { playlist_url } + أي حقول سلسلة (بتغلب على عنوان القائمة/اسم القناة). */
    public function importNewSeries(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), ['playlist_url' => 'required|string|max:500'] + self::SERIES_RULES);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        $data = array_filter($this->seriesInput($request), fn ($x) => $x !== null && $x !== '');

        return $this->run(fn () => $this->svc->importPlaylist(null, (string) $request->input('playlist_url'), $data, $this->actor($request), $request->ip()), 'OK', 201);
    }

    public function updateLesson(Request $request, int $id, int $lessonId): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'title' => 'sometimes|nullable|string|max:600', 'description' => 'sometimes|nullable|string|max:5000',
            'status' => 'sometimes|in:published,hidden',
            'duration_seconds' => 'sometimes|nullable|integer|min:1|max:172800',
            'start_seconds' => 'sometimes|nullable|integer|min:0|max:172800', 'end_seconds' => 'sometimes|nullable|integer|min:1|max:172800',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->svc->updateLesson($id, $lessonId, $request->only(['title', 'description', 'status', 'duration_seconds', 'start_seconds', 'end_seconds']), $this->actor($request), $request->ip()));
    }

    public function removeLesson(Request $request, int $id, int $lessonId): JsonResponse
    {
        return $this->run(fn () => $this->svc->removeLesson($id, $lessonId, $this->actor($request), $request->ip()));
    }

    /** body: { order: [lessonId, ...] } — كل دروس السلسلة بالترتيب الجديد. */
    public function reorder(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), ['order' => 'required|array|min:1|max:300', 'order.*' => 'required|integer|min:1']);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->svc->reorderLessons($id, (array) $request->input('order'), $this->actor($request), $request->ip()));
    }
}
