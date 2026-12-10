<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ReelModerationService;
use Illuminate\Http\Request;

/**
 * /api/v1/reels-admin/* — لوحة أدمن الريلز (بند 8): إحصائيات، بلاغات الريلز والكومنتات، الريلز الموقوفة/المحذوفة (استرجاع)، و"شيء ما لا يعمل".
 * الصلاحية posts.moderate متطبقة على المجموعة في routes/api.php (نفس صلاحية posts-admin).
 *
 *   GET  /reels-admin/stats
 *   GET  /reels-admin/reports?kind=reel|comment&status=pending|actioned|dismissed|all&page=&per_page=
 *   POST /reels-admin/reports/{id}/resolve   { kind: reel|comment, action: dismiss|remove_reel|remove_comment, note? }
 *   GET  /reels-admin/reels?state=held|removed|published|all&q=&page=&per_page=
 *   POST /reels-admin/reels/{id}/moderate    { action: remove|restore|hold, reason? }
 *   GET  /reels-admin/feedback?status=open|resolved|all&page=&per_page=
 *   POST /reels-admin/feedback/{id}/resolve
 */
class ReelsAdminApiController extends Controller
{
    public function __construct(private ReelModerationService $moderation)
    {
    }

    private function uid(Request $request): int
    {
        return (int) $request->attributes->get('uip_user_id');
    }

    private function run(\Closure $fn)
    {
        try {
            return $fn();
        } catch (\RuntimeException $e) {
            return $this->apiError($e->getMessage(), null, str_ends_with($e->getMessage(), 'not found.') ? 404 : 400);
        }
    }

    /** GET /reels-admin/stats */
    public function stats()
    {
        return $this->apiSuccess($this->moderation->stats(), 'Reels statistics retrieved successfully.');
    }

    /** GET /reels-admin/reports */
    public function reports(Request $request)
    {
        return $this->run(function () use ($request) {
            $kind = $request->query('kind') === 'comment' ? 'comment' : 'reel';
            $res = $this->moderation->reports(
                $this->uid($request),
                $kind,
                (string) $request->query('status', 'pending'),
                max(1, (int) $request->query('page', 1)),
                (int) $request->query('per_page', 20)
            );

            return $this->apiSuccess($res['items'], 'Reports retrieved successfully.', 200, ['has_more' => $res['has_more']]);
        });
    }

    /** POST /reels-admin/reports/{id}/resolve */
    public function resolveReport(Request $request, $id)
    {
        return $this->run(function () use ($request, $id) {
            $this->moderation->resolve(
                $this->uid($request),
                (string) $request->input('kind', 'reel'),
                (int) $id,
                (string) $request->input('action', ''),
                $request->input('note') !== null ? (string) $request->input('note') : null
            );

            return $this->apiSuccess(null, 'Report resolved.');
        });
    }

    /** GET /reels-admin/reels */
    public function reels(Request $request)
    {
        return $this->run(function () use ($request) {
            $state = in_array($request->query('state'), ['held', 'removed', 'published', 'all'], true) ? (string) $request->query('state') : 'held';
            $res = $this->moderation->reelsList(
                $this->uid($request),
                $state,
                (string) $request->query('q', ''),
                max(1, (int) $request->query('page', 1)),
                (int) $request->query('per_page', 20)
            );

            return $this->apiSuccess($res['items'], 'Reels retrieved successfully.', 200, ['has_more' => $res['has_more']]);
        });
    }

    /** POST /reels-admin/reels/{id}/moderate */
    public function moderate(Request $request, $id)
    {
        return $this->run(function () use ($request, $id) {
            $this->moderation->moderate(
                $this->uid($request),
                (int) $id,
                (string) $request->input('action', ''),
                $request->input('reason') !== null ? (string) $request->input('reason') : null
            );

            return $this->apiSuccess(null, 'Reel updated.');
        });
    }

    /** GET /reels-admin/feedback */
    public function feedback(Request $request)
    {
        return $this->run(function () use ($request) {
            $res = $this->moderation->feedback(
                (string) $request->query('status', 'open'),
                max(1, (int) $request->query('page', 1)),
                (int) $request->query('per_page', 20)
            );

            return $this->apiSuccess($res['items'], 'Feedback retrieved successfully.', 200, ['has_more' => $res['has_more']]);
        });
    }

    /** POST /reels-admin/feedback/{id}/resolve */
    public function resolveFeedback(Request $request, $id)
    {
        return $this->run(function () use ($request, $id) {
            $this->moderation->resolveFeedback($this->uid($request), (int) $id);

            return $this->apiSuccess(null, 'Feedback resolved.');
        });
    }
}
