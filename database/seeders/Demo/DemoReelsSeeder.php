<?php

namespace Database\Seeders\Demo;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * الريلز كاملة:
 *  - ريلز من الطلاب / الدكاترة / الكليات / الجامعة / الأعضاء (فيديو رأسي + غلاف + كابشن + وسوم).
 *  - إعجابات، مشاهدات، حفظ، مشاركات، إعادة نشر، تعليقات وردود وتفاعلاتها.
 *  - إخفاء، بلاغات على الريلز والتعليقات، حظر معلّقين، ملاحظات "شيء ما لا يعمل".
 * العدّادات في reels و reel_comments مطابقة للصفوف. آمن للإعادة.
 */
class DemoReelsSeeder extends Seeder
{
    private const REELS = 150;

    private const TABLES = ['post_media', 'reels', 'reel_hashtags', 'reel_likes', 'reel_views', 'reel_saves', 'reel_shares', 'reel_reposts',
        'reel_comments', 'reel_comment_likes', 'reel_hides', 'reel_reports', 'reel_comment_reports', 'reel_comment_blocks', 'reel_feedback'];

    private Carbon $now;
    private array $A = [];
    private array $everyone = [];
    private array $buf = [];

    public function run(): void
    {
        DemoKit::seed(20262103);
        DemoKit::flush();
        $this->command?->info('▶ Demo Reels: الفيديوهات + التفاعل + التعليقات + البلاغات');

        foreach (['reels', 'post_media', 'reel_likes', 'reel_comments'] as $t) {
            if (!DemoKit::has($t)) {
                $this->command?->error("جدول {$t} غير موجود — شغّل php artisan migrate الأول.");

                return;
            }
        }
        $this->A = DemoSocialKit::actors();
        if (!$this->A['students']) {
            $this->command?->error('مفيش طلاب — شغّل DemoCoreSeeder الأول.');

            return;
        }
        // الريل من غير فيديو مالوش معنى
        if (DemoSocialKit::file('reel_01.mp4') === null) {
            $this->command?->warn('فيديوهات الريلز مش موجودة في storage/app/private/uploads/posts/demo — تم تخطي الريلز.');

            return;
        }
        if (DB::table('post_media')->where('stored_path', 'like', DemoSocialKit::MEDIA_DIR . '/reels/%')->exists()) {
            $this->command?->warn('الريلز الوهمية موجودة بالفعل — تم التخطي.');

            return;
        }

        $this->now = Carbon::now();
        $this->everyone = array_merge(array_column($this->A['students'], 'uid'), array_column($this->A['doctors'], 'uid'), array_column($this->A['tas'], 'uid'));

        $n = 0;
        DB::transaction(function () use (&$n) {
            $mediaId = DemoKit::nextId('post_media');
            $reelId = DemoKit::nextId('reels');
            $commentId = DemoKit::nextId('reel_comments');
            for ($i = 0; $i < self::REELS; $i++) {
                if ($this->reel($i, $reelId, $mediaId, $commentId)) {
                    $reelId++;
                    $mediaId++;
                    $n++;
                }
                if (($i + 1) % 25 === 0) {
                    $this->flush();
                }
            }
            $this->flush();
            $this->extras();
            $this->flush();
        });

        $this->command?->info("✓ ريلز: {$n}");
    }

    private function put(string $table, array $row): void
    {
        $this->buf[$table][] = $row;
    }

    private function flush(): void
    {
        foreach (self::TABLES as $t) {
            if (!empty($this->buf[$t])) {
                DemoKit::insertMany($t, $this->buf[$t]);
                $this->buf[$t] = [];
            }
        }
    }

    private function ts(Carbon $c): string
    {
        return $c->format('Y-m-d H:i:s');
    }

    private function after(Carbon $pub): string
    {
        return $this->ts(DemoSocialKit::between($pub, $pub->copy()->addDays(10)->min($this->now)));
    }

    /** @return array{0:int,1:?int,2:int} [uid, faculty_id, أقصى وصول] */
    private function author(): array
    {
        $A = $this->A;
        $kind = DemoKit::weighted(['student' => 55, 'doctor' => 20, 'faculty' => 15, 'uni' => 5, 'member' => 5]);
        if ($kind === 'doctor' && $A['doctors']) {
            $d = DemoKit::pick($A['doctors']);

            return [$d['uid'], $d['fid'], 150];
        }
        if ($kind === 'faculty' && $A['faculties']) {
            $f = DemoKit::pick(array_values($A['faculties']));

            return [$f['uid'], $f['fid'], 280];
        }
        if ($kind === 'uni') {
            return [$A['uni_user'], null, 400];
        }
        if ($kind === 'member' && $A['members']) {
            return [DemoKit::pick($A['members'])['uid'], null, 40];
        }
        $s = DemoKit::pick($A['students']);

        return [$s['uid'], $s['fid'], 90];
    }

    private function reel(int $i, int $id, int $mediaId, int &$commentId): bool
    {
        [$uid, $fid, $reach] = $this->author();
        $v = $i % DemoSocialKit::REELS;
        [$caption, $tags] = DemoSocialKit::REEL_CAPTIONS[$v];
        $src = sprintf('reel_%02d', $v + 1);
        $dir = DemoSocialKit::MEDIA_DIR . '/reels';
        $video = DemoSocialKit::copyTo($src . '.mp4', "{$dir}/{$mediaId}.mp4");
        if (!$video) {
            return false;
        }
        $thumb = DemoSocialKit::copyTo($src . '_thumb.jpg', "{$dir}/{$mediaId}_thumb.jpg");

        $status = DemoKit::weighted(['published' => 92, 'draft' => 3, 'archived' => 3, 'removed' => 2]);
        $vis = DemoKit::weighted(['public' => 84, 'followers' => 12, 'private' => 4]);
        $cm = DemoKit::weighted(['everyone' => 88, 'followers' => 6, 'none' => 6]);
        $pub = $this->now->copy()->subDays(mt_rand(0, 90))->subMinutes(mt_rand(10, 1400));
        $full = $caption . "\n" . implode(' ', array_map(fn ($t) => '#' . $t, $tags));

        $this->put('post_media', [
            'id' => $mediaId, 'post_id' => null, 'user_id' => $uid, 'kind' => 'video', 'stored_path' => $video['path'],
            'thumbnail_path' => $thumb['path'] ?? null, 'original_name' => 'reel.mp4', 'mime_type' => 'video/mp4', 'extension' => 'mp4',
            'size_bytes' => $video['size'], 'width' => 720, 'height' => 1280, 'duration_seconds' => DemoSocialKit::REEL_SECONDS,
            'sort_order' => 0, 'created_at' => $this->ts($pub),
        ]);

        $c = ['likes' => 0, 'comments' => 0, 'reposts' => 0, 'saves' => 0, 'shares' => 0, 'views' => 0];
        if ($status === 'published') {
            $pool = $vis === 'private' ? [$uid] : $this->everyone;
            $viewers = DemoSocialKit::sample($pool, mt_rand((int) ($reach / 5), $reach));
            foreach ($viewers as $u) {
                $done = DemoKit::chance(55);
                $this->put('reel_views', ['reel_id' => $id, 'user_id' => $u, 'completed' => $done ? 1 : 0,
                    'watched_ms' => $done ? DemoSocialKit::REEL_SECONDS * 1000 : mt_rand(800, 5500), 'created_at' => $this->after($pub)]);
                $c['views']++;
                if (DemoKit::chance(28)) {
                    $this->put('reel_likes', ['reel_id' => $id, 'user_id' => $u, 'created_at' => $this->after($pub)]);
                    $c['likes']++;
                }
                if (DemoKit::chance(5)) {
                    $this->put('reel_saves', ['reel_id' => $id, 'user_id' => $u, 'created_at' => $this->after($pub)]);
                    $c['saves']++;
                }
                if (DemoKit::chance(4)) {
                    $this->put('reel_shares', ['reel_id' => $id, 'user_id' => $u, 'channel' => DemoKit::pick(['link', 'chat', 'embed', 'other']), 'created_at' => $this->after($pub)]);
                    $c['shares']++;
                }
                if ($vis === 'public' && $u !== $uid && DemoKit::chance(2)) {
                    $this->put('reel_reposts', ['reel_id' => $id, 'user_id' => $u, 'created_at' => $this->after($pub)]);
                    $c['reposts']++;
                }
            }

            if ($cm !== 'none' && $viewers) {
                $count = min(14, mt_rand(0, (int) (count($viewers) / 8) + 2));
                for ($k = 0; $k < $count; $k++) {
                    $cid = $commentId++;
                    $at = DemoSocialKit::between($pub, $pub->copy()->addDays(8)->min($this->now));
                    $replies = DemoKit::chance(30) ? mt_rand(1, 3) : 0;
                    $likers = DemoSocialKit::sample($viewers, mt_rand(0, 7));
                    foreach ($likers as $u) {
                        $this->put('reel_comment_likes', ['comment_id' => $cid, 'user_id' => $u, 'type' => DemoSocialKit::reaction(), 'created_at' => $this->ts($at)]);
                    }
                    $this->put('reel_comments', ['id' => $cid, 'reel_id' => $id, 'user_id' => DemoKit::pick($viewers), 'parent_id' => null,
                        'body' => DemoKit::pick(DemoSocialKit::REEL_COMMENTS), 'likes_count' => count($likers), 'replies_count' => $replies,
                        'created_at' => $this->ts($at), 'updated_at' => $this->ts($at)]);
                    $c['comments']++;
                    for ($r = 0; $r < $replies; $r++) {
                        $rat = $at->copy()->addMinutes(mt_rand(3, 900))->min($this->now);
                        $this->put('reel_comments', ['id' => $commentId++, 'reel_id' => $id, 'user_id' => DemoKit::chance(60) ? $uid : DemoKit::pick($viewers),
                            'parent_id' => $cid, 'body' => DemoKit::pick(DemoSocialKit::REPLIES), 'likes_count' => 0, 'replies_count' => 0,
                            'created_at' => $this->ts($rat), 'updated_at' => $this->ts($rat)]);
                        $c['comments']++;
                    }
                }
            }
        }

        $this->put('reels', [
            'id' => $id, 'user_id' => $uid, 'university_id' => $this->A['uni_id'], 'media_id' => $mediaId, 'caption' => $full, 'language' => 'ar',
            'audio_title' => 'المقطع الصوتي الأصلي', 'visibility' => $vis, 'status' => $status, 'comments_mode' => $cm,
            'allow_download' => DemoKit::chance(40) ? 1 : 0, 'allow_embed' => 1, 'hide_counts' => DemoKit::chance(3) ? 1 : 0,
            'duration_seconds' => DemoSocialKit::REEL_SECONDS, 'width' => 720, 'height' => 1280,
            'removed_reason' => $status === 'removed' ? 'مخالف لسياسة النشر' : null,
            'likes_count' => $c['likes'], 'comments_count' => $c['comments'], 'reposts_count' => $c['reposts'], 'saves_count' => $c['saves'],
            'shares_count' => $c['shares'], 'views_count' => $c['views'],
            'published_at' => $status === 'draft' ? null : $this->ts($pub), 'created_at' => $this->ts($pub), 'updated_at' => $this->ts($pub),
        ]);
        foreach (array_unique($tags) as $t) {
            $this->put('reel_hashtags', ['reel_id' => $id, 'tag' => mb_substr($t, 0, 60)]);
        }

        return true;
    }

    /** إخفاء + بلاغات + حظر معلّقين + ملاحظات. */
    private function extras(): void
    {
        $reels = DB::table('reels')->where('status', 'published')->where('visibility', 'public')->orderByDesc('id')->limit(self::REELS)->pluck('user_id', 'id')->all();
        if (!$reels) {
            return;
        }
        $ids = array_keys($reels);
        $students = array_column($this->A['students'], 'uid');
        $now = $this->ts($this->now);

        // مستخدمين مختلفين => مفيش تكرار على المفاتيح الفريدة
        foreach (DemoSocialKit::sample($students, 200) as $u) {
            $this->put('reel_hides', ['reel_id' => DemoKit::pick($ids), 'user_id' => $u,
                'reason' => DemoKit::pick(['not_interested', 'seen_too_much', 'irrelevant', 'other']), 'created_at' => $now]);
        }
        foreach (DemoSocialKit::sample($students, 35) as $u) {
            $status = DemoKit::weighted(['pending' => 50, 'actioned' => 20, 'dismissed' => 30]);
            $done = $status !== 'pending';
            $this->put('reel_reports', ['reel_id' => DemoKit::pick($ids), 'reporter_id' => $u, 'reason' => DemoKit::pick(DemoSocialKit::REPORT_REASONS),
                'details' => DemoKit::pick(DemoSocialKit::REPORT_DETAILS), 'status' => $status,
                'reviewed_by' => $done ? $this->A['uni_user'] : null, 'reviewed_at' => $done ? $now : null,
                'resolution_notes' => $done ? 'تمت المراجعة.' : null, 'created_at' => $now]);
        }
        $comments = DB::table('reel_comments')->whereIn('reel_id', $ids)->limit(300)->get(['id', 'reel_id'])->all();
        if ($comments) {
            foreach (DemoSocialKit::sample($students, 20) as $u) {
                $cm = DemoKit::pick($comments);
                $this->put('reel_comment_reports', ['comment_id' => (int) $cm->id, 'reel_id' => (int) $cm->reel_id, 'reporter_id' => $u,
                    'reason' => DemoKit::pick(DemoSocialKit::REPORT_REASONS), 'status' => 'pending', 'created_at' => $now]);
            }
        }
        if (DemoKit::has('reel_comment_blocks')) {
            $taken = DB::table('reel_comment_blocks')->pluck('owner_id')->flip();
            foreach (DemoSocialKit::sample(array_values(array_unique($reels)), 15) as $owner) {
                $u = DemoKit::pick($students);
                if ($u !== (int) $owner && !isset($taken[$owner])) {
                    $this->put('reel_comment_blocks', ['owner_id' => (int) $owner, 'user_id' => $u, 'created_at' => $now]);
                }
            }
        }
        if (DemoKit::has('reel_feedback')) {
            foreach (DemoSocialKit::sample($students, 30) as $u) {
                [$cat, $msg] = DemoKit::pick(DemoSocialKit::REEL_FEEDBACK);
                $status = DemoKit::weighted(['open' => 60, 'resolved' => 40]);
                $this->put('reel_feedback', ['user_id' => $u, 'reel_id' => DemoKit::pick($ids), 'category' => $cat, 'message' => $msg,
                    'device' => 'Mozilla/5.0 (Linux; Android 14) Chrome/126 Mobile', 'status' => $status,
                    'reviewed_by' => $status === 'open' ? null : $this->A['uni_user'], 'reviewed_at' => $status === 'open' ? null : $now, 'created_at' => $now]);
            }
        }
    }
}
