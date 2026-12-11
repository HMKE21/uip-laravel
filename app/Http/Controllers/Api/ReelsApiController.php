<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ChunkedUploadService;
use App\Services\FileUploadService;
use App\Services\PostVisibility;
use App\Services\ReelCommentService;
use App\Services\ReelInteractionService;
use App\Services\ReelMenuService;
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
 *   POST   /reels/{id}/share-chat     مشاركة في محادثات { conversation_ids[], link, note? } — السيرفر بيبعت والعدّاد بيزيد بعدد اللي اتبعت فعلاً
 *   POST   /reels/{id}/view           مشاهدة { watched_ms, completed }
 *   GET    /reels/{id}/comments?sort=top|new&page=&per_page=   كومنتات المستوى الأول (meta: has_more, can_comment, comments_mode, total)
 *   POST   /reels/{id}/comments       كومنت جديد { body, parent_id? } (parent_id = رد) — بيبعت إشعار لصاحب الريل
 *   GET    /reels/comments/{cid}/replies?page=&per_page=       ردود كومنت
 *   PATCH  /reels/comments/{cid}      تعديل كومنت (صاحبه بس) { body }
 *   POST   /reels/comments/{cid}/react   تفاعل على كومنت { type | null }
 *   POST   /reels/comments/{cid}/report  إبلاغ عن كومنت { reason, details? }
 *   DELETE /reels/comments/{cid}      حذف كومنت (صاحبه / صاحب الريل / مودريتور) — بيحذف ردوده معاه
 *   POST|DELETE /reels/comments/{cid}/like   لايك / شيل اللايك على كومنت (idempotent)
 *   POST   /reels/{id}/report         إبلاغ { reason, details? } (مش على ريل بتاعك) — idempotent
 *   POST|DELETE /reels/{id}/hide      "عرض أقل" { reason? } / تراجع
 *   POST   /reels/media/{id}/trim     { start, end } قص الفيديو اللي لسه مش منشور (بالثواني)
 *   POST   /reels/feedback            "شيء ما لا يعمل" { category, message?, reel_id? }
 *   GET    /reels/{id}/embed-info     بيانات التضمين (iframe + رابط) — للريلز العامة المسموح تضمينها بس
 *   GET    /reels/embed/{id}          (عام، من غير تسجيل دخول) بيانات مشغّل التضمين: رابط موقّع + كابشن + الكاتب
 *   GET    /reels/{id}/link?variant=file|thumbnail   رابط موقّع جديد (لو الرابط اللي في الفيد انتهى)
 *   GET    /reels/{id}/audience?kind=views|likes|shares|reposts|saves&page=&per_page=   مين شاف / لايك / شارك / أعاد نشر / حفظ (صاحب الريل أو مودريتور بس)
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
        private ChunkedUploadService $chunks,
        private ReelMenuService $menu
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

    /** POST /reels/media/{id}/trim — JSON: { start, end } بالثواني. بيقص الفيديو اللي لسه مش منشور (بند 7). */
    public function trim(Request $request, $id)
    {
        $uid = $this->uid($request);
        $start = $request->input('start');
        $end = $request->input('end');
        if (!is_numeric($start) || !is_numeric($end)) {
            return $this->apiError('Choose the start and the end of the clip.', null, 422);
        }
        try {
            return $this->apiSuccess($this->reels->trimVideo($uid, (int) $id, (float) $start, (float) $end), 'Video trimmed successfully.');
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Reel trim DB error: ' . $e->getMessage());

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
        // ?by=<user id>: الريل اتفتح من صفحة إعادة النشر بتاعة الشخص ده -> نرجّع معاه علامة "أعاد النشر"
        $reel = $this->reels->show($uid, (int) $id, $this->isModerator($uid), (int) $request->query('by', 0));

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

    public function shareChat(Request $request, $id)
    {
        try {
            $data = $request->validate([
                'conversation_ids'   => 'required|array|min:1|max:10',
                'conversation_ids.*' => 'integer|min:1',
                'link'               => 'required|string|max:300',
                'note'               => 'nullable|string|max:500',
            ]);

            return $this->apiSuccess(
                $this->actions->shareToChats($this->uid($request), (int) $id, $data['conversation_ids'], $data['link'], (string) ($data['note'] ?? '')),
                'Reel sent.'
            );
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Reel share-chat DB error: ' . $e->getMessage());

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

    /** PATCH /reels/comments/{cid} { body } — تعديل كومنت صاحبه */
    public function editComment(Request $request, $cid)
    {
        $uid = $this->uid($request);
        try {
            $data = $request->validate(['body' => 'required|string|max:5000']);

            return $this->apiSuccess($this->commentService->edit($uid, (int) $cid, $data['body'], $this->isModerator($uid)), 'Comment updated successfully.');
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Reel comment edit DB error: ' . $e->getMessage());

            return $this->apiError('Server Error', null, 500);
        }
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

    /** POST /reels/comments/{cid}/react { type: like|love|insightful|celebrate|support|funny|null } — تفاعل على كومنت (null = إزالة) */
    public function reactComment(Request $request, $cid)
    {
        $uid = $this->uid($request);
        try {
            $type = $request->input('type');
            $type = ($type === null || $type === '') ? null : (string) $type;

            return $this->apiSuccess($this->commentService->react($uid, (int) $cid, $type, $this->isModerator($uid)), 'Reaction saved.');
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Reel comment react DB error: ' . $e->getMessage());

            return $this->apiError('Server Error', null, 500);
        }
    }

    /** POST /reels/comments/{cid}/report { reason, details? } — إبلاغ عن كومنت */
    public function reportComment(Request $request, $cid)
    {
        $uid = $this->uid($request);
        try {
            $r = $this->commentService->report($uid, (int) $cid, (string) $request->input('reason', ''), $request->input('details'), $this->isModerator($uid));

            return $this->apiSuccess($r, 'Report received. Thank you.');
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Reel comment report DB error: ' . $e->getMessage());

            return $this->apiError('Server Error', null, 500);
        }
    }

    // ───────────────────────────── قايمة الثلاث نقاط ─────────────────────────────

    /** POST /reels/{id}/report */
    public function report(Request $request, $id)
    {
        try {
            $r = $this->menu->report($this->uid($request), (int) $id, (string) $request->input('reason', ''), $request->input('details'));

            return $this->apiSuccess($r, 'Report received. Thank you.');
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Reel report DB error: ' . $e->getMessage());

            return $this->apiError('Server Error', null, 500);
        }
    }

    private function setHidden(Request $request, $id, bool $on)
    {
        $uid = $this->uid($request);
        try {
            $on ? $this->menu->hide($uid, (int) $id, $request->input('reason')) : $this->menu->unhide($uid, (int) $id);

            return $this->apiSuccess(['hidden' => $on], $on ? 'Reel hidden.' : 'Reel restored.');
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Reel hide DB error: ' . $e->getMessage());

            return $this->apiError('Server Error', null, 500);
        }
    }

    public function hide(Request $request, $id)
    {
        return $this->setHidden($request, $id, true);
    }

    public function unhide(Request $request, $id)
    {
        return $this->setHidden($request, $id, false);
    }

    /** POST /reels/feedback */
    public function feedback(Request $request)
    {
        $rid = $request->input('reel_id');
        try {
            $this->menu->feedback(
                $this->uid($request),
                is_numeric($rid) ? (int) $rid : null,
                (string) $request->input('category', 'other'),
                $request->input('message'),
                (string) $request->userAgent()
            );

            return $this->apiSuccess(['sent' => true], 'Thanks! We will look into it.');
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Reel feedback DB error: ' . $e->getMessage());

            return $this->apiError('Server Error', null, 500);
        }
    }

    /** الريل ينفع يتضمّن؟ عام + منشور + صاحبه سامح بالتضمين. */
    private function embeddable(int $id): ?object
    {
        $r = DB::table('reels')->where('id', $id)->whereNull('deleted_at')->first();
        if (!$r || $r->status !== 'published' || $r->visibility !== 'public' || !(int) $r->allow_embed || !$r->media_id || !ReelService::enabled()) {
            return null;
        }

        return $r;
    }

    /** GET /reels/{id}/embed-info — رابط الصفحة المضمّنة + كود الـ iframe جاهز للنسخ. */
    public function embedInfo(Request $request, $id)
    {
        $uid = $this->uid($request);
        $reel = $this->reels->find($uid, (int) $id, $this->isModerator($uid));
        if (!$reel) {
            return $this->apiError('Reel not found.', null, 404);
        }
        if ($reel->visibility !== 'public' || !(int) $reel->allow_embed || $reel->status !== 'published') {
            return $this->apiSuccess(['embeddable' => false], 'Embedding is not available for this reel.');
        }
        return $this->apiSuccess(['embeddable' => true, 'path' => '/embed/reel/' . (int) $id], 'Embed info retrieved successfully.');
    }

    /** GET /reels/embed/{id} — عام (من غير uip.auth): بيانات المشغّل المضمّن. */
    public function embedPublic(Request $request, $id)
    {
        $r = $this->embeddable((int) $id);
        if (!$r) {
            return $this->apiError('Reel not found.', null, 404);
        }
        $ttl = (int) config('reels.signed_ttl');
        $sign = fn (string $variant) => URL::temporarySignedRoute(
            'reels.media.signed',
            \App\Services\ReelService::stableExpiry(),
            ['id' => (int) $r->id, 'variant' => $variant, 'u' => (int) $r->user_id] + \App\Services\Tenancy\TenantContext::signedParams(),
            absolute: false
        );
        $thumb = DB::table('post_media')->where('id', (int) $r->media_id)->value('thumbnail_path');
        $au = DB::table('users')->where('id', (int) $r->user_id)->first(['full_name', 'name_ar', 'name_en']);
        $author = $au ? \App\Services\ReelService::personName($au) : null;

        return $this->apiSuccess([
            'id'        => (int) $r->id,
            'caption'   => $r->caption !== null ? mb_substr(strip_tags((string) $r->caption), 0, 300) : null,
            'author'    => $author,
            'video_url' => $sign('file'),
            'thumbnail_url' => $thumb ? $sign('thumbnail') : null,
            'width'     => $r->width ? (int) $r->width : null,
            'height'    => $r->height ? (int) $r->height : null,
            'expires_in' => $ttl,
        ], 'Embed retrieved successfully.');
    }

    /** GET /reels/{id}/link?variant=file|thumbnail|download — رابط موقّع جديد. download بيتطلب إن صاحب الريل سامح بالتحميل (أو إنك صاحبه). */
    public function link(Request $request, $id)
    {
        $uid = $this->uid($request);
        $q = $request->query('variant');
        $variant = $q === 'thumbnail' ? 'thumbnail' : ($q === 'download' ? 'download' : 'file');
        $m = $this->mediaFor($uid, (int) $id);
        if (!$m || ($variant === 'thumbnail' && empty($m->thumbnail_path))) {
            return $this->apiError('File not found.', null, 404);
        }
        if ($variant === 'download' && !$this->mayDownload($uid, (int) $id)) {
            return $this->apiError('The creator turned off downloads for this reel.', null, 403);
        }
        $ttl = (int) config('reels.signed_ttl');
        $url = URL::temporarySignedRoute(
            'reels.media.signed',
            \App\Services\ReelService::stableExpiry(),
            ['id' => (int) $id, 'variant' => $variant, 'u' => $uid] + \App\Services\Tenancy\TenantContext::signedParams(),
            absolute: false
        );

        return $this->apiSuccess(['url' => $url, 'expires_in' => $ttl], 'Link created.');
    }

    /** GET /reels/{id}/audience — مين تفاعل مع الريل (مشاهدين / لايكات / مشاركات / إعادة نشر / حفظ). صاحب الريل أو مودريتور بس. */
    public function audience(Request $request, $id)
    {
        $uid = $this->uid($request);
        $data = $this->reels->audience(
            $uid,
            (int) $id,
            (string) $request->query('kind', 'views'),
            (int) $request->query('page', 1),
            (int) $request->query('per_page', 20),
            $this->isModerator($uid)
        );
        if ($data === null) {
            return $this->apiError('Reel not found.', null, 404);
        }

        return $this->apiSuccess($data['items'], 'Reel audience retrieved successfully.', 200, [
            'counts'   => $data['counts'],
            'has_more' => $data['has_more'],
            'kind'     => $data['kind'],
        ]);
    }

    /** GET /reels/media/signed/{id}/{variant}?u=..&expires=..&signature=.. — بعد middleware signed:relative. */
    public function signed(Request $request, $id, $variant)
    {
        $uid = (int) $request->query('u');
        if ($uid <= 0 || !in_array($variant, ['file', 'thumbnail', 'download'], true)) {
            return $this->apiError('File not found.', null, 404);
        }
        $m = $this->mediaFor($uid, (int) $id);
        if ($m && $variant === 'download' && !$this->mayDownload($uid, (int) $id)) { // الإذن بيتفحص تاني وقت التحميل: لو صاحب الريل قفل التحميل بعد إنشاء الرابط، الرابط يبطل
            return $this->apiError('The creator turned off downloads for this reel.', null, 403);
        }
        $rel = $m ? (string) ($variant === 'thumbnail' ? ($m->thumbnail_path ?? '') : $m->stored_path) : '';
        if ($rel === '') {
            return $this->apiError('File not found.', null, 404);
        }
        $path = FileUploadService::absolutePath($rel);
        if (!is_file($path)) {
            return $this->apiError('File not found on server.', null, 404);
        }

        // تحميل: الملف بيتنزّل (attachment) بدل ما يتشغّل — بنفس الحماية (CSP sandbox + nosniff).
        if ($variant === 'download') {
            return response()->download($path, 'reel-' . (int) $id . '.mp4', [
                'Content-Type'                 => 'video/mp4',
                'X-Content-Type-Options'       => 'nosniff',
                'Content-Security-Policy'      => "sandbox; default-src 'none'",
                'Cross-Origin-Resource-Policy' => 'cross-origin',
                'Cache-Control'                => 'private, no-store',
            ]);
        }

        // الفيديو mp4 دايمًا (اتحوّل وقت الرفع) والصورة المصغّرة JPEG. BinaryFileResponse بيدعم Range (تقديم/تأخير الفيديو).
        $isThumb = $variant === 'thumbnail';

        return response()->file($path, [
            'Content-Type'                 => $isThumb ? 'image/jpeg' : 'video/mp4',
            'Content-Disposition'          => 'inline; filename="' . ($isThumb ? 'thumbnail.jpg' : 'reel.mp4') . '"',
            'X-Content-Type-Options'       => 'nosniff',
            'Content-Security-Policy'      => "sandbox; default-src 'none'; img-src 'self' data:; media-src 'self'",
            'Cross-Origin-Resource-Policy' => 'cross-origin',
            // the signed url is stable for a whole window (ReelService::stableExpiry), so the browser may keep the file and not download it again
            'Cache-Control'                => 'private, max-age=3600',
        ]);
    }

    /** التحميل مسموح؟ صاحب الريل دايمًا، وغيره بس لو صاحب الريل فعّل allow_download (والريل ظاهر ليه). */
    private function mayDownload(int $uid, int $reelId): bool
    {
        $r = $this->reels->find($uid, $reelId, $this->isModerator($uid));

        return $r && ((int) $r->user_id === $uid || (bool) $r->allow_download);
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
