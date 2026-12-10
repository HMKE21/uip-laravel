<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * لوحة العضو العام: /api/v1/account/dashboard (أرقام + شارتات نشاطه) و /api/v1/account/library/{kind}
 * (محفوظاتي، مؤرشفاتي، المخفي، المكتومين، المحظورين، بلاغاتي). كل حاجة بتخص صاحب الحساب نفسه بس.
 * القسم account كله مفتوح للعضو في config/member.php، والفك (إلغاء الحفظ/الأرشفة/الكتم/الحظر) بيتم من المسارات الأصلية (posts/*, messaging/blocks).
 */
class MemberDashboardApiController extends Controller
{
    private const KINDS = ['saved', 'archived', 'hidden', 'muted', 'blocked', 'reports'];

    private function uid(Request $r): int
    {
        return (int) $r->attributes->get('uip_user_id');
    }

    private function has(string $table): bool
    {
        return Schema::hasTable($table);
    }

    private function count(string $table, array $where): int
    {
        return $this->has($table) ? (int) DB::table($table)->where($where)->count() : 0;
    }

    /** [Y-m-d => n] لكل يوم في المدى، والأيام الفاضية = 0. */
    private function fill(array $days, $rows): array
    {
        $map = [];
        foreach ($rows as $r) $map[(string) $r->d] = (int) $r->c;
        return array_map(fn ($d) => $map[$d] ?? 0, $days);
    }

    public function dashboard(Request $r)
    {
        $uid = $this->uid($r);
        $range = in_array((int) $r->query('days'), [7, 14, 30, 90], true) ? (int) $r->query('days') : 14;
        $days = [];
        for ($i = $range - 1; $i >= 0; $i--) $days[] = now()->subDays($i)->format('Y-m-d');
        $since = $days[0] . ' 00:00:00';

        $series = ['posts' => array_fill(0, $range, 0), 'reactions' => array_fill(0, $range, 0), 'comments' => array_fill(0, $range, 0), 'views' => array_fill(0, $range, 0)];
        $totals = ['posts' => 0, 'drafts' => 0, 'reactions' => 0, 'comments' => 0, 'shares' => 0, 'views' => 0, 'saves' => 0, 'followers' => 0, 'following' => 0, 'reels' => 0, 'reel_likes' => 0, 'reel_views' => 0];
        $types = [];
        $top = [];

        if ($this->has('posts')) {
            $mine = fn () => DB::table('posts')->where('user_id', $uid)->whereNull('deleted_at');
            $totals['posts'] = (int) $mine()->where('status', 'published')->count();
            $totals['drafts'] = (int) $mine()->whereIn('status', ['draft', 'scheduled', 'pending'])->count();
            $agg = $mine()->where('status', 'published')->selectRaw('COALESCE(SUM(reactions_count),0) r, COALESCE(SUM(comments_count),0) c, COALESCE(SUM(shares_count),0) s, COALESCE(SUM(views_count),0) v, COALESCE(SUM(saves_count),0) sv')->first();
            $totals['reactions'] = (int) ($agg->r ?? 0); $totals['comments'] = (int) ($agg->c ?? 0); $totals['shares'] = (int) ($agg->s ?? 0);
            $totals['views'] = (int) ($agg->v ?? 0); $totals['saves'] = (int) ($agg->sv ?? 0);

            $series['posts'] = $this->fill($days, $mine()->where('status', 'published')->whereRaw('COALESCE(published_at, created_at) >= ?', [$since])
                ->selectRaw('DATE(COALESCE(published_at, created_at)) d, COUNT(*) c')->groupBy('d')->get());
            $series['reactions'] = $this->fill($days, DB::table('post_reactions as x')->join('posts as p', 'p.id', '=', 'x.post_id')
                ->where('p.user_id', $uid)->where('x.created_at', '>=', $since)->selectRaw('DATE(x.created_at) d, COUNT(*) c')->groupBy('d')->get());
            $series['comments'] = $this->fill($days, DB::table('post_comments as x')->join('posts as p', 'p.id', '=', 'x.post_id')
                ->where('p.user_id', $uid)->whereNull('x.deleted_at')->where('x.created_at', '>=', $since)->selectRaw('DATE(x.created_at) d, COUNT(*) c')->groupBy('d')->get());
            $series['views'] = $this->fill($days, DB::table('post_views as x')->join('posts as p', 'p.id', '=', 'x.post_id')
                ->where('p.user_id', $uid)->where('x.first_viewed_at', '>=', $since)->selectRaw('DATE(x.first_viewed_at) d, COUNT(*) c')->groupBy('d')->get());

            foreach (DB::table('post_reactions as x')->join('posts as p', 'p.id', '=', 'x.post_id')->where('p.user_id', $uid)
                ->selectRaw('x.type t, COUNT(*) c')->groupBy('x.type')->orderByDesc('c')->get() as $row) $types[(string) $row->t] = (int) $row->c;

            $top = $mine()->where('status', 'published')->orderByRaw('(reactions_count + comments_count * 2 + shares_count * 3) DESC')->limit(5)
                ->get(['id', 'title', 'body', 'kind', 'reactions_count', 'comments_count', 'shares_count', 'views_count', 'published_at'])
                ->map(fn ($p) => ['id' => (int) $p->id, 'text' => mb_strimwidth(trim((string) ($p->title ?: strip_tags((string) $p->body))), 0, 110, '…') ?: '—', 'kind' => $p->kind,
                    'reactions' => (int) $p->reactions_count, 'comments' => (int) $p->comments_count, 'shares' => (int) $p->shares_count, 'views' => (int) $p->views_count])->all();
        }
        $totals['followers'] = $this->count('post_follows', ['followee_id' => $uid]);
        $totals['following'] = $this->count('post_follows', ['follower_id' => $uid]);
        if ($this->has('reels')) {
            $totals['reels'] = (int) DB::table('reels')->where('user_id', $uid)->where('status', 'published')->whereNull('deleted_at')->count();
            $totals['reel_views'] = (int) DB::table('reels')->where('user_id', $uid)->whereNull('deleted_at')->sum('views_count');
            if ($this->has('reel_likes')) $totals['reel_likes'] = (int) DB::table('reel_likes as l')->join('reels as r2', 'r2.id', '=', 'l.reel_id')->where('r2.user_id', $uid)->count();
        }

        return $this->apiSuccess([
            'range' => $range, 'days' => $days, 'series' => $series, 'totals' => $totals, 'reaction_types' => $types, 'top_posts' => $top,
            'library' => $this->libraryCounts($uid),
        ], 'OK');
    }

    private function libraryCounts(int $uid): array
    {
        $posts = $this->has('posts');
        return [
            'saved' => $this->has('post_saves') && $posts ? (int) DB::table('post_saves as s')->join('posts as p', 'p.id', '=', 's.post_id')->where('s.user_id', $uid)->whereNull('p.deleted_at')->count() : 0,
            'archived' => $posts ? (int) DB::table('posts')->where(['user_id' => $uid, 'status' => 'archived'])->whereNull('deleted_at')->count() : 0,
            'hidden' => $this->count('post_hides', ['user_id' => $uid]),
            'muted' => $this->count('post_author_mutes', ['user_id' => $uid]),
            'blocked' => $this->count('user_blocks', ['blocker_user_id' => $uid]),
            'reports' => $this->count('post_reports', ['reporter_id' => $uid]) + $this->count('chat_reports', ['reporter_user_id' => $uid]),
        ];
    }

    private function postRow($p): array
    {
        return [
            'id' => (int) $p->id, 'kind' => $p->kind ?? 'text', 'author_id' => (int) $p->user_id, 'author' => $p->author_name ?? null,
            'text' => mb_strimwidth(trim((string) ($p->title ?: strip_tags((string) $p->body))), 0, 160, '…') ?: '—',
            'reactions' => (int) $p->reactions_count, 'comments' => (int) $p->comments_count, 'at' => $p->at,
        ];
    }

    public function library(Request $r, string $kind)
    {
        if (!in_array($kind, self::KINDS, true)) return $this->apiError('Unknown list.', null, 404);
        $uid = $this->uid($r);
        $per = 20;
        $page = max(1, (int) $r->query('page', 1));
        $cols = ['p.id', 'p.user_id', 'p.kind', 'p.title', 'p.body', 'p.reactions_count', 'p.comments_count', 'u.full_name as author_name'];
        $total = 0; $items = [];

        if ($kind === 'saved' && $this->has('post_saves')) {
            $q = DB::table('post_saves as s')->join('posts as p', 'p.id', '=', 's.post_id')->join('users as u', 'u.id', '=', 'p.user_id')
                ->where('s.user_id', $uid)->whereNull('p.deleted_at')->where('p.status', 'published');
            $total = (clone $q)->count();
            $items = $q->orderByDesc('s.created_at')->forPage($page, $per)->get(array_merge($cols, ['s.created_at as at']))->map(fn ($p) => $this->postRow($p))->all();
        } elseif ($kind === 'archived') {
            $q = DB::table('posts as p')->join('users as u', 'u.id', '=', 'p.user_id')->where(['p.user_id' => $uid, 'p.status' => 'archived'])->whereNull('p.deleted_at');
            $total = (clone $q)->count();
            $items = $q->orderByDesc('p.updated_at')->forPage($page, $per)->get(array_merge($cols, ['p.updated_at as at']))->map(fn ($p) => $this->postRow($p))->all();
        } elseif ($kind === 'hidden' && $this->has('post_hides')) {
            $q = DB::table('post_hides as h')->join('posts as p', 'p.id', '=', 'h.post_id')->join('users as u', 'u.id', '=', 'p.user_id')->where('h.user_id', $uid)->whereNull('p.deleted_at');
            $total = (clone $q)->count();
            $items = $q->orderByDesc('h.created_at')->forPage($page, $per)->get(array_merge($cols, ['h.created_at as at']))->map(fn ($p) => $this->postRow($p))->all();
        } elseif ($kind === 'muted' && $this->has('post_author_mutes')) {
            $q = DB::table('post_author_mutes as m')->join('users as u', 'u.id', '=', 'm.muted_user_id')->where('m.user_id', $uid);
            $total = (clone $q)->count();
            $items = $q->orderByDesc('m.created_at')->forPage($page, $per)->get(['u.id', 'u.full_name', 'm.created_at as at'])->map(fn ($u) => ['id' => (int) $u->id, 'name' => $u->full_name, 'at' => $u->at])->all();
        } elseif ($kind === 'blocked' && $this->has('user_blocks')) {
            $q = DB::table('user_blocks as b')->join('users as u', 'u.id', '=', 'b.blocked_user_id')->where('b.blocker_user_id', $uid);
            $total = (clone $q)->count();
            $items = $q->orderByDesc('b.created_at')->forPage($page, $per)->get(['u.id', 'u.full_name', 'b.created_at as at'])->map(fn ($u) => ['id' => (int) $u->id, 'name' => $u->full_name, 'at' => $u->at])->all();
        } elseif ($kind === 'reports') {
            $rows = collect();
            if ($this->has('post_reports')) {
                $rows = $rows->concat(DB::table('post_reports as r1')->join('posts as p', 'p.id', '=', 'r1.post_id')->join('users as u', 'u.id', '=', 'p.user_id')->where('r1.reporter_id', $uid)->limit(200)
                    ->get(['r1.id', 'r1.reason', 'r1.status', 'r1.created_at as at', 'r1.comment_id', 'p.id as post_id', 'p.title', 'p.body', 'u.full_name as target'])
                    ->map(fn ($x) => ['key' => 'p' . $x->id, 'type' => $x->comment_id ? 'comment' : 'post', 'target' => $x->target, 'post_id' => (int) $x->post_id,
                        'text' => mb_strimwidth(trim((string) ($x->title ?: strip_tags((string) $x->body))), 0, 120, '…'), 'reason' => $x->reason, 'status' => $x->status, 'at' => $x->at]));
            }
            if ($this->has('chat_reports')) {
                $rows = $rows->concat(DB::table('chat_reports as c')->join('users as u', 'u.id', '=', 'c.reported_user_id')->where('c.reporter_user_id', $uid)->limit(200)
                    ->get(['c.id', 'c.reason', 'c.status', 'c.created_at as at', 'u.full_name as target'])
                    ->map(fn ($x) => ['key' => 'c' . $x->id, 'type' => 'chat', 'target' => $x->target, 'post_id' => null, 'text' => '', 'reason' => $x->reason, 'status' => $x->status, 'at' => $x->at]));
            }
            $rows = $rows->sortByDesc('at')->values();
            $total = $rows->count();
            $items = $rows->forPage($page, $per)->values()->all();
        }

        return $this->apiSuccess($items, 'OK', 200, ['total' => $total, 'page' => $page, 'per_page' => $per]);
    }
}
