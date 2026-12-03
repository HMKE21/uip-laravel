<?php

namespace App\Services\Deen;

use App\Services\AuditLogService;
use App\Services\ContentSafetyService;
use App\Services\NotificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — تفاعل المستخدمين مع الحلقات المسجّلة: إعجاب بالدرس، تعليقات وردود (مستوى واحد)، وإعجاب بالتعليق.
 *
 * - المشاهدة والقراءة مفتوحة زي الحلقات نفسها (الزائر يشوف الإعجابات والتعليقات)، والكتابة (إعجاب / تعليق / رد / حذف تعليقي) لمستخدم مسجّل.
 * - الاسم الظاهر للناس أول كلمتين من الاسم بس (من غير بريد ولا رقم حساب). الإدارة بتشوف الاسم الكامل ورقم الحساب.
 * - التعليق بيتفحص بنفس فلتر المحتوى بتاع المنصة (ContentSafetyService) قبل الحفظ، وفيه حد للتكرار والسرعة.
 * - الإدارة (deen.manage أو deen.review): أرقام التفاعل، كل التعليقات والإعجابات، وإخفاء / حذف / استرجاع تعليق. كل إجراء بيتسجّل في
 *   deen_recorded_revisions (subject_type = comment) وفي audit_logs.
 * الأخطاء المتوقعة بتترمي DeenReviewException والكنترولر بيحوّلها لـ apiError.
 */
class DeenRecordedSocialService
{
    private const S = 'deen_recorded_series';
    private const L = 'deen_recorded_lessons';
    private const V = 'deen_recorded_revisions';
    private const LK = 'deen_recorded_likes';
    private const C = 'deen_recorded_comments';
    private const CL = 'deen_recorded_comment_likes';

    public const COMMENT_MAX = 1000;
    public const PAGE = 10;
    private const REPLIES_CAP = 200;
    private const RATE_WINDOW_MIN = 10;
    private const RATE_MAX = 8;

    private static ?bool $ready = null;

    public function __construct(private AuditLogService $audit, private NotificationService $notifications)
    {
    }

    // ------------------------------------------------------------------ عام

    public static function socialReady(): bool
    {
        if (self::$ready === true) {
            return true;
        }
        $ok = Schema::hasTable(self::LK) && Schema::hasTable(self::C) && Schema::hasTable(self::CL);
        if ($ok) {
            self::$ready = true;
        }

        return $ok;
    }

    private function guardAdmin(): void
    {
        if (!DeenRecorded::tablesReady() || !self::socialReady()) {
            throw new DeenReviewException('recorded_not_ready', 'Recorded study circles tables are missing. Run php artisan migrate.', 503);
        }
    }

    private function guard(): void
    {
        if (!DeenRecorded::enabled()) {
            throw new DeenReviewException('recorded_disabled', 'Recorded study circles are switched off right now.', 503);
        }
        $this->guardAdmin();
    }

    private function iso($v): ?string
    {
        return $v ? Carbon::parse($v)->toIso8601String() : null;
    }

    /** درس منشور داخل سلسلة منشورة، وإلا 404. */
    private function lesson(int $lessonId): object
    {
        $l = DB::table(self::L . ' as l')->join(self::S . ' as s', 's.id', '=', 'l.series_id')
            ->where('l.id', $lessonId)->where('l.status', DeenRecorded::L_PUBLISHED)->where('s.status', DeenRecorded::S_PUBLISHED)
            ->first(['l.id', 'l.series_id', 'l.title']);
        if (!$l) {
            throw new DeenReviewException('lesson_not_found', 'This lesson was not found or is not available.', 404);
        }

        return $l;
    }

    /** الاسم الظاهر للناس: أول كلمتين بس. */
    private function publicName(?string $full): string
    {
        $parts = preg_split('/\s+/u', trim((string) $full), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $name = mb_substr(implode(' ', array_slice($parts, 0, 2)), 0, 40);

        return $name !== '' ? $name : 'مستخدم';
    }

    /** @param list<int> $ids @return array<int,string> */
    private function names(array $ids, bool $full = false): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('users')->whereIn('id', $ids)->get(['id', 'full_name']) as $u) {
            $out[(int) $u->id] = $full ? (string) $u->full_name : $this->publicName($u->full_name);
        }

        return $out;
    }

    // ------------------------------------------------------------------ المستخدم: قراءة

    /** @param list<int> $commentIds @return array<int,bool> */
    private function likedSet(int $uid, array $commentIds): array
    {
        if ($uid <= 0 || $commentIds === []) {
            return [];
        }
        $out = [];
        foreach (DB::table(self::CL)->where('user_id', $uid)->whereIn('comment_id', $commentIds)->pluck('comment_id') as $id) {
            $out[(int) $id] = true;
        }

        return $out;
    }

    private function commentOut(object $c, array $names, array $liked, int $uid, array $replies = []): array
    {
        $name = $names[(int) $c->user_id] ?? 'مستخدم';

        return [
            'id' => (int) $c->id, 'parent_id' => $c->parent_id !== null ? (int) $c->parent_id : null,
            'body' => $c->body, 'created_at' => $this->iso($c->created_at),
            'likes' => (int) $c->likes_count, 'liked' => isset($liked[(int) $c->id]),
            'mine' => $uid > 0 && (int) $c->user_id === $uid,
            'user' => ['name' => $name, 'initial' => mb_substr($name, 0, 1)],
            'replies' => $replies,
        ];
    }

    private function likesOf(int $lessonId): int
    {
        return (int) DB::table(self::LK)->where('lesson_id', $lessonId)->count();
    }

    /** عدد التعليقات الظاهرة (تعليقات + ردود) على الدرس: الرد على تعليق مخفي أو محذوف مش بيتحسب. */
    private function visibleTotal(int $lessonId): int
    {
        return (int) DB::table(self::C . ' as c')->leftJoin(self::C . ' as p', 'p.id', '=', 'c.parent_id')
            ->where('c.lesson_id', $lessonId)->where('c.status', 'visible')
            ->where(fn ($q) => $q->whereNull('c.parent_id')->orWhere('p.status', 'visible'))->count();
    }

    /**
     * كل تفاعل الدرس في طلب واحد: عدد الإعجابات + هل أعجبني + عدد التعليقات + صفحة تعليقات (الأحدث أولًا) بردودها.
     * الصفحات اللي بعد الأولى بتطلب نفس الدالة بـ page أكبر.
     */
    public function lessonSocial(int $uid, int $lessonId, int $page): array
    {
        $this->guard();
        $this->lesson($lessonId);
        $page = max(1, min($page, 500));
        $per = self::PAGE;

        $rows = DB::table(self::C)->where('lesson_id', $lessonId)->where('status', 'visible')->whereNull('parent_id')
            ->orderByDesc('id')->offset(($page - 1) * $per)->limit($per + 1)->get()->all();
        $more = count($rows) > $per;
        $rows = array_slice($rows, 0, $per);

        $ids = array_map(fn ($r) => (int) $r->id, $rows);
        $replies = $ids === [] ? [] : DB::table(self::C)->whereIn('parent_id', $ids)->where('status', 'visible')
            ->orderBy('id')->limit(self::REPLIES_CAP)->get()->all();

        $userIds = array_merge(array_map(fn ($r) => (int) $r->user_id, $rows), array_map(fn ($r) => (int) $r->user_id, $replies));
        $names = $this->names($userIds);
        $liked = $this->likedSet($uid, array_merge($ids, array_map(fn ($r) => (int) $r->id, $replies)));

        $byParent = [];
        foreach ($replies as $r) {
            $byParent[(int) $r->parent_id][] = $this->commentOut($r, $names, $liked, $uid);
        }
        $items = [];
        foreach ($rows as $r) {
            $items[] = $this->commentOut($r, $names, $liked, $uid, $byParent[(int) $r->id] ?? []);
        }

        return [
            'lesson_id' => $lessonId,
            'likes' => $this->likesOf($lessonId),
            'liked' => $uid > 0 && DB::table(self::LK)->where('user_id', $uid)->where('lesson_id', $lessonId)->exists(),
            'comments_total' => $this->visibleTotal($lessonId),
            'items' => $items, 'page' => $page, 'per_page' => $per, 'has_more' => $more,
        ];
    }

    // ------------------------------------------------------------------ المستخدم: كتابة

    /** إعجاب / إلغاء إعجاب بالدرس (idempotent: نفس الطلب مرتين ما بيغيّرش حاجة). */
    public function setLessonLike(int $uid, int $lessonId, bool $on): array
    {
        $this->guard();
        $l = $this->lesson($lessonId);
        if ($on) {
            DB::table(self::LK)->insertOrIgnore(['user_id' => $uid, 'lesson_id' => $lessonId, 'series_id' => (int) $l->series_id, 'created_at' => now()]);
        } else {
            DB::table(self::LK)->where('user_id', $uid)->where('lesson_id', $lessonId)->delete();
        }

        return ['lesson_id' => $lessonId, 'liked' => $on, 'likes' => $this->likesOf($lessonId)];
    }

    public function addComment(int $uid, int $lessonId, string $body, ?int $parentId): array
    {
        $this->guard();
        $l = $this->lesson($lessonId);
        $text = DeenHalaqat::clean($body, self::COMMENT_MAX) ?? '';
        if (mb_strlen($text) < 2) {
            throw new DeenReviewException('comment_empty', 'Write a comment first.', 422);
        }
        // نفس فلتر المحتوى بتاع المنصة: ContentBlockedException بتتحوّل لرد "محتوى غير مسموح" تلقائيًا
        app(ContentSafetyService::class)->assertText($text, false, 'text');

        $recent = DB::table(self::C)->where('user_id', $uid)->where('created_at', '>=', now()->subMinutes(self::RATE_WINDOW_MIN))->count();
        if ($recent >= self::RATE_MAX) {
            throw new DeenReviewException('comment_rate', 'You are commenting too fast. Please wait a few minutes.', 429);
        }
        if (DB::table(self::C)->where('user_id', $uid)->where('lesson_id', $lessonId)->where('body', $text)->where('created_at', '>=', now()->subMinutes(2))->exists()) {
            throw new DeenReviewException('comment_duplicate', 'You already posted this comment.', 422);
        }

        $parent = null;
        if ($parentId) {
            $p = DB::table(self::C)->where('id', $parentId)->where('lesson_id', $lessonId)->where('status', 'visible')->first();
            if (!$p) {
                throw new DeenReviewException('comment_not_found', 'The comment you are replying to is not available.', 404);
            }
            // الرد على رد بيتحط تحت التعليق الأصلي (مستوى واحد بس)
            $parent = $p->parent_id !== null ? (int) $p->parent_id : (int) $p->id;
            $top = DB::table(self::C)->where('id', $parent)->where('status', 'visible')->exists();
            if (!$top) {
                throw new DeenReviewException('comment_not_found', 'The comment you are replying to is not available.', 404);
            }
        }

        $id = DB::table(self::C)->insertGetId([
            'series_id' => (int) $l->series_id, 'lesson_id' => $lessonId, 'user_id' => $uid, 'parent_id' => $parent,
            'body' => $text, 'status' => 'visible', 'likes_count' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $c = DB::table(self::C)->where('id', $id)->first();

        // رد على تعليق حد تاني: إشعار لصاحب التعليق الأصلي (مش لو رد على نفسه). الفشل مبيكسرش النشر.
        if ($parent) {
            try {
                $owner = (int) DB::table(self::C)->where('id', $parent)->value('user_id');
                if ($owner && $owner !== $uid) {
                    $who = $this->names([$uid])[$uid] ?? '';
                    $this->notifications->notify($owner, 'deen_recorded_reply', ($who !== '' ? $who . ' ' : '') . 'رد على تعليقك', mb_substr($text, 0, 140),
                        '/deen/halaqat/recorded/' . (int) $l->series_id . '?l=' . $lessonId);
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return [
            'comment' => $this->commentOut($c, $this->names([$uid]), [], $uid),
            'comments_total' => $this->visibleTotal($lessonId),
        ];
    }

    /** صاحب التعليق بيمسح تعليقه (بيختفي من الكل؛ السجل بيفضل للإدارة). */
    public function deleteOwnComment(int $uid, int $commentId): array
    {
        $this->guard();
        $c = DB::table(self::C)->where('id', $commentId)->where('user_id', $uid)->where('status', '!=', 'deleted')->first();
        if (!$c) {
            throw new DeenReviewException('comment_not_found', 'This comment was not found.', 404);
        }
        DB::table(self::C)->where('id', $commentId)->update(['status' => 'deleted', 'updated_at' => now()]);

        return ['id' => $commentId, 'comments_total' => $this->visibleTotal((int) $c->lesson_id)];
    }

    public function setCommentLike(int $uid, int $commentId, bool $on): array
    {
        $this->guard();
        $c = DB::table(self::C)->where('id', $commentId)->where('status', 'visible')->first();
        if (!$c) {
            throw new DeenReviewException('comment_not_found', 'This comment was not found.', 404);
        }
        if ($on) {
            DB::table(self::CL)->insertOrIgnore(['user_id' => $uid, 'comment_id' => $commentId, 'created_at' => now()]);
        } else {
            DB::table(self::CL)->where('user_id', $uid)->where('comment_id', $commentId)->delete();
        }
        $n = (int) DB::table(self::CL)->where('comment_id', $commentId)->count();
        DB::table(self::C)->where('id', $commentId)->update(['likes_count' => $n]);

        return ['id' => $commentId, 'liked' => $on, 'likes' => $n];
    }

    // ------------------------------------------------------------------ الإدارة

    private function log(int $commentId, string $action, ?string $from, ?string $to, ?int $actorId, ?string $note, ?string $ip): void
    {
        DB::table(self::V)->insert([
            'subject_type' => 'comment', 'subject_id' => $commentId, 'action' => 'comment_' . $action,
            'from_status' => $from, 'to_status' => $to, 'actor_id' => $actorId,
            'note' => $note !== null ? mb_substr($note, 0, 1000) : null, 'ip_address' => $ip, 'created_at' => now(),
        ]);
        try {
            $this->audit->record($actorId, 'deen.recorded.comment.' . $action, 'deen_recorded_comment', $commentId,
                $from !== null ? ['status' => $from] : null, $to !== null ? ['status' => $to] : null, $ip);
        } catch (\Throwable $e) {
            report($e); // الـ audit مبيكسرش العملية
        }
    }

    public function overview(): array
    {
        $this->guardAdmin();
        $byStatus = DB::table(self::C)->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->all();
        $week = now()->subDays(7);
        $top = fn (string $metric) => DB::table(($metric === 'likes' ? self::LK : self::C) . ' as x')
            ->join(self::L . ' as l', 'l.id', '=', 'x.lesson_id')->join(self::S . ' as s', 's.id', '=', 'l.series_id')
            ->when($metric === 'comments', fn ($q) => $q->where('x.status', 'visible'))
            ->groupBy('l.id', 'l.title', 's.id', 's.title')->orderByDesc('n')->orderBy('l.id')->limit(10)
            ->selectRaw('l.id as lesson_id, l.title as lesson_title, s.id as series_id, s.title as series_title, COUNT(*) as n')->get()
            ->map(fn ($r) => ['lesson_id' => (int) $r->lesson_id, 'lesson_title' => $r->lesson_title, 'series_id' => (int) $r->series_id, 'series_title' => $r->series_title, 'count' => (int) $r->n])->all();

        return [
            'enabled' => DeenRecorded::enabled(),
            'likes' => (int) DB::table(self::LK)->count(),
            'likers' => (int) DB::table(self::LK)->distinct()->count('user_id'),
            'comments' => [
                'visible' => (int) ($byStatus['visible'] ?? 0), 'hidden' => (int) ($byStatus['hidden'] ?? 0), 'deleted' => (int) ($byStatus['deleted'] ?? 0),
                'commenters' => (int) DB::table(self::C)->distinct()->count('user_id'),
            ],
            'comment_likes' => (int) DB::table(self::CL)->count(),
            'last7' => [
                'likes' => (int) DB::table(self::LK)->where('created_at', '>=', $week)->count(),
                'comments' => (int) DB::table(self::C)->where('created_at', '>=', $week)->count(),
            ],
            'top_liked' => $top('likes'),
            'top_commented' => $top('comments'),
        ];
    }

    private function adminPage(array $f): array
    {
        return [max(1, min((int) ($f['page'] ?? 1), 10000)), max(1, min((int) ($f['per_page'] ?? 20), 50))];
    }

    /** @param array{status?:?string,series_id?:?int,lesson_id?:?int,q?:?string,user_id?:?int,page?:int,per_page?:int} $f */
    public function adminComments(array $f): array
    {
        $this->guardAdmin();
        [$page, $per] = $this->adminPage($f);
        $q = DB::table(self::C . ' as c')->join(self::L . ' as l', 'l.id', '=', 'c.lesson_id')->join(self::S . ' as s', 's.id', '=', 'c.series_id')
            ->leftJoin('users as u', 'u.id', '=', 'c.user_id');
        $status = (string) ($f['status'] ?? 'all');
        if (in_array($status, ['visible', 'hidden', 'deleted'], true)) {
            $q->where('c.status', $status);
        }
        if (!empty($f['series_id'])) {
            $q->where('c.series_id', (int) $f['series_id']);
        }
        if (!empty($f['lesson_id'])) {
            $q->where('c.lesson_id', (int) $f['lesson_id']);
        }
        if (!empty($f['user_id'])) {
            $q->where('c.user_id', (int) $f['user_id']);
        }
        $term = trim((string) ($f['q'] ?? ''));
        if ($term !== '') {
            $q->where('c.body', 'like', '%' . DeenHalaqat::likeEscape(mb_substr($term, 0, 80)) . '%');
        }
        $total = (int) (clone $q)->count();
        $rows = $q->orderByDesc('c.id')->offset(($page - 1) * $per)->limit($per)
            ->get(['c.id', 'c.parent_id', 'c.body', 'c.status', 'c.likes_count', 'c.created_at', 'c.moderated_at', 'c.moderation_note', 'c.user_id',
                'u.full_name as user_name', 'l.id as lesson_id', 'l.title as lesson_title', 's.id as series_id', 's.title as series_title'])->all();

        return [
            'items' => array_map(fn ($r) => [
                'id' => (int) $r->id, 'parent_id' => $r->parent_id !== null ? (int) $r->parent_id : null, 'body' => $r->body, 'status' => $r->status,
                'likes' => (int) $r->likes_count, 'created_at' => $this->iso($r->created_at), 'moderated_at' => $this->iso($r->moderated_at), 'note' => $r->moderation_note,
                'user' => ['id' => (int) $r->user_id, 'name' => $r->user_name ?: '—'],
                'lesson' => ['id' => (int) $r->lesson_id, 'title' => $r->lesson_title], 'series' => ['id' => (int) $r->series_id, 'title' => $r->series_title],
            ], $rows),
            'page' => $page, 'per_page' => $per, 'total' => $total, 'has_more' => $page * $per < $total,
        ];
    }

    /** @param array{series_id?:?int,lesson_id?:?int,page?:int,per_page?:int} $f */
    public function adminLikes(array $f): array
    {
        $this->guardAdmin();
        [$page, $per] = $this->adminPage($f);
        $q = DB::table(self::LK . ' as k')->join(self::L . ' as l', 'l.id', '=', 'k.lesson_id')->join(self::S . ' as s', 's.id', '=', 'k.series_id')
            ->leftJoin('users as u', 'u.id', '=', 'k.user_id');
        if (!empty($f['series_id'])) {
            $q->where('k.series_id', (int) $f['series_id']);
        }
        if (!empty($f['lesson_id'])) {
            $q->where('k.lesson_id', (int) $f['lesson_id']);
        }
        $total = (int) (clone $q)->count();
        $rows = $q->orderByDesc('k.id')->offset(($page - 1) * $per)->limit($per)
            ->get(['k.id', 'k.user_id', 'k.created_at', 'u.full_name as user_name', 'l.id as lesson_id', 'l.title as lesson_title', 's.id as series_id', 's.title as series_title'])->all();

        return [
            'items' => array_map(fn ($r) => [
                'id' => (int) $r->id, 'created_at' => $this->iso($r->created_at), 'user' => ['id' => (int) $r->user_id, 'name' => $r->user_name ?: '—'],
                'lesson' => ['id' => (int) $r->lesson_id, 'title' => $r->lesson_title], 'series' => ['id' => (int) $r->series_id, 'title' => $r->series_title],
            ], $rows),
            'page' => $page, 'per_page' => $per, 'total' => $total, 'has_more' => $page * $per < $total,
        ];
    }

    /** hide (visible → hidden) · delete (أي حالة → deleted) · restore (hidden/deleted → visible). */
    public function moderate(int $commentId, string $action, ?string $note, ?int $actorId, ?string $ip): array
    {
        $this->guardAdmin();
        $c = DB::table(self::C)->where('id', $commentId)->first();
        if (!$c) {
            throw new DeenReviewException('comment_not_found', 'This comment was not found.', 404);
        }
        $from = (string) $c->status;
        $to = match ($action) {
            'hide' => $from === 'visible' ? 'hidden' : null,
            'delete' => $from !== 'deleted' ? 'deleted' : null,
            'restore' => in_array($from, ['hidden', 'deleted'], true) ? 'visible' : null,
            default => null,
        };
        if ($to === null) {
            throw new DeenReviewException('invalid_transition', 'This action is not possible for the comment in its current state.', 422);
        }
        $note = DeenHalaqat::clean($note, 300);
        DB::table(self::C)->where('id', $commentId)->update([
            'status' => $to, 'moderated_by' => $actorId, 'moderation_note' => $note, 'moderated_at' => now(), 'updated_at' => now(),
        ]);
        $this->log($commentId, $action, $from, $to, $actorId, $note, $ip);

        // صاحب التعليق يعرف إن الإدارة أخفت / حذفت تعليقه (والسبب لو اتكتب)
        if (in_array($to, ['hidden', 'deleted'], true) && (int) $c->user_id !== (int) $actorId) {
            try {
                $this->notifications->notify((int) $c->user_id, 'deen_recorded_moderated', $to === 'hidden' ? 'الإدارة أخفت تعليقك' : 'الإدارة حذفت تعليقك',
                    $note ?: mb_substr((string) $c->body, 0, 140), '/deen/halaqat/recorded/' . (int) $c->series_id . '?l=' . (int) $c->lesson_id);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return ['id' => $commentId, 'status' => $to];
    }
}
