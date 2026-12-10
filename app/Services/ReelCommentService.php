<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * كومنتات الريلز (بند 4): عرض / ردود / إضافة / حذف / لايك — بنفس نمط PostInteractionService (مستويين: كومنت + ردود).
 *
 *  - كل عملية بتعدّي على ReelService::find (الرؤية: حظر / بروفايل مقفول / خصوصية الريل) ولازم الريل يكون published.
 *  - comments_mode: everyone = الكل، followers = اللي بيتابعوا صاحب الريل بس، none = مقفولة. صاحب الريل دايمًا يقدر يكتب.
 *    القراءة مفتوحة لأي حد يقدر يشوف الريل حتى لو الكتابة مقفولة.
 *  - الحذف: صاحب الكومنت، أو صاحب الريل، أو مودريتور. حذف كومنت أب بيحذف ردوده معاه، والعدّادات بتتظبط.
 *  - اللايك idempotent (POST = on، DELETE = off) والعدّاد بيتحسب من الجدول نفسه عشان ما يتفكش مع الضغط المتزامن.
 *  - الإشعارات: reel_comment لصاحب الريل، و reel_reply لصاحب الكومنت اللي اتردّ عليه (لو غير صاحب الريل).
 */
class ReelCommentService
{
    private const MAX_PER_PAGE = 50;

    public function __construct(
        private ReelService $reels,
        private ReelNotifier $notifier,
        private MessagingService $messaging
    ) {
    }

    // ---------------------------------------------------------------- قراءة

    /**
     * كومنتات المستوى الأول — sort: top (الأكتر لايكات) | new (الأحدث).
     *
     * @return array{items:array,has_more:bool,can_comment:bool,comments_mode:string,total:?int}
     * @throws \RuntimeException
     */
    public function comments(int $uid, int $reelId, string $sort, int $page, int $perPage, bool $isModerator = false): array
    {
        $reel = $this->target($uid, $reelId, $isModerator);
        [$page, $perPage] = $this->paging($page, $perPage);

        $q = $this->query($uid)->where('c.reel_id', $reelId)->whereNull('c.parent_id');
        $sort === 'new' ? $q->orderByDesc('c.id') : $q->orderByDesc('c.likes_count')->orderByDesc('c.id');
        $rows = $q->offset(($page - 1) * $perPage)->limit($perPage + 1)->get(['c.*', 'u.full_name', 'u.avatar_path'])->all();
        $hasMore = count($rows) > $perPage;
        $rows = array_slice($rows, 0, $perPage);

        $ctx = $this->context($uid, $reel, $rows, $isModerator);
        $showCounts = (int) $reel->user_id === $uid || !(bool) $reel->hide_counts;

        return [
            'items'         => array_map(fn ($r) => $this->shape($r, $uid, $ctx), $rows),
            'has_more'      => $hasMore,
            'can_comment'   => $this->canComment($uid, $reel),
            'comments_mode' => (string) $reel->comments_mode,
            'total'         => $showCounts ? (int) $reel->comments_count : null,
        ];
    }

    /**
     * ردود كومنت (الأقدم الأول).
     *
     * @return array{items:array,has_more:bool}
     * @throws \RuntimeException
     */
    public function replies(int $uid, int $commentId, int $page, int $perPage, bool $isModerator = false): array
    {
        $parent = $this->comment($commentId);
        $reel = $this->target($uid, (int) $parent->reel_id, $isModerator);
        [$page, $perPage] = $this->paging($page, $perPage);

        $rows = $this->query($uid)->where('c.parent_id', $commentId)->orderBy('c.id')
            ->offset(($page - 1) * $perPage)->limit($perPage + 1)->get(['c.*', 'u.full_name', 'u.avatar_path'])->all();
        $hasMore = count($rows) > $perPage;
        $rows = array_slice($rows, 0, $perPage);
        $ctx = $this->context($uid, $reel, $rows, $isModerator);

        return ['items' => array_map(fn ($r) => $this->shape($r, $uid, $ctx), $rows), 'has_more' => $hasMore];
    }

    // ---------------------------------------------------------------- كتابة

    /**
     * إضافة كومنت (أو رد لو parentId). الرد على رد بيتحط تحت نفس الأب (مستويين بس).
     *
     * @return array<string,mixed> الكومنت الجديد (نفس شكل القائمة)
     * @throws \RuntimeException
     */
    public function add(int $uid, int $reelId, string $body, ?int $parentId = null, bool $isModerator = false): array
    {
        $reel = $this->target($uid, $reelId, $isModerator);
        $body = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $body));
        if ($body === '') {
            throw new \RuntimeException('Comment cannot be empty.');
        }
        if (mb_strlen($body) > $this->maxLength()) {
            throw new \RuntimeException('The comment is too long.');
        }
        if (!$this->canComment($uid, $reel)) {
            throw new \RuntimeException($reel->comments_mode === 'none' ? 'Comments are turned off for this reel.' : 'Comments are limited on this reel.');
        }

        $parent = null;
        if ($parentId) {
            $parent = DB::table('reel_comments')->where('id', $parentId)->where('reel_id', $reelId)->whereNull('deleted_at')->first();
            if (!$parent || $this->notifier->blocked($uid, (int) $parent->user_id)) {
                throw new \RuntimeException('The comment you are replying to is not available.');
            }
            if ($parent->parent_id) { // مستويين بس: الرد على رد بيتحط تحت نفس الأب
                $top = DB::table('reel_comments')->where('id', $parent->parent_id)->whereNull('deleted_at')->first();
                if (!$top) {
                    throw new \RuntimeException('The comment you are replying to is not available.');
                }
                $parent = $top;
            }
        }

        $id = DB::transaction(function () use ($uid, $reelId, $body, $parent) {
            $cid = (int) DB::table('reel_comments')->insertGetId([
                'reel_id' => $reelId, 'user_id' => $uid, 'parent_id' => $parent ? (int) $parent->id : null, 'body' => $body, 'created_at' => now(),
            ]);
            DB::table('reels')->where('id', $reelId)->increment('comments_count');
            if ($parent) {
                DB::table('reel_comments')->where('id', $parent->id)->increment('replies_count');
            }

            return $cid;
        });

        $this->notifier->notify((int) $reel->user_id, $uid, 'reel_comment', 'commented on your reel', $reelId, $body);
        if ($parent && (int) $parent->user_id !== (int) $reel->user_id) {
            $this->notifier->notify((int) $parent->user_id, $uid, 'reel_reply', 'replied to your comment', $reelId, $body);
        }

        $row = $this->query($uid)->where('c.id', $id)->first(['c.*', 'u.full_name', 'u.avatar_path']);

        return $this->shape($row, $uid, $this->context($uid, $reel, [$row], $isModerator));
    }

    /**
     * تعديل الكومنت: صاحبه بس (حتى المودريتور وصاحب الريل مبيعدّلوش كلام غيرهم)، بنفس قواعد الإضافة، وبيتعلّم edited_at.
     *
     * @return array<string,mixed> الكومنت بعد التعديل
     * @throws \RuntimeException
     */
    public function edit(int $uid, int $commentId, string $body, bool $isModerator = false): array
    {
        $c = $this->comment($commentId);
        if ((int) $c->user_id !== $uid) {
            throw new \RuntimeException('You can only edit your own comment.');
        }
        $reel = $this->target($uid, (int) $c->reel_id, $isModerator);
        $body = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $body));
        if ($body === '') {
            throw new \RuntimeException('Comment cannot be empty.');
        }
        if (mb_strlen($body) > $this->maxLength()) {
            throw new \RuntimeException('The comment is too long.');
        }
        if ($body !== $c->body) {
            DB::table('reel_comments')->where('id', $commentId)->update(['body' => $body, 'edited_at' => now()]);
        }

        $row = $this->query($uid)->where('c.id', $commentId)->first(['c.*', 'u.full_name', 'u.avatar_path']);
        if (!$row) {
            throw new \RuntimeException('Comment not found.');
        }

        return $this->shape($row, $uid, $this->context($uid, $reel, [$row], $isModerator));
    }

    /**
     * حذف: صاحب الكومنت، أو صاحب الريل، أو مودريتور.
     *
     * @return array{removed:int,comments_count:int} removed = عدد اللي اتحذف فعلًا (الكومنت + ردوده)
     * @throws \RuntimeException
     */
    public function delete(int $uid, int $commentId, bool $isModerator = false): array
    {
        $c = $this->comment($commentId);
        $reel = DB::table('reels')->where('id', $c->reel_id)->first(['id', 'user_id']);
        if (!$reel || ((int) $c->user_id !== $uid && (int) $reel->user_id !== $uid && !$isModerator)) {
            throw new \RuntimeException('Comment not found.');
        }

        $removed = DB::transaction(function () use ($c) {
            $n = 1;
            if (!$c->parent_id) {
                $n += DB::table('reel_comments')->where('parent_id', $c->id)->whereNull('deleted_at')->update(['deleted_at' => now()]);
            } else {
                DB::table('reel_comments')->where('id', $c->parent_id)->where('replies_count', '>', 0)->decrement('replies_count');
            }
            DB::table('reel_comments')->where('id', $c->id)->update(['deleted_at' => now()]);
            DB::table('reels')->where('id', $c->reel_id)->update(['comments_count' => DB::raw('GREATEST(comments_count - ' . (int) $n . ', 0)')]);

            return $n;
        });

        return ['removed' => $removed, 'comments_count' => (int) DB::table('reels')->where('id', $c->reel_id)->value('comments_count')];
    }

    /**
     * لايك على كومنت (idempotent: on = true بيضيف لو مش موجود، on = false بيشيل لو موجود).
     *
     * @return array{liked_by_me:bool,likes_count:int}
     * @throws \RuntimeException
     */
    public function setLike(int $uid, int $commentId, bool $on, bool $isModerator = false): array
    {
        $c = $this->comment($commentId);
        $this->target($uid, (int) $c->reel_id, $isModerator);
        if ($this->notifier->blocked($uid, (int) $c->user_id)) {
            throw new \RuntimeException('Comment not found.');
        }

        DB::transaction(function () use ($uid, $commentId, $on) {
            if ($on) {
                DB::table('reel_comment_likes')->insertOrIgnore(['comment_id' => $commentId, 'user_id' => $uid, 'created_at' => now()]);
            } else {
                DB::table('reel_comment_likes')->where('comment_id', $commentId)->where('user_id', $uid)->delete();
            }
            DB::table('reel_comments')->where('id', $commentId)->update(['likes_count' => DB::table('reel_comment_likes')->where('comment_id', $commentId)->count()]);
        });

        return ['liked_by_me' => $on, 'likes_count' => (int) DB::table('reel_comments')->where('id', $commentId)->value('likes_count')];
    }

    // ---------------------------------------------------------------- helpers

    /** الريل لو منشور ومرئي للمستخدم، وإلا استثناء "Reel not found." */
    private function target(int $uid, int $reelId, bool $isModerator): object
    {
        $r = $this->reels->find($uid, $reelId, $isModerator);
        if (!$r || $r->deleted_at !== null || ($r->status !== 'published' && !$isModerator)) {
            throw new \RuntimeException('Reel not found.');
        }

        return $r;
    }

    private function comment(int $id): object
    {
        $c = DB::table('reel_comments')->where('id', $id)->whereNull('deleted_at')->first();
        if (!$c) {
            throw new \RuntimeException('Comment not found.');
        }

        return $c;
    }

    private function canComment(int $uid, object $reel): bool
    {
        if ((int) $reel->user_id === $uid) {
            return true;
        }

        return match ((string) $reel->comments_mode) {
            'everyone'  => true,
            'followers' => DB::table('post_follows')->where('follower_id', $uid)->where('followee_id', $reel->user_id)->exists(),
            default     => false,
        };
    }

    private function maxLength(): int
    {
        return max(50, (int) config('reels.max_comment', config('posts.max_comment', 2000)));
    }

    /** @return array{0:int,1:int} */
    private function paging(int $page, int $perPage): array
    {
        return [max(1, $page), min(self::MAX_PER_PAGE, max(1, $perPage))];
    }

    private function query(int $uid)
    {
        return DB::table('reel_comments as c')->join('users as u', 'u.id', '=', 'c.user_id')
            ->whereNull('c.deleted_at')->whereNull('u.deleted_at')
            ->whereRaw('NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_user_id = ? AND b.blocked_user_id = c.user_id) OR (b.blocker_user_id = c.user_id AND b.blocked_user_id = ?))', [$uid, $uid]);
    }

    /** @return array{liked:array,reel_owner:int,mod:bool} */
    private function context(int $uid, object $reel, array $rows, bool $isModerator): array
    {
        $ids = array_map(fn ($r) => (int) $r->id, $rows);

        return [
            'liked'      => $ids ? array_flip(DB::table('reel_comment_likes')->where('user_id', $uid)->whereIn('comment_id', $ids)->pluck('comment_id')->all()) : [],
            'reel_owner' => (int) $reel->user_id,
            'mod'        => $isModerator,
        ];
    }

    private function shape(object $r, int $uid, array $ctx): array
    {
        $mine = (int) $r->user_id === $uid;

        return [
            'id'            => (int) $r->id,
            'reel_id'       => (int) $r->reel_id,
            'parent_id'     => $r->parent_id ? (int) $r->parent_id : null,
            'body'          => $r->body,
            'likes_count'   => (int) $r->likes_count,
            'replies_count' => (int) $r->replies_count,
            'created_at'    => $r->created_at,
            'edited_at'     => $r->edited_at,
            'liked_by_me'   => isset($ctx['liked'][(int) $r->id]),
            'author'        => [
                'id'          => (int) $r->user_id,
                'full_name'   => $r->full_name,
                'avatar_path' => $this->messaging->isAvatarHidden((int) $r->user_id, $uid) ? null : $r->avatar_path,
                'is_author'   => (int) $r->user_id === $ctx['reel_owner'],
                'is_me'       => $mine,
            ],
            'can' => [
                'edit'   => $mine,
                'delete' => $mine || $uid === $ctx['reel_owner'] || $ctx['mod'],
            ],
        ];
    }
}
