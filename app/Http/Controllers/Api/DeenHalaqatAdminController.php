<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenHalaqatReviewService;
use App\Services\Deen\DeenReviewException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * قسم الدين — بند 14: إدارة ومراجعة الحلقات. /api/v1/deen/halaqat-admin/*
 * القراءة: deen.manage أو deen.review. الاعتماد/الرفض/الإيقاف: deen.review. إعادة الفتح: deen.manage (كلها محدّدة على الـ routes).
 */
class DeenHalaqatAdminController extends Controller
{
    public function __construct(private DeenHalaqatReviewService $review)
    {
    }

    private function actor(Request $request): ?int
    {
        return (int) $request->attributes->get('uip_user_id') ?: null;
    }

    private function run(callable $fn, string $message = 'OK'): JsonResponse
    {
        try {
            return $this->apiSuccess($fn(), $message)->header('Cache-Control', 'no-store');
        } catch (DeenReviewException $e) {
            return $this->apiError($e->getMessage(), ['code' => $e->errorCode], $e->httpStatus);
        }
    }

    /** @return array<string,mixed>|JsonResponse */
    private function listQuery(Request $request, array $extra = [])
    {
        $v = Validator::make($request->query(), [
            'filter' => 'nullable|string|max:16', 'q' => 'nullable|string|max:120',
            'page' => 'nullable|integer|min:1|max:10000', 'per_page' => 'nullable|integer|min:1|max:100',
        ] + $extra);
        if ($v->fails()) {
            return $this->apiError($v->errors()->first(), $v->errors()->toArray(), 422);
        }

        return $request->query();
    }

    private function noteOf(Request $request)
    {
        $note = $request->input('note');
        if ($note !== null && !is_string($note)) {
            return $this->apiError('Invalid note.', ['note' => ['must be text']], 422);
        }

        return $note;
    }

    public function overview(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->review->overview());
    }

    // ------------------------------------------------------------------ المعلّمون

    public function teachers(Request $request): JsonResponse
    {
        $q = $this->listQuery($request);
        if ($q instanceof JsonResponse) {
            return $q;
        }

        return $this->run(fn () => $this->review->teachers($q));
    }

    public function teacher(Request $request, int $id): JsonResponse
    {
        return $this->run(fn () => $this->review->showTeacher($id));
    }

    public function teacherAction(Request $request, int $id, string $action): JsonResponse
    {
        $note = $this->noteOf($request);
        if ($note instanceof JsonResponse) {
            return $note;
        }

        return $this->run(fn () => $this->review->transitionTeacher($id, $action, $this->actor($request), $note, $request->ip()));
    }

    // ------------------------------------------------------------------ الحلقات

    public function halaqat(Request $request): JsonResponse
    {
        $q = $this->listQuery($request);
        if ($q instanceof JsonResponse) {
            return $q;
        }

        return $this->run(fn () => $this->review->halaqat($q));
    }

    public function halaqa(Request $request, int $id): JsonResponse
    {
        return $this->run(fn () => $this->review->showHalaqa($id));
    }

    public function halaqaAction(Request $request, int $id, string $action): JsonResponse
    {
        $note = $this->noteOf($request);
        if ($note instanceof JsonResponse) {
            return $note;
        }

        return $this->run(fn () => $this->review->transitionHalaqa($id, $action, $this->actor($request), $note, $request->ip()));
    }

    // ------------------------------------------------------------------ السجل والبلاغات

    public function revisions(Request $request): JsonResponse
    {
        $q = $this->listQuery($request, ['subject_type' => 'nullable|string|in:halaqa,teacher']);
        if ($q instanceof JsonResponse) {
            return $q;
        }

        return $this->run(fn () => $this->review->recentRevisions($q));
    }

    public function reports(Request $request): JsonResponse
    {
        $q = $this->listQuery($request, ['status' => 'nullable|string|in:open,closed,all', 'target_type' => 'nullable|string|in:halaqa,teacher']);
        if ($q instanceof JsonResponse) {
            return $q;
        }

        return $this->run(fn () => $this->review->reports($q));
    }

    public function closeReport(Request $request, int $id): JsonResponse
    {
        $res = $request->input('resolution');
        if ($res !== null && !is_string($res)) {
            return $this->apiError('Invalid resolution.', ['resolution' => ['must be text']], 422);
        }

        return $this->run(fn () => $this->review->closeReport($id, $this->actor($request), $res, $request->ip()));
    }
}
