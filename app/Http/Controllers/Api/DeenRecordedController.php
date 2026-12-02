<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenRecordedService;
use App\Services\Deen\DeenReviewException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * قسم الدين — الحلقات المسجّلة للمستخدم. /api/v1/deen/recorded/*
 * المسار كله تحت deen.use (كل الأدوار). المنشور فقط بيظهر، والتقدّم خاص بكل مستخدم.
 */
class DeenRecordedController extends Controller
{
    public function __construct(private DeenRecordedService $svc)
    {
    }

    private function uid(Request $request): int
    {
        return (int) $request->attributes->get('uip_user_id');
    }

    /** الردود no-store: فيها تقدّم المستخدم. */
    private function run(callable $fn, string $message = 'OK'): JsonResponse
    {
        try {
            return $this->apiSuccess($fn(), $message)->header('Cache-Control', 'no-store');
        } catch (DeenReviewException $e) {
            return $this->apiError($e->getMessage(), ['code' => $e->errorCode], $e->httpStatus);
        }
    }

    public function meta(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->svc->meta());
    }

    public function index(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'q' => 'nullable|string|max:120', 'category' => 'nullable|string|max:24', 'level' => 'nullable|string|max:16', 'language' => 'nullable|string|max:8',
            'page' => 'nullable|integer|min:1|max:10000', 'per_page' => 'nullable|integer|min:1|max:50',
        ]);
        if ($v->fails()) {
            return $this->apiError($v->errors()->first(), $v->errors()->toArray(), 422);
        }

        return $this->run(fn () => $this->svc->listPublic($this->uid($request), $request->query()));
    }

    public function continueWatching(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->svc->continueWatching($this->uid($request)));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->run(fn () => $this->svc->show($this->uid($request), $id));
    }

    /** body: { position: ثواني, duration?: ثواني, completed?: bool } */
    public function progress(Request $request, int $lessonId): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'position' => 'required|integer|min:0|max:172800', 'duration' => 'nullable|integer|min:0|max:172800', 'completed' => 'sometimes|boolean',
        ]);
        if ($v->fails()) {
            return $this->apiError($v->errors()->first(), $v->errors()->toArray(), 422);
        }
        $dur = $request->input('duration');

        return $this->run(fn () => $this->svc->saveProgress(
            $this->uid($request), $lessonId, (int) $request->input('position'), $dur !== null ? (int) $dur : null, (bool) $request->boolean('completed'),
        ));
    }
}
