<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenRecordedSocialService;
use App\Services\Deen\DeenReviewException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * قسم الدين — إعجابات وتعليقات الحلقات المسجّلة.
 *   المستخدم : /api/v1/deen/recorded/lessons/{id}/social (قراءة مفتوحة للزوار) + الكتابة لمستخدم مسجّل (deen.use).
 *   الإدارة  : /api/v1/deen/recorded-admin/interactions/* (deen.manage أو deen.review، محدّدة على الـ routes).
 * الكنترولر بيتحقق من شكل المدخلات بس؛ المنطق في DeenRecordedSocialService.
 */
class DeenRecordedSocialController extends Controller
{
    public function __construct(private DeenRecordedSocialService $svc)
    {
    }

    private function uid(Request $request): int
    {
        return (int) $request->attributes->get('uip_user_id');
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

    // ------------------------------------------------------------------ المستخدم

    /** إعجابات + تعليقات الدرس (صفحة واحدة). ?page=1 */
    public function show(Request $request, int $lessonId): JsonResponse
    {
        $v = Validator::make($request->query(), ['page' => 'nullable|integer|min:1|max:500']);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->svc->lessonSocial($this->uid($request), $lessonId, (int) $request->query('page', 1)));
    }

    /** body: { on: bool } */
    public function like(Request $request, int $lessonId): JsonResponse
    {
        $v = Validator::make($request->all(), ['on' => 'required|boolean']);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->svc->setLessonLike($this->uid($request), $lessonId, $request->boolean('on')));
    }

    /** body: { body: نص, parent_id?: رقم تعليق (للرد) } */
    public function comment(Request $request, int $lessonId): JsonResponse
    {
        $v = Validator::make($request->all(), ['body' => 'required|string|max:4000', 'parent_id' => 'nullable|integer|min:1']);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        $parent = $request->input('parent_id');

        return $this->run(fn () => $this->svc->addComment($this->uid($request), $lessonId, (string) $request->input('body'), $parent ? (int) $parent : null), 'Created', 201);
    }

    public function deleteComment(Request $request, int $commentId): JsonResponse
    {
        return $this->run(fn () => $this->svc->deleteOwnComment($this->uid($request), $commentId));
    }

    /** body: { on: bool } */
    public function likeComment(Request $request, int $commentId): JsonResponse
    {
        $v = Validator::make($request->all(), ['on' => 'required|boolean']);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->svc->setCommentLike($this->uid($request), $commentId, $request->boolean('on')));
    }

    // ------------------------------------------------------------------ الإدارة

    public function overview(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->svc->overview());
    }

    public function comments(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'status' => 'nullable|in:all,visible,hidden,deleted', 'series_id' => 'nullable|integer|min:1', 'lesson_id' => 'nullable|integer|min:1',
            'user_id' => 'nullable|integer|min:1', 'q' => 'nullable|string|max:120',
            'page' => 'nullable|integer|min:1|max:10000', 'per_page' => 'nullable|integer|min:1|max:50',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->svc->adminComments($request->query()));
    }

    public function likes(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'series_id' => 'nullable|integer|min:1', 'lesson_id' => 'nullable|integer|min:1',
            'page' => 'nullable|integer|min:1|max:10000', 'per_page' => 'nullable|integer|min:1|max:50',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->svc->adminLikes($request->query()));
    }

    /** hide | delete | restore (القيد على الـ route). body: { note?: سبب } */
    public function moderate(Request $request, int $commentId, string $action): JsonResponse
    {
        $v = Validator::make($request->all(), ['note' => 'nullable|string|max:300']);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->svc->moderate($commentId, $action, $request->input('note'), $this->uid($request) ?: null, $request->ip()));
    }
}
