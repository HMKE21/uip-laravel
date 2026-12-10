<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;

/** Ranking signals: Bayesian quality, watch behaviour, affinity, interests, exploration, diversity. */
class SmartRank
{
    /** Wilson lower bound: 3 likes out of 3 views must not beat 80 out of 100. */
    public static function wilson(float $pos, int $n, float $z = 1.28): float
    {
        $n = max($n, 1); $p = min(1.0, $pos / $n); $z2 = $z * $z;
        return max(0.0, ($p + $z2/(2*$n) - $z*sqrt(($p*(1-$p) + $z2/(4*$n))/$n)) / (1 + $z2/$n));
    }

    /** Cold start: new items with few views get a chance to be tested. */
    public static function explore(int $views, float $ageH): float
    {
        return $ageH < 72 ? 0.5 / sqrt(1 + $views) : 0.0;
    }

    /** @param array $rows reel rows (arrays). Returns the same rows, best first. */
    public static function reels(int $uid, array $rows): array
    {
        $ids = array_column($rows, 'id');
        $watch = DB::table('reel_views')->whereIn('reel_id', $ids)->groupBy('reel_id')
            ->selectRaw('reel_id, COUNT(*) n, SUM(completed) done, AVG(watched_ms) ms')->get()->keyBy('reel_id');
        $mine = DB::table('reel_views')->where('user_id', $uid)->whereIn('reel_id', $ids)->get(['reel_id','watched_ms','completed'])->groupBy('reel_id');
        $follow = DB::table('post_follows')->where('follower_id', $uid)->pluck('followee_id')->flip();
        $liked = DB::table('reel_likes as l')->join('reels as r','r.id','=','l.reel_id')->where('l.user_id', $uid)
            ->orderByDesc('l.created_at')->limit(200)->get(['r.id','r.user_id']);
        $authors = $liked->countBy('user_id');
        $interest = DB::table('reel_hashtags')->whereIn('reel_id', $liked->pluck('id'))->pluck('tag')->countBy();
        $tags = DB::table('reel_hashtags')->whereIn('reel_id', $ids)->get()->groupBy('reel_id');
        $max = max(1, (int) $interest->max());

        foreach ($rows as &$r) {
            $id = $r['id']; $views = (int) $r['views_count']; $w = $watch[$id] ?? null;
            $ageH = max(0, (time() - strtotime((string) $r['published_at'])) / 3600);
            $eng = $r['likes_count'] + 3*$r['comments_count'] + 4*$r['reposts_count'] + 4*$r['shares_count'] + 3*$r['saves_count'];
            $retention = $w ? min(1.0, $w->ms / max(1000, 1000 * (float) $r['duration_seconds'])) : 0.4;
            $completion = $w ? self::wilson((float) $w->done, (int) $w->n) : 0.2;
            $affinity = (isset($follow[$r['user_id']]) ? 0.5 : 0) + 0.5 * min(1, ($authors[$r['user_id']] ?? 0) / 5);
            $topic = min(1.0, collect($tags[$id] ?? [])->sum(fn ($t) => ($interest[$t->tag] ?? 0) / $max) / 2);
            $score = 1.6*$completion + 1.0*$retention + 1.8*self::wilson($eng, $views) + 0.8*min(1, log(1+$eng/pow($ageH+2, 0.8))/log(9))
                + 1.3*$affinity + 1.0*$topic + 0.9*pow(0.5, $ageH/48) + self::explore($views, $ageH)
                + (crc32($uid.':'.$id.':'.date('YmdH')) % 100) / 1000;
            if ($seen = $mine[$id] ?? null) {
                // watched to the end = less repetition; skipped within 2s = not interested
                $score *= $seen->max('completed') ? 0.35 : ($seen->max('watched_ms') < 2000 ? 0.2 : 0.6);
            }
            $r['_score'] = $score;
        }
        unset($r);

        // Diversity: every extra reel from the same author is discounted.
        $out = []; $used = [];
        while ($rows) {
            $best = null; $bestScore = -INF;
            foreach ($rows as $i => $r) {
                $s = $r['_score'] * pow(0.65, $used[$r['user_id']] ?? 0);
                if ($s > $bestScore) { $best = $i; $bestScore = $s; }
            }
            $a = $rows[$best]['user_id']; $used[$a] = ($used[$a] ?? 0) + 1;
            $out[] = $rows[$best]; unset($rows[$best]);
        }
        return $out;
    }
}
