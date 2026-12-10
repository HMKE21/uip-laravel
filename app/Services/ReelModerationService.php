<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * مراجعة الريلز للأدمن (بند 8): بلاغات الريلز، بلاغات الكومنتات، الريلز الموقوفة/المحذوفة (استرجاع)، و"شيء ما لا يعمل".
 * (نفس فكرة PostModerationService، والصلاحية posts.moderate متطبقة على الـ routes.)
 *
 *  - حالات البلاغ (reel_reports / reel_comment_reports): pending | actioned | dismissed.
 *  - القرار على بلاغ بيقفل كل البلاغات المعلّقة على نفس الهدف (ريل أو كومنت)، مش البلاغ ده لوحده.
 *  - "تجاهل" لريل اتوقّف تلقائي بسبب كتر البلاغات (archived + "Pending moderator review") بيرجّعه منشور.
 *  - الحذف ناعم (deleted_at + status=removed) والملفات بتتمسح بعد 30 يوم في posts:prune، فالاسترجاع متاح خلال المدة دي بس.
 *  - صاحب الريل بيوصله إشعار بالقرار (حذف / استرجاع) — ReelNotifier::notifySystem، وأي فشل بيتبلع.
 */
class ReelModerationService
{
    private const RESTORE_DAYS = 30;
    private const AUTO_HIDE_REASON = 'Pending moderator review';

    public function __construct(
        private ReelService $reels,
        private ReelCommentService $comments,
        private ReelNotifier $notifier
    ) {
    }

    // ---------------------------------------------------------------- إحصائيات

    /** @return array<string,mixed> */
    public function stats(): array
    {
        $byStatus = DB::table('reels')->whereNull('deleted_at')->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status')->all();

        return [
            'reels_by_status'          => $byStatus,
            'reels_last_7_days'        => (int) DB::table('reels')->whereNull('deleted_at')->where('status', 'published')->where('published_at', '>=', now()->subDays(7))->count(),
            'comments_last_7d'         => (int) DB::table('reel_comments')->whereNull('deleted_at')->where('created_at', '>=', now()->subDays(7))->count(),
            'active_creators_7d'       => (int) DB::table('reels')->whereNull('deleted_at')->where('published_at', '>=', now()->subDays(7))->distinct()->count('user_id'),
            'pending_reel_reports'     => (int) DB::table('reel_reports')->where('status', 'pending')->count(),
            'pending_comment_reports'  => (int) DB::table('reel_comment_reports')->where('status', 'pending')->count(),
            'held_reels'               => (int) ($byStatus['archived'] ?? 0),
            'restorable_reels'         => (int) DB::table('reels')->whereNotNull('deleted_at')->where('status', 'removed')->where('deleted_at', '>=', now()->subDays(self::RESTORE_DAYS))->count(),
            'open_feedback'            => (int) DB::table('reel_feedback')->where('status', 'open')->count(),
        ];
    }

    // ---------------------------------------------------------------- البلاغات

    /**
     * @param  string $kind   reel | comment
     * @param  string $status pending | actioned | dismissed | all
     * @return array{items:list<array<string,mixed>>,has_more:bool}
     */
    public function reports(int $adminId, string $kind, string $status, int $page, int $per): array
    {
        $per = max(1, min(50, $per));
        $page = max(1, $page);
        $isComment = $kind === 'comment';

        if ($isComment) {
            $q = DB::table('reel_comment_reports as r')
                ->join('reel_comments as c', 'c.id', '=', 'r.comment_id')
                ->join('reels as rl', 'rl.id', '=', 'r.reel_id')
                ->join('users as rep', 'rep.id', '=', 'r.reporter_id')
                ->join('users as au', 'au.id', '=', 'c.user_id');
            $cols = ['r.id', 'r.reel_id', 'r.comment_id', 'r.reason', 'r.details', 'r.status', 'r.resolution_notes', 'r.created_at',
                'rep.full_name as reporter_name', 'au.id as author_id', 'au.full_name as author_name',
                'c.body as comment_body', 'c.deleted_at as comment_deleted_at', 'rl.caption as reel_caption', 'rl.status as reel_status'];
        } else {
            $q = DB::table('reel_reports as r')
                ->join('reels as rl', 'rl.id', '=', 'r.reel_id')
                ->join('users as rep', 'rep.id', '=', 'r.reporter_id')
                ->join('users as au', 'au.id', '=', 'rl.user_id');
            $cols = ['r.id', 'r.reel_id', 'r.reason', 'r.details', 'r.status', 'r.resolution_notes', 'r.created_at',
                'rep.full_name as reporter_name', 'au.id as author_id', 'au.full_name as author_name',
                'rl.caption as reel_caption', 'rl.status as reel_status', 'rl.deleted_at as reel_deleted_at'];
        }
        if (in_array($status, ['pending', 'actioned', 'dismissed'], true)) {
            $q->where('r.status', $status);
        }
        $rows = $q->orderByDesc('r.id')->offset(($page - 1) * $per)->limit($per + 1)->get($cols)->all();
        $hasMore = count($rows) > $per;
        $rows = array_slice($rows, 0, $per);

        $reelIds = array_values(array_unique(array_map(fn ($r) => (int) $r->reel_id, $rows)));
        $pendingBy = [];
        $thumbs = [];
        if ($reelIds) {
            $pendingTable = $isComment ? 'reel_comment_reports' : 'reel_reports';
            $key = $isComment ? 'comment_id' : 'reel_id';
            $ids = array_values(array_unique(array_map(fn ($r) => (int) ($isComment ? $r->comment_id : $r->reel_id), $rows)));
            $pendingBy = DB::table($pendingTable)->whereIn($key, $ids)->where('status', 'pending')
                ->selectRaw("{$key} k, COUNT(*) c")->groupBy($key)->pluck('c', 'k')->all();
            $thumbs = $this->thumbnails($adminId, $reelIds);
        }

        return [
            'items' => array_map(function ($r) use ($isComment, $pendingBy, $thumbs) {
                $reelId = (int) $r->reel_id;
                $target = $isComment ? (int) $r->comment_id : $reelId;

                return [
                    'id'               => (int) $r->id,
                    'kind'             => $isComment ? 'comment' : 'reel',
                    'reel_id'          => $reelId,
                    'comment_id'       => $isComment ? (int) $r->comment_id : null,
                    'reason'           => $r->reason,
                    'details'          => $r->details,
                    'status'           => $r->status,
                    'resolution_notes' => $r->resolution_notes,
                    'created_at'       => $r->created_at,
                    'reporter_name'    => $r->reporter_name,
                    'author_id'        => (int) $r->author_id,
                    'author_name'      => $r->author_name,
                    'reel_caption'     => $r->reel_caption !== null ? mb_substr((string) $r->reel_caption, 0, 240) : null,
                    'reel_status'      => $r->reel_status,
                    'reel_removed'     => $isComment ? ($r->reel_status === 'removed') : ($r->reel_deleted_at !== null),
                    'comment_snippet'  => $isComment ? mb_substr((string) $r->comment_body, 0, 240) : null,
                    'comment_removed'  => $isComment ? ($r->comment_deleted_at !== null) : null,
                    'pending_for_target' => (int) ($pendingBy[$target] ?? 0),
                    'thumbnail_url'    => $thumbs[$reelId] ?? null,
                ];
            }, $rows),
            'has_more' => $hasMore,
        ];
    }

    /**
     * قرار على بلاغ.
     *   ريل:    dismiss | remove_reel
     *   كومنت:  dismiss | remove_comment
     *
     * @throws \RuntimeException
     */
    public function resolve(int $adminId, string $kind, int $reportId, string $action, ?string $note = null): void
    {
        $note = $this->clean($note, 500);
        if ($kind === 'comment') {
            $this->resolveComment($adminId, $reportId, $action, $note);

            return;
        }
        if ($kind !== 'reel') {
            throw new \RuntimeException('Invalid report type.');
        }
        if (!in_array($action, ['dismiss', 'remove_reel'], true)) {
            throw new \RuntimeException('Invalid action.');
        }
        $r = DB::table('reel_reports')->where('id', $reportId)->first();
        if (!$r) {
            throw new \RuntimeException('Report not found.');
        }

        $removedOwner = null;
        DB::transaction(function () use ($adminId, $r, $action, $note, &$removedOwner) {
            $reel = DB::table('reels')->where('id', $r->reel_id)->lockForUpdate()->first();
            if ($action === 'remove_reel' && $reel && $reel->deleted_at === null) {
                $this->takeDown((int) $reel->id, 'Removed after a report (' . $r->reason . ')');
                $removedOwner = (int) $reel->user_id;
            }
            DB::table('reel_reports')->where('reel_id', $r->reel_id)->where('status', 'pending')->update([
                'status'           => $action === 'dismiss' ? 'dismissed' : 'actioned',
                'reviewed_by'      => $adminId,
                'reviewed_at'      => now(),
                'resolution_notes' => $note,
            ]);
            if ($action === 'dismiss' && $reel && $reel->deleted_at === null) { // الريل اتوقّف تلقائي بسبب البلاغات؟ يرجع.
                DB::table('reels')->where('id', $reel->id)->where('status', 'archived')->where('removed_reason', self::AUTO_HIDE_REASON)
                    ->update(['status' => 'published', 'removed_reason' => null]);
            }
        });

        if ($removedOwner) {
            $this->notifier->notifySystem($removedOwner, 'reel_removed', 'Your reel was removed by a moderator', null, $this->reasonLine((string) $r->reason, $note));
        }
    }

    private function resolveComment(int $adminId, int $reportId, string $action, ?string $note): void
    {
        if (!in_array($action, ['dismiss', 'remove_comment'], true)) {
            throw new \RuntimeException('Invalid action.');
        }
        $r = DB::table('reel_comment_reports')->where('id', $reportId)->first();
        if (!$r) {
            throw new \RuntimeException('Report not found.');
        }

        $commentOwner = null;
        if ($action === 'remove_comment') {
            $c = DB::table('reel_comments')->where('id', $r->comment_id)->whereNull('deleted_at')->first(['id', 'user_id']);
            if ($c) { // لو الكومنت اتحذف قبل كده، بنقفل البلاغات بس.
                $this->comments->delete($adminId, (int) $c->id, true);
                $commentOwner = (int) $c->user_id;
            }
        }
        DB::table('reel_comment_reports')->where('comment_id', $r->comment_id)->where('status', 'pending')->update([
            'status'           => $action === 'dismiss' ? 'dismissed' : 'actioned',
            'reviewed_by'      => $adminId,
            'reviewed_at'      => now(),
            'resolution_notes' => $note,
        ]);
        if ($commentOwner) {
            $this->notifier->notifySystem($commentOwner, 'reel_comment_removed', 'Your comment on a reel was removed by a moderator', (int) $r->reel_id, $this->reasonLine((string) $r->reason, $note));
        }
    }

    // ---------------------------------------------------------------- الريلز الموقوفة / المحذوفة

    /**
     * @param  string $state held (موقوفة لحد المراجعة) | removed (محذوفة وقابلة للاسترجاع) | published | all
     * @return array{items:list<array<string,mixed>>,has_more:bool}
     */
    public function reelsList(int $adminId, string $state, string $search, int $page, int $per): array
    {
        $per = max(1, min(50, $per));
        $page = max(1, $page);
        $q = DB::table('reels as r');
        switch ($state) {
            case 'removed':
                $q->whereNotNull('r.deleted_at')->where('r.status', 'removed')->where('r.deleted_at', '>=', now()->subDays(self::RESTORE_DAYS));
                break;
            case 'published':
                $q->whereNull('r.deleted_at')->where('r.status', 'published');
                break;
            case 'all':
                $q->where(function ($w) {
                    $w->whereNull('r.deleted_at')->orWhere(fn ($x) => $x->where('r.status', 'removed')->where('r.deleted_at', '>=', now()->subDays(self::RESTORE_DAYS)));
                });
                break;
            default: // held
                $q->whereNull('r.deleted_at')->where('r.status', 'archived');
        }
        $search = trim($search);
        if ($search !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($search, 0, 80)) . '%';
            $q->where(function ($w) use ($like, $search) {
                $w->where('r.caption', 'like', $like)
                    ->orWhereIn('r.user_id', DB::table('users')->where('full_name', 'like', $like)->select('id'));
                if (ctype_digit($search)) {
                    $w->orWhere('r.id', (int) $search);
                }
            });
        }
        $rows = $q->orderByDesc('r.id')->offset(($page - 1) * $per)->limit($per + 1)->get(['r.*'])->all();
        $hasMore = count($rows) > $per;
        $rows = array_slice($rows, 0, $per);

        $shaped = $this->reels->shapeMany($adminId, array_map(fn ($r) => (array) $r, $rows));
        $pending = $rows ? DB::table('reel_reports')->whereIn('reel_id', array_map(fn ($r) => (int) $r->id, $rows))->where('status', 'pending')
            ->selectRaw('reel_id, COUNT(*) c')->groupBy('reel_id')->pluck('c', 'reel_id')->all() : [];
        $meta = [];
        foreach ($rows as $r) {
            $meta[(int) $r->id] = ['removed_reason' => $r->removed_reason, 'deleted_at' => $r->deleted_at];
        }

        return [
            'items' => array_map(fn ($s) => [
                'id'               => $s['id'],
                'caption'          => $s['caption'] !== null ? mb_substr((string) $s['caption'], 0, 240) : null,
                'status'           => $s['status'],
                'visibility'       => $s['visibility'],
                'duration_seconds' => $s['duration_seconds'],
                'author'           => ['id' => $s['author']['id'], 'full_name' => $s['author']['full_name']],
                'counts'           => $s['counts'],
                'published_at'     => $s['published_at'],
                'removed_reason'   => $meta[$s['id']]['removed_reason'] ?? null,
                'removed_at'       => $meta[$s['id']]['deleted_at'] ?? null,
                'pending_reports'  => (int) ($pending[$s['id']] ?? 0),
                'thumbnail_url'    => $s['thumbnail_url'],
                'video_url'        => $s['video_url'],
            ], $shaped),
            'has_more' => $hasMore,
        ];
    }

    /**
     * قرار مباشر على ريل (من غير بلاغ): remove | restore | hold.
     *  - restore: بيرجّع المنشور (من موقوف أو محذوف خلال 30 يوم) ويقفل بلاغاته المعلّقة كـ dismissed.
     *  - remove:  حذف ناعم + إشعار لصاحبه.
     *  - hold:    إيقاف مؤقت (archived) لحد ما الأدمن يقرر.
     *
     * @throws \RuntimeException
     */
    public function moderate(int $adminId, int $reelId, string $action, ?string $reason = null): void
    {
        if (!in_array($action, ['remove', 'restore', 'hold'], true)) {
            throw new \RuntimeException('Invalid action.');
        }
        $reason = $this->clean($reason, 255);
        $reel = DB::table('reels')->where('id', $reelId)->first();
        if (!$reel) {
            throw new \RuntimeException('Reel not found.');
        }

        if ($action === 'restore') {
            $restorable = $reel->deleted_at === null
                ? $reel->status === 'archived'
                : ($reel->status === 'removed' && Carbon::parse($reel->deleted_at)->greaterThanOrEqualTo(now()->subDays(self::RESTORE_DAYS)));
            if (!$restorable) {
                throw new \RuntimeException('This reel cannot be restored.');
            }
            if (!$reel->media_id || !DB::table('post_media')->where('id', $reel->media_id)->exists()) {
                throw new \RuntimeException('The video file of this reel no longer exists.');
            }
            DB::transaction(function () use ($adminId, $reelId) {
                DB::table('reels')->where('id', $reelId)->update(['status' => 'published', 'deleted_at' => null, 'removed_reason' => null]);
                DB::table('reel_reports')->where('reel_id', $reelId)->where('status', 'pending')->update([
                    'status' => 'dismissed', 'reviewed_by' => $adminId, 'reviewed_at' => now(), 'resolution_notes' => null,
                ]);
            });
            if ($reel->deleted_at !== null) { // اتحذف قبل كده فصاحبه غالبًا عارف — الإشعار بالاسترجاع بس.
                $this->notifier->notifySystem((int) $reel->user_id, 'reel_restored', 'Your reel was restored by a moderator', $reelId);
            }

            return;
        }

        if ($reel->deleted_at !== null) {
            throw new \RuntimeException('Reel not found.');
        }
        if ($action === 'hold') {
            DB::table('reels')->where('id', $reelId)->where('status', 'published')
                ->update(['status' => 'archived', 'removed_reason' => $reason ?? self::AUTO_HIDE_REASON]);

            return;
        }
        // remove
        DB::transaction(function () use ($adminId, $reelId, $reason) {
            $this->takeDown($reelId, $reason ?? 'Removed by a moderator');
            DB::table('reel_reports')->where('reel_id', $reelId)->where('status', 'pending')->update([
                'status' => 'actioned', 'reviewed_by' => $adminId, 'reviewed_at' => now(), 'resolution_notes' => $reason,
            ]);
        });
        $this->notifier->notifySystem((int) $reel->user_id, 'reel_removed', 'Your reel was removed by a moderator', null, $reason !== null ? 'Reason: ' . $reason : null);
    }

    // ---------------------------------------------------------------- "شيء ما لا يعمل"

    /**
     * @param  string $status open | resolved | all
     * @return array{items:list<array<string,mixed>>,has_more:bool}
     */
    public function feedback(string $status, int $page, int $per): array
    {
        $per = max(1, min(50, $per));
        $page = max(1, $page);
        $q = DB::table('reel_feedback as f')->join('users as u', 'u.id', '=', 'f.user_id');
        if (in_array($status, ['open', 'resolved'], true)) {
            $q->where('f.status', $status);
        }
        $rows = $q->orderByDesc('f.id')->offset(($page - 1) * $per)->limit($per + 1)
            ->get(['f.id', 'f.reel_id', 'f.category', 'f.message', 'f.device', 'f.status', 'f.created_at', 'f.reviewed_at', 'u.full_name as user_name'])->all();
        $hasMore = count($rows) > $per;
        $rows = array_slice($rows, 0, $per);

        return [
            'items' => array_map(fn ($r) => [
                'id'          => (int) $r->id,
                'reel_id'     => $r->reel_id ? (int) $r->reel_id : null,
                'category'    => $r->category,
                'message'     => $r->message,
                'device'      => $r->device,
                'status'      => $r->status,
                'created_at'  => $r->created_at,
                'reviewed_at' => $r->reviewed_at,
                'user_name'   => $r->user_name,
            ], $rows),
            'has_more' => $hasMore,
        ];
    }

    /** @throws \RuntimeException */
    public function resolveFeedback(int $adminId, int $id): void
    {
        $n = DB::table('reel_feedback')->where('id', $id)->where('status', 'open')
            ->update(['status' => 'resolved', 'reviewed_by' => $adminId, 'reviewed_at' => now()]);
        if (!$n) {
            throw new \RuntimeException('Feedback not found.');
        }
    }

    // ---------------------------------------------------------------- helpers

    /** صور مصغّرة موقّعة للمراجع (الريل ممكن يكون محذوف، فبنعدّي على shapeMany مباشرة من غير فحص الرؤية). @return array<int,?string> */
    private function thumbnails(int $adminId, array $reelIds): array
    {
        $rows = DB::table('reels')->whereIn('id', $reelIds)->get()->map(fn ($r) => (array) $r)->all();
        $out = [];
        foreach ($this->reels->shapeMany($adminId, $rows) as $s) {
            $out[(int) $s['id']] = $s['thumbnail_url'];
        }

        return $out;
    }

    /**
     * حذف ناعم بقرار مراجعة. بنكتبه مباشرة (مش ReelService::destroy) عشان status=removed تتحط دايمًا،
     * حتى لو المراجع هو نفسه صاحب الريل (destroy بتفرّق بين صاحب الريل والمودريتور بالـ id).
     */
    private function takeDown(int $reelId, string $reason): void
    {
        DB::table('reels')->where('id', $reelId)->whereNull('deleted_at')
            ->update(['deleted_at' => now(), 'status' => 'removed', 'removed_reason' => mb_substr($reason, 0, 255)]);
    }

    private function reasonLine(string $reason, ?string $note): string
    {
        return 'Reason: ' . ($note !== null && $note !== '' ? $note : $reason);
    }

    private function clean(?string $text, int $max): ?string
    {
        if ($text === null) {
            return null;
        }
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($text)) ?? '');

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
