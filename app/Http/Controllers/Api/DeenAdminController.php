<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenDashboardService;
use App\Services\Deen\DeenReview;
use App\Services\Deen\DeenReviewException;
use App\Services\Deen\DeenReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * قسم الدين — لوحة الإدارة (F3). /api/v1/deen/admin/*
 * القراءة والتقديم: deen.manage. الاعتماد والرفض والإيقاف: deen.review (محدّدة على الـ routes).
 */
class DeenAdminController extends Controller
{
    public function __construct(private DeenReviewService $review, private DeenDashboardService $dashboard)
    {
    }

    private function notReady(): ?JsonResponse
    {
        if (!DeenReviewService::tablesReady()) {
            return $this->apiError('Review tables are missing. Run php artisan migrate.', ['code' => 'deen_review_not_ready'], 503);
        }

        return null;
    }

    private function fail(DeenReviewException $e): JsonResponse
    {
        return $this->apiError($e->getMessage(), ['code' => $e->errorCode], $e->httpStatus);
    }

    public function overview(Request $request): JsonResponse
    {
        if ($r = $this->notReady()) {
            return $r;
        }
        $this->review->syncFromManifest();

        return $this->apiSuccess($this->review->overview());
    }

    /**
     * بند 1 — الداش بورد: أرقام مجمّعة فقط (من غير أي بيانات شخصية). deen.manage أو deen.review.
     * مفيش notReady() هنا: كل جزء في الخدمة بيفحص جداوله لوحده ويرجع ready=false بدل ما الصفحة كلها تقع.
     */
    public function dashboard(Request $request): JsonResponse
    {
        return $this->apiSuccess($this->dashboard->summary())->header('Cache-Control', 'no-store');
    }

    public function sources(Request $request): JsonResponse
    {
        if ($r = $this->notReady()) {
            return $r;
        }

        return $this->apiSuccess(['items' => $this->review->sources(), 'statuses' => DeenReview::ALL]);
    }

    public function show(Request $request, string $key): JsonResponse
    {
        if ($r = $this->notReady()) {
            return $r;
        }
        try {
            return $this->apiSuccess($this->review->detail($key));
        } catch (DeenReviewException $e) {
            return $this->fail($e);
        }
    }

    /** عيّنة من المحتوى للمراجع: ?n=1 (رقم السورة؛ بيتجاهل للفهرس). */
    public function preview(Request $request, string $key): JsonResponse
    {
        if ($r = $this->notReady()) {
            return $r;
        }
        try {
            return $this->apiSuccess($this->review->preview($key, (int) $request->query('n', 1)))
                ->header('Cache-Control', 'no-store');
        } catch (DeenReviewException $e) {
            return $this->fail($e);
        }
    }

    public function revisions(Request $request): JsonResponse
    {
        if ($r = $this->notReady()) {
            return $r;
        }
        $out = $this->review->revisions(
            $request->only(['source', 'domain', 'action', 'actor_id', 'from', 'to']),
            (int) $request->query('page', 1),
            (int) $request->query('per_page', 30)
        );

        return $this->apiSuccess(['items' => $out['items']], 'OK', 200, ['total' => $out['total'], 'page' => $out['page'], 'per_page' => $out['per_page']]);
    }

    public function submit(Request $request, string $key): JsonResponse
    {
        return $this->act($request, $key, 'submit');
    }

    public function approve(Request $request, string $key): JsonResponse
    {
        return $this->act($request, $key, 'approve');
    }

    public function reject(Request $request, string $key): JsonResponse
    {
        return $this->act($request, $key, 'reject');
    }

    public function suspend(Request $request, string $key): JsonResponse
    {
        return $this->act($request, $key, 'suspend');
    }

    public function reopen(Request $request, string $key): JsonResponse
    {
        return $this->act($request, $key, 'reopen');
    }

    private function act(Request $request, string $key, string $action): JsonResponse
    {
        if ($r = $this->notReady()) {
            return $r;
        }
        $note = $request->input('note');
        if ($note !== null && !is_string($note)) {
            return $this->apiError('Invalid note.', ['note' => ['must be text']], 422);
        }
        try {
            $data = $this->review->transition($key, $action, (int) $request->attributes->get('uip_user_id') ?: null, $note, $request->ip());
        } catch (DeenReviewException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($data, 'OK');
    }
}
