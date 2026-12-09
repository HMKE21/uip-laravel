<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ChunkedUploadService;
use App\Services\FileUploadService;
use App\Services\PostVisibility;
use App\Services\ReelCommentService;
use App\Services\ReelInteractionService;
use App\Services\ReelService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

/**
 * /api/v1/reels/* — الريلز (فيديوهات رأسية قصيرة).
 *
 *   GET    /reels/config                  حدود الرفع (مدة، حجم، كابشن...)
 *   GET    /reels/feed?tab=&cursor=&limit=&user_id=&tag=   فيد بصفحات (cursor)
 *   POST   /reels/media                   رفع فيديو الريل (file | upload_id للرفع بالأجزاء) => { media_id, ... }
 *   POST   /reels                         نشر ريل: { media_id, caption?, visibility?, comments_mode?, audio_title?, allow_download?, allow_embed?, hide_counts?, hashtags? }
 *   GET    /reels/{id}                    ريل واحد (لو تقدر تشوفه)
 *   PATCH  /reels/{id}                    تعديل (صاحبه)
 *   DELETE /reels/{id}                    حذف (صاحبه أو مودريتور)
 *   POST|DELETE /reels/{id}/like      لايك / شيل اللايك (idempotent: الضغط المزدوج على الفيديو مبيلغيش اللايك)
 *   POST|DELETE /reels/{id}/save      حفظ / شيل الحفظ
 *   POST|DELETE /reels/{id}/repost    ريبوست / شيل الريبوست (مش لريل بتاعك)
 *   POST   /reels/{id}/share          تسجيل مشاركة { channel: link|chat|embed|other }
 *   POST   /reels/{id}/view           مشاهدة { watched_ms, completed }
 *   GET    /reels/{id}/comments?sort=top|new&page=&per_page=   كومنتات المستوى الأول (meta: has_more, can_comment, comments_mode, total)
 *   POST   /reels/{id}/comments       كومنت جديد { body, parent_id? } (parent_id = رد) — بيبعت إشعار لصاحب الريل
 *   GET    /reels/comments/{cid}/replies?page=&per_page=       ردود كومنت
 *   DELETE /reels/comments/{cid}      حذف كومنت (صاحبه / صاحب الريل / مودريتور) — بيحذف ردوده معاه
 *   POST|DELETE /reels/comments/{cid}/like   لايك / شيل اللايك على كومنت (idempotent)
 *   GET    /reels/{id}/link?variant=file|thumbnail   رابط موقّع جديد (لو الرابط اللي في الفيد انتهى)
 *   GET    /reels/media/signed/{id}/{variant}        تسليم الفيديو/الصورة المصغّرة (رابط موقّع، بره uip.auth — <video> مبيبعتش Authorization)
 *
 * الملفات بتتسلّم بعد فحص الرؤية (ReelService::find) — مفيش رابط مباشر للملف.
 */
class ReelsApiController extends Controller
{
    public function __construct(
        private ReelService $reels,
        private ReelInteractionService $actions,
        private ReelCommentService $commentService,
        private PostVisibility $vis,
        private ChunkedUploadService $chunks
    ) {
    }

    private function uid(Request $request): int
    {
        return (int) $request->attributes->get('uip_user_id');
    }

    private function isModerator(int $uid): bool
    {
        return (bool) ($this->vis->viewer($uid)['is_moderator'] ?? false);
    }

    private function fail(\RuntimeException $e)
    {
        $msg = $e->getMessage();

        return $this->apiError($msg, null, in_array($msg, ['Reel not found.', 'Comment not found.'], true) ? 404 : 400);
    }

    public function config()
    {
        return $this->apiSuccess($this->reels->config(), 'Reels config retrieved successfully.');
    }

    public function feed(Request $request)
    {
        $uid = $this->uid($request);
        try {
            $data = $this->reels->feed($uid, [
                'tab'     => (string) $request->query('tab', 'for_you'),
                'cursor'  => $request->query('cursor') !== null ? (string) $request->query('cursor') : null,
                'limit'   => (int) $request->query('limit', config('reels.page_size')),
                'user_id' => (int) $request->query('user_id', 0),
                'tag'     => (string) $request->query('tag', ''),
            ]);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($data['items'], 'Reels retrieved successfully.', 200, [
            'next_cursor' => $data['next_cursor'],
            'has_more'    => $data['has_more'],
        ]);
    }

    /** POST /reels/media — multipart: file | أو upload_id (رفع بالأجزاء عبر /uploads/{id}/chunk). */
    public function upload(Request $request)
    {
        $uid = $this->uid($request);
        try {
            $uploadId = $request->input('upload_id');
            if (is_string($uploadId) && $uploadId !== '') {
                $file = $this->chunks->open($uid, $uploadId);
                $shape = $this->reels->uploadVideo($uid, $file);
                $this->chunks->discard($uid, $uploadId);
            } else {
                $file = $request->file('file');
                if (!$file) {
                    throw new \RuntimeException('No file was uploaded.');
                }
                $shape = $this->reels->uploadVideo($uid, $file);
            }

            return $this->apiSuccess($shape, 'Video uploaded successfully.', 201);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Reel upload DB error: ' . $e->getMessage());

            return $this->apiError('Server Error', null, 500);
        }
    }

    public function store(Request $request)
    {
        $uid = $this->uid($request);
        try {
            $reel = $this->reels->create($uid, $request->only([
                'media_id', 'caption', 'visibility', 'comments_mode', 'audio_title', 'allow_download', 'allow_embed', 'hide_counts', 'hashtags',
            ]));

            return $this->apiSuccess($reel, 'Reel published successfully.', 201);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Reel create DB error: ' . $e->getMessage());

            return $this->apiError('Server Error', null, 500);
        }
    }

    public function show(Request $request, $id)
    {
        $uid = $this->uid($request);
        $reel = $this->reels->show($uid, (int) $id, $this->isModerator($uid));

        return $reel ? $this->apiSuccess($reel, 'Reel retrieved successfully.') : $this->apiError('Reel not found.', null, 404);
    }

    public function update(Request $request, $id)
    {
        try {
            $reel = $this->reels->update($this->uid($request), (int) $id, $request->only([
                'caption', 'visibility', 'comments_mode', 'audio_title', 'allow_download', 'allow_embed', 'hide_counts', 'hashtags',
            ]));

            return $this->apiSuccess($reel, 'Reel updated successfully.');
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }
    }

    public function destroy(Request $request, $id)
    {
        $uid = $this->uid($request);
        try {
            $this->reels->destroy($uid, (int) $id, $this->isModerator($uid), (string) $request->input('reason', '') ?: null);

            return $this->apiSuccess(null, 'Reel deleted successfully.');
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }
    }

    // ───────────── تفاعلات ─────────────

    private function act(Request $request, $id, string $kind, bool $on, string $message)
    {
        try {
            return $this->apiSuccess($this->actions->set($this->uid($request), (int) $id, $kind, $on), $message);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Reel ' . $kind . ' DB error: ' . $e->getMessage());

            return $this->apiError('Server Error', null, 500);
        }
    }

    public function like(Request $request, $id)
    {
        return $this->act($request, $id, 'like', true, 'Reel liked.');
    }

    public function unlike(Request $request, $id)
    {
        return $this->act($request, $id, 'like', false, 'Like removed.');
    }

    public function save(Request $request, $id)
    {
        return $this->act($request, $id, 'save', true, 'Reel saved.');
    }

    public function unsave(Request $request, $id)
    {
        return $this->act($request, $id, 'save', false, 'Removed from saved.');
    }

    public function repost(Request $request, $id)
    {
        return $this->act($request, $id, 'repost', true, 'Reel reposted.');
    }

    public function unrepost(Request $request, $id)
    {
        return $this->act($request, $id, 'repost', false, 'Repost removed.');
    }

    public function share(Request $request, $id)
    {
        try {
            return $this->apiSuccess($this->actions->share($this->uid($request), (int) $id, (string) $request->input('channel', 'link')), 'Share recorded.');
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Reel share DB error: ' . $e->getMessage());

            return $this->apiError('Server Error', null, 500);
        }
    }

    public function view(Request $request, $id)
    {
        try {
            return $this->apiSuccess($this->actions->view(
                $this->uid($request),
                (int) $id,
                (int) $request->input('watched_ms', 0),
                filter_var($request->input('completed', false), FILTER_VALIDATE_BOOL)
            ), 'View recorded.');
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Reel view DB error: ' . $e->getMessage());

            return $this->apiError('Server Error', null, 500);
        }
    }

    // ───────────── كومنتات (بند 4) ─────────────

    /** GET /reels/{id}/comments?sort=top|new&page=1&per_page=20 */
    public function comments(Request $request, $id)
    {
        $uid = $this->uid($request);
        try {
            $data = $this->commentService->comments(
                $uid,
                (int) $id,
                $request->query('sort') === 'new' ? 'new' : 'top',
                (int) $request->query('page', 1),
                (int) $request->query('per_page', 20),
                $this->isModerator($uid)
            );
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($data['items'], 'Comments retrieved successfully.', 200, [
            'has_more'      => $data['has_more'],
            'can_comment'   => $data['can_comment'],
            'comments_mode' => $data['comments_mode'],
            'total'         => $data['total'],
        ]);
    }

    /** POST /reels/{id}/comments { body, parent_id? } */
    public function addComment(Request $request, $id)
    {
        $uid = $this->uid($request);
        try {
            $parent = $request->input('parent_id');
            $c = $this->commentService->add($uid, (int) $id, (string) $request->input('body', ''), $parent ? (int) $parent : null, $this->isModerator($uid));

            return $this->apiSuccess($c, 'Comment added successfully.', 201);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Reel comment DB error: ' . $e->getMessage());

            return $this->apiError('Server Error', null, 500);
        }
    }

    /** GET /reels/comments/{cid}/replies?page=1&per_page=10 */
    public function commentReplies(Request $request, $cid)
    {
        $uid = $this->uid($request);
        try {
            $data = $this->commentService->replies($uid, (int) $cid, (int) $request->query('page', 1), (int) $request->query('per_page', 10), $this->isModerator($uid));
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($data['items'], 'Replies retrieved successfully.', 200, ['has_more' => $data['has_more']]);
    }

    /** DELETE /reels/comments/{cid} */
    public function deleteComment(Request $request, $cid)
    {
        $uid = $this->uid($request);
        try {
            return $this->apiSuccess($this->commentService->delete($uid, (int) $cid, $this->isModerator($uid)), 'Comment deleted successfully.');
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Reel comment delete DB error: ' . $e->getMessage());

            return $this->apiError('Server Error', null, 500);
        }
    }

    private function likeComment(Request $request, $cid, bool $on, string $message)
    {
        $uid = $this->uid($request);
        try {
            return $this->apiSuccess($this->commentService->setLike($uid, (int) $cid, $on, $this->isModerator($uid)), $message);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Reel comment like DB error: ' . $e->getMessage());

            return $this->apiError('Server Error', null, 500);
        }
    }

    public function likeCommentOn(Request $request, $cid)
    {
        return $this->likeComment($request, $cid, true, 'Comment liked.');
    }

    public function likeCommentOff(Request $request, $cid)
    {
        return $this->likeComment($request, $cid, false, 'Like removed.');
    }

    /** GET /reels/{id}/link?variant=file|thumbnail — رابط موقّع جديد. */
    public function link(Request $request, $id)
    {
        $uid = $this->uid($request);
        $variant = $request->query('variant') === 'thumbnail' ? 'thumbnail' : 'file';
        $m = $this->mediaFor($uid, (int) $id);
        if (!$m || ($variant === 'thumbnail' && empty($m->thumbnail_path))) {
            return $this->apiError('File not found.', null, 404);
        }
        $ttl = (int) config('reels.signed_ttl');
        $url = URL::temporarySignedRoute(
            'reels.media.signed',
            now()->addSeconds($ttl),
            ['id' => (int) $id, 'variant' => $variant, 'u' => $uid] + \App\Services\Tenancy\TenantContext::signedParams(),
            absolute: false
        );

        return $this->apiSuccess(['url' => $url, 'expires_in' => $ttl], 'Link created.');
    }

    /** GET /reels/media/signed/{id}/{variant}?u=..&expires=..&signature=.. — بعد middleware signed:relative. */
    public function signed(Request $request, $id, $variant)
    {
        $uid = (int) $request->query('u');
        if ($uid <= 0 || !in_array($variant, ['file', 'thumbnail'], true)) {
            return $this->apiError('File not found.', null, 404);
        }
        $m = $this->mediaFor($uid, (int) $id);
        $rel = $m ? (string) ($variant === 'thumbnail' ? ($m->thumbnail_path ?? '') : $m->stored_path) : '';
        if ($rel === '') {
            return $this->apiError('File not found.', null, 404);
        }
        $path = FileUploadService::absolutePath($rel);
        if (!is_file($path)) {
            return $this->apiError('File not found on server.', null, 404);
        }

        // الفيديو mp4 دايمًا (اتحوّل وقت الرفع) والصورة المصغّرة JPEG. BinaryFileResponse بيدعم Range (تقديم/تأخير الفيديو).
        $isThumb = $variant === 'thumbnail';

        return response()->file($path, [
            'Content-Type'                 => $isThumb ? 'image/jpeg' : 'video/mp4',
            'Content-Disposition'          => 'inline; filename="' . ($isThumb ? 'thumbnail.jpg' : 'reel.mp4') . '"',
            'X-Content-Type-Options'       => 'nosniff',
            'Content-Security-Policy'      => "sandbox; default-src 'none'; img-src 'self' data:; media-src 'self'",
            'Cross-Origin-Resource-Policy' => 'cross-origin',
            'Cache-Control'                => 'private, max-age=300',
        ]);
    }

    /** صف الميديا بتاع ريل لو المستخدم يقدر يشوفه، وإلا null. */
    private function mediaFor(int $uid, int $reelId): ?object
    {
        $r = $this->reels->find($uid, $reelId, $this->isModerator($uid));
        if (!$r || !$r->media_id) {
            return null;
        }

        return DB::table('post_media')->where('id', (int) $r->media_id)->first() ?: null;
    }
}
