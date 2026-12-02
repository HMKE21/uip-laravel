<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenHalaqatService;
use App\Services\Deen\DeenReviewException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * قسم الدين — بند 14: الحلقات التعليمية المباشرة. /api/v1/deen/halaqat/*
 * المسار كله تحت deen.use (كل الأدوار). المنطق والصلاحيات (معلّم معتمد، صاحب الحلقة، طالب مسجّل) في DeenHalaqatService،
 * والكنترولر بيتحقق من شكل المدخلات بس وبيحوّل DeenReviewException لـ apiError (code + status).
 */
class DeenHalaqatController extends Controller
{
    public function __construct(private DeenHalaqatService $halaqat)
    {
    }

    private function uid(Request $request): int
    {
        return (int) $request->attributes->get('uip_user_id');
    }

    /** ينفّذ الإجراء ويحوّل الأخطاء المتوقعة. الردود no-store عشان فيها حالة تسجيل وروابط دخول. */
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

    // ------------------------------------------------------------------ meta + المعلّم

    public function meta(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->halaqat->meta($this->uid($request)));
    }

    public function teacherMe(Request $request): JsonResponse
    {
        return $this->run(fn () => ['teacher' => $this->halaqat->teacherMe($this->uid($request))]);
    }

    public function applyTeacher(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'display_name'   => 'required|string|max:120',
            'bio'            => 'nullable|string|max:3000',
            'qualifications' => 'required|string|max:4000',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => ['teacher' => $this->halaqat->applyTeacher($this->uid($request), $request->only(['display_name', 'bio', 'qualifications']), $request->ip())]);
    }

    // ------------------------------------------------------------------ القوائم والعرض

    public function index(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'q' => 'nullable|string|max:120', 'category' => 'nullable|string|max:24', 'level' => 'nullable|string|max:16',
            'language' => 'nullable|string|max:8', 'page' => 'nullable|integer|min:1|max:10000', 'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->halaqat->listPublic($this->uid($request), $request->query()));
    }

    public function mine(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->halaqat->mine($this->uid($request)));
    }

    public function teaching(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->halaqat->teaching($this->uid($request)));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->run(fn () => $this->halaqat->show($this->uid($request), $id));
    }

    // ------------------------------------------------------------------ الحلقة (المعلّم)

    private function contentRules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes|required';

        return [
            'title'       => $req . '|string|max:300',
            'description' => $req . '|string|max:6000',
            'syllabus'    => 'nullable|string|max:12000',
            'sources'     => 'nullable|string|max:6000',
            'category'    => 'nullable|string|max:24',
            'level'       => 'nullable|string|max:16',
            'language'    => 'nullable|string|max:8',
            'capacity'    => 'nullable|integer|min:1|max:100000',
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), $this->contentRules(true));
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->halaqat->createHalaqa($this->uid($request), $request->all(), $request->ip()), 'Created', 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), $this->contentRules(false));
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->halaqat->updateHalaqa($this->uid($request), $id, $request->all(), $request->ip()));
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        return $this->run(fn () => $this->halaqat->submit($this->uid($request), $id, $request->ip()));
    }

    public function pause(Request $request, int $id): JsonResponse
    {
        return $this->run(fn () => $this->halaqat->setPaused($this->uid($request), $id, true, $request->ip()));
    }

    public function resume(Request $request, int $id): JsonResponse
    {
        return $this->run(fn () => $this->halaqat->setPaused($this->uid($request), $id, false, $request->ip()));
    }

    public function archive(Request $request, int $id): JsonResponse
    {
        return $this->run(fn () => $this->halaqat->archive($this->uid($request), $id, $request->ip()));
    }

    // ------------------------------------------------------------------ التسجيل

    public function enroll(Request $request, int $id): JsonResponse
    {
        return $this->run(fn () => $this->halaqat->enroll($this->uid($request), $id));
    }

    public function leave(Request $request, int $id): JsonResponse
    {
        return $this->run(fn () => $this->halaqat->leave($this->uid($request), $id));
    }

    public function members(Request $request, int $id): JsonResponse
    {
        return $this->run(fn () => $this->halaqat->members($this->uid($request), $id));
    }

    public function removeMember(Request $request, int $id, int $userId): JsonResponse
    {
        return $this->run(fn () => $this->halaqat->removeMember($this->uid($request), $id, $userId, $request->ip()));
    }

    // ------------------------------------------------------------------ الجلسات

    public function sessions(Request $request, int $id): JsonResponse
    {
        $scope = (string) $request->query('scope', 'upcoming');

        return $this->run(fn () => $this->halaqat->sessions($this->uid($request), $id, $scope));
    }

    public function createSessions(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'title'            => 'nullable|string|max:300',
            'starts_at'        => 'required|date',
            'duration_minutes' => 'nullable|integer|min:1|max:1440',
            'repeat_weeks'     => 'nullable|integer|min:1|max:52',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->halaqat->createSessions($this->uid($request), $id, $request->only(['title', 'starts_at', 'duration_minutes', 'repeat_weeks']), $request->ip()), 'Created', 201);
    }

    public function cancelSession(Request $request, int $id, int $sessionId): JsonResponse
    {
        return $this->run(fn () => $this->halaqat->cancelSession($this->uid($request), $id, $sessionId, $request->ip()));
    }

    public function joinSession(Request $request, int $id, int $sessionId): JsonResponse
    {
        return $this->run(fn () => $this->halaqat->joinInfo($this->uid($request), $id, $sessionId));
    }

    // ------------------------------------------------------------------ البلاغات

    public function report(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'target_type' => 'required|string|in:halaqa,teacher',
            'target_id'   => 'required|integer|min:1',
            'reason'      => 'required|string|max:24',
            'note'        => 'nullable|string|max:2000',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        $note = $request->input('note');

        return $this->run(fn () => $this->halaqat->report($this->uid($request), (string) $request->input('target_type'), (int) $request->input('target_id'), (string) $request->input('reason'), is_string($note) ? $note : null), 'Reported', 201);
    }
}
