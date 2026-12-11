<?php

namespace Database\Seeders\Demo;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * المنشورات (Social Posts) كاملة:
 *  - الشبكة: متابعات (post_follows) + طلبات اتصال (user_connections: مقبول/معلّق/مرفوض) + طلبات متابعة + إعدادات الخصوصية.
 *  - ~2000 منشور من الجامعة / الكليات / الدكاترة / المعيدين / الطلاب / الأعضاء بأنواع: نص، صور، PDF، كود (مع تشغيل)،
 *    رابط، صوت، مختلط، وإعادة نشر — بحالات: منشور / مجدول / مسودة / منتظر موافقة / مؤرشف / محذوف بالإدارة.
 *  - تفاعل: ردود فعل (6 أنواع)، تعليقات وردود وإعجابات التعليقات، حفظ في مجموعات، مشاركات، مشاهدات، وسوم، إشارات، جمهور مخصص.
 *  - إخفاء / كتم كاتب / اهتمامات المستخدم / بلاغات (معلّقة ومحلولة ومرفوضة).
 * كل العدّادات في جدول posts مطابقة للصفوف الفعلية. آمن للإعادة (بيتخطى لو فيه منشورات وهمية).
 */
class DemoPostsSeeder extends Seeder
{
    private const POSTS = 2000;
    private const MARK = 'demo-posts-v1';

    private Carbon $now;
    private array $A = [];
    private array $everyone = [];        // uid[]
    private array $studentUids = [];
    private array $byFac = [];           // fid => uid[]
    private array $publicIds = [];       // [id, authorUid, published_at] للـ reposts
    private int $nextPost = 0;
    private int $nextMedia = 0;
    private int $nextComment = 0;
    private int $codeSeq = 0;
    private array $buf = [];
    private array $collections = [];     // uid => [collection ids]
    private array $st = ['posts' => 0, 'media' => 0, 'react' => 0, 'comments' => 0, 'saves' => 0, 'views' => 0, 'follows' => 0, 'conns' => 0, 'reports' => 0, 'reposts' => 0];

    private const TABLES = ['posts', 'post_media', 'post_hashtags', 'post_mentions', 'post_audience', 'post_reactions', 'post_comments', 'post_comment_likes',
        'post_saves', 'post_shares', 'post_views', 'post_follows', 'post_hides', 'post_author_mutes', 'user_post_interests', 'post_reports', 'post_collections',
        'user_connections', 'post_follow_requests', 'user_network_settings'];

    public function run(): void
    {
        DemoKit::seed(20262101);
        DemoKit::flush();
        $this->command?->info('▶ Demo Posts: الشبكة + المنشورات + التفاعل + البلاغات');

        foreach (['posts', 'post_media', 'post_reactions', 'post_comments'] as $t) {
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
        if (!DemoSocialKit::mediaReady()) {
            $this->command?->warn('ملفات الميديا الوهمية مش موجودة في storage/app/private/uploads/posts/demo — المنشورات هتتعمل من غير مرفقات.');
        }
        if (DB::table('posts')->where('body', 'like', '%#' . 'الجامعة' . '%')->where('user_id', $this->A['uni_user'])->exists()) {
            $this->command?->warn('المنشورات الوهمية موجودة بالفعل — تم التخطي.');

            return;
        }

        $this->now = Carbon::now();
        foreach ($this->A['students'] as $s) {
            $this->studentUids[] = $s['uid'];
            $this->byFac[$s['fid']][] = $s['uid'];
        }
        $this->everyone = array_merge($this->studentUids, array_column($this->A['doctors'], 'uid'), array_column($this->A['tas'], 'uid'));
        $this->nextPost = DemoKit::nextId('posts');
        $this->nextMedia = DemoKit::nextId('post_media');
        $this->nextComment = DemoKit::nextId('post_comments');

        DB::transaction(function () {
            $this->seedNetwork();
            $this->seedCollections();
            $this->seedPosts();
            $this->seedPersonal();
            $this->flush();
        });

        $s = $this->st;
        $this->command?->info(sprintf(
            '✓ منشورات: %d (إعادة نشر %d) | مرفقات: %d | ردود فعل: %d | تعليقات: %d | حفظ: %d | مشاهدات: %d | متابعات: %d | اتصالات: %d | بلاغات: %d',
            $s['posts'], $s['reposts'], $s['media'], $s['react'], $s['comments'], $s['saves'], $s['views'], $s['follows'], $s['conns'], $s['reports']
        ));
    }

    // ───────────────────────────── buffers ─────────────────────────────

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

    // ───────────────────────────── network ─────────────────────────────

    private function seedNetwork(): void
    {
        // مستخدمين بحسابات خاصة (لازم موافقة على المتابعة)
        $private = DemoSocialKit::sample($this->studentUids, 60);
        $privSet = array_flip($private);
        $nowS = $this->ts($this->now);
        foreach ($private as $u) {
            $this->put('user_network_settings', ['user_id' => $u, 'follow_approval' => 1, 'accept_connection_requests' => DemoKit::chance(80) ? 1 : 0, 'updated_at' => $nowS]);
        }
        foreach (DemoSocialKit::sample($this->studentUids, 40) as $u) {
            if (!isset($privSet[$u])) {
                $this->put('user_network_settings', ['user_id' => $u, 'follow_approval' => 0, 'accept_connection_requests' => 0, 'updated_at' => $nowS]);
            }
        }

        // المتابعات: كل طالب يتابع الكلية + الجامعة + 2-5 دكاترة من كليته + 3-8 زملاء
        $docsByFac = [];
        foreach ($this->A['doctors'] as $d) {
            $docsByFac[$d['fid']][] = $d['uid'];
        }
        $seen = [];
        $add = function (int $a, int $b) use (&$seen, $privSet) {
            if ($a === $b || isset($seen[$a . ':' . $b]) || isset($privSet[$b])) {
                return;
            }
            $seen[$a . ':' . $b] = 1;
            $this->put('post_follows', ['follower_id' => $a, 'followee_id' => $b, 'created_at' => $this->ts($this->now->copy()->subDays(mt_rand(1, 300)))]);
            $this->st['follows']++;
        };
        foreach ($this->A['students'] as $s) {
            $u = $s['uid'];
            if (isset($this->A['faculties'][$s['fid']])) {
                $add($u, $this->A['faculties'][$s['fid']]['uid']);
            }
            if (DemoKit::chance(70)) {
                $add($u, $this->A['uni_user']);
            }
            foreach (DemoSocialKit::sample($docsByFac[$s['fid']] ?? [], mt_rand(1, 4)) as $d) {
                $add($u, $d);
            }
            foreach (DemoSocialKit::sample($this->byFac[$s['fid']] ?? [], mt_rand(3, 7)) as $p) {
                $add($u, $p);
            }
            if (count($this->buf['post_follows'] ?? []) > 4000) {
                DemoKit::insertMany('post_follows', $this->buf['post_follows']);
                $this->buf['post_follows'] = [];
            }
        }
        // الدكاترة يتابعوا الكليات وبعض الدكاترة
        foreach ($this->A['doctors'] as $d) {
            if (isset($this->A['faculties'][$d['fid']])) {
                $add($d['uid'], $this->A['faculties'][$d['fid']]['uid']);
            }
            foreach (DemoSocialKit::sample($docsByFac[$d['fid']] ?? [], 3) as $o) {
                $add($d['uid'], $o);
            }
        }
        foreach ($this->A['members'] as $m) {
            $add($m['uid'], $this->A['uni_user']);
            foreach (DemoSocialKit::sample(array_values($this->A['faculties']), 2) as $f) {
                $add($m['uid'], $f['uid']);
            }
        }
        // طلبات متابعة معلّقة على الحسابات الخاصة
        $reqSeen = [];
        foreach ($private as $p) {
            foreach (DemoSocialKit::sample($this->studentUids, mt_rand(1, 4)) as $f) {
                if ($f !== $p && !isset($reqSeen[$f . ':' . $p])) {
                    $reqSeen[$f . ':' . $p] = 1;
                    $this->put('post_follow_requests', ['follower_id' => $f, 'followee_id' => $p, 'created_at' => $this->ts($this->now->copy()->subDays(mt_rand(0, 20)))]);
                }
            }
        }
        // الاتصالات (user_connections): مقبول / معلّق / مرفوض
        $pairs = [];
        $msgs = ['أحب أضيفك لشبكتي، زميلي في الكلية', 'تشرفت بالتعرف عليك في الورشة', 'نتمنى التعاون في مشروع التخرج', null, null, null];
        $make = function (int $a, int $b, string $status) use (&$pairs, $msgs) {
            if ($a === $b || isset($pairs[$a . ':' . $b]) || isset($pairs[$b . ':' . $a])) {
                return;
            }
            $pairs[$a . ':' . $b] = 1;
            $c = $this->now->copy()->subDays(mt_rand(1, 200));
            $this->put('user_connections', [
                'requester_id' => $a, 'addressee_id' => $b, 'status' => $status, 'message' => DemoKit::pick($msgs),
                'created_at' => $this->ts($c), 'responded_at' => $status === 'pending' ? null : $this->ts($c->copy()->addHours(mt_rand(1, 90))),
            ]);
            $this->st['conns']++;
        };
        for ($i = 0; $i < 3200; $i++) {
            $fid = (int) DemoKit::pick(array_keys($this->byFac));
            if (count($this->byFac[$fid]) < 2) {
                continue;
            }
            $a = DemoKit::pick($this->byFac[$fid]);
            $b = DemoKit::chance(85) ? DemoKit::pick($this->byFac[$fid]) : DemoKit::pick($this->studentUids);
            $make($a, $b, DemoKit::weighted(['accepted' => 82, 'pending' => 12, 'declined' => 6]));
        }
        foreach (DemoSocialKit::sample($this->A['doctors'], 80) as $d) {
            foreach (DemoSocialKit::sample($this->studentUids, mt_rand(2, 6)) as $s) {
                $make($s, $d['uid'], DemoKit::weighted(['accepted' => 70, 'pending' => 25, 'declined' => 5]));
            }
        }
    }

    private function seedCollections(): void
    {
        $names = ['مراجع المذاكرة', 'للقراءة لاحقًا', 'مسابقات وفرص', 'أكواد مفيدة', 'ملخصات المحاضرات'];
        $users = DemoSocialKit::sample($this->everyone, 350);
        $id = DemoKit::nextId('post_collections');
        foreach ($users as $u) {
            foreach (DemoSocialKit::sample($names, mt_rand(1, 3)) as $n) {
                $this->put('post_collections', ['id' => $id, 'user_id' => $u, 'name' => $n, 'created_at' => $this->ts($this->now->copy()->subDays(mt_rand(1, 120)))]);
                $this->collections[$u][] = $id++;
            }
        }
        $this->flush();
    }

    // ───────────────────────────── posts ─────────────────────────────

    /** @return array{uid:int,fid:?int,type:string,name:string,scale:int,cats:array} */
    private function author(): array
    {
        $kind = DemoKit::weighted(['student' => 56, 'doctor' => 16, 'ta' => 6, 'faculty' => 10, 'uni' => 3, 'member' => 9]);
        $A = $this->A;
        switch ($kind) {
            case 'doctor':
                $d = DemoKit::pick($A['doctors']);
                return ['uid' => $d['uid'], 'fid' => $d['fid'], 'type' => 'doctor', 'name' => $d['name'], 'scale' => 40, 'cats' => ['doctor', 'doctor', 'study']];
            case 'ta':
                $d = $A['tas'] ? DemoKit::pick($A['tas']) : DemoKit::pick($A['doctors']);
                return ['uid' => $d['uid'], 'fid' => $d['fid'], 'type' => 'ta', 'name' => $d['name'], 'scale' => 22, 'cats' => ['study', 'doctor']];
            case 'faculty':
                $f = DemoKit::pick(array_values($A['faculties']));
                return ['uid' => $f['uid'], 'fid' => $f['fid'], 'type' => 'faculty', 'name' => $f['name'], 'scale' => 70, 'cats' => ['faculty', 'announce']];
            case 'uni':
                return ['uid' => $A['uni_user'], 'fid' => null, 'type' => 'uni', 'name' => 'الجامعة', 'scale' => 110, 'cats' => ['announce']];
            case 'member':
                if ($A['members']) {
                    $m = DemoKit::pick($A['members']);
                    return ['uid' => $m['uid'], 'fid' => null, 'type' => 'member', 'name' => $m['name'], 'scale' => 6, 'cats' => ['member', 'link', 'student']];
                }
                // no break
            default:
                $s = DemoKit::pick($A['students']);
                return ['uid' => $s['uid'], 'fid' => $s['fid'], 'type' => 'student', 'name' => $s['name'], 'scale' => 10, 'cats' => ['student', 'student', 'study']];
        }
    }

    private function seedPosts(): void
    {
        $hasMedia = DemoSocialKit::mediaReady();
        $pinnedBy = [];
        $total = self::POSTS;
        for ($n = 0; $n < $total; $n++) {
            $a = $this->author();
            $id = $this->nextPost++;
            $status = DemoKit::weighted(['published' => 90, 'scheduled' => 2, 'draft' => 2, 'pending' => 2, 'archived' => 2, 'removed' => 2]);
            $vis = DemoKit::weighted(['public' => 62, 'followers' => 10, 'university' => 8, 'faculty' => 8, 'connections' => 3, 'contacts' => 3, 'selected' => 2, 'private' => 4]);
            if (in_array($a['type'], ['uni', 'faculty'], true)) {
                $vis = DemoKit::chance(80) ? 'public' : 'university';
            }
            if ($a['type'] === 'member' && in_array($vis, ['university', 'faculty'], true)) {
                $vis = 'public';
            }
            $days = (int) floor(130 * (mt_rand(0, 1000) / 1000) ** 1.7);
            $pub = $this->now->copy()->subDays($days)->subMinutes(mt_rand(0, 1380));
            $scheduled = $status === 'scheduled' ? $this->now->copy()->addDays(mt_rand(1, 14))->setTime(mt_rand(8, 20), 0) : null;
            $publishedAt = in_array($status, ['draft', 'pending', 'scheduled'], true) ? null : $pub;

            $cat = DemoKit::pick($a['cats']);
            $isRepost = $status === 'published' && $vis === 'public' && $this->publicIds && DemoKit::chance(6);
            $plan = $this->plan($a, $cat, $isRepost, $hasMedia);
            $body = $plan['body'];
            $tags = $plan['tags'];
            if ($tags) {
                $body .= "\n\n" . implode(' ', array_map(fn ($t) => '#' . $t, $tags));
            }

            // مرفقات
            $mediaRows = [];
            foreach ($plan['media'] as $i => $m) {
                $mid = $this->nextMedia++;
                // الأكواد ليها ملف خاص أصلًا؛ باقي الأنواع كل صف ياخد مساره
                if ($m['kind'] !== 'code') {
                    foreach (['path' => '', 'thumb' => '_thumb'] as $key => $suffix) {
                        if (!empty($m[$key])) {
                            $dest = DemoSocialKit::MEDIA_DIR . "/m/{$mid}{$suffix}." . pathinfo($m[$key], PATHINFO_EXTENSION);
                            $m[$key] = DemoSocialKit::copyTo(basename($m[$key]), $dest)['path'] ?? $m[$key];
                        }
                    }
                }
                $this->put('post_media', [
                    'id' => $mid, 'post_id' => $id, 'user_id' => $a['uid'], 'kind' => $m['kind'], 'stored_path' => $m['path'], 'thumbnail_path' => $m['thumb'] ?? null,
                    'original_name' => $m['name'], 'mime_type' => $m['mime'], 'extension' => $m['ext'], 'size_bytes' => $m['size'],
                    'width' => $m['w'] ?? null, 'height' => $m['h'] ?? null, 'duration_seconds' => $m['dur'] ?? null, 'page_count' => $m['pages'] ?? null,
                    'alt_text' => $m['alt'] ?? null, 'caption' => null, 'sort_order' => $i, 'meta' => isset($m['meta']) ? json_encode($m['meta'], JSON_UNESCAPED_UNICODE) : null,
                    'created_at' => $this->ts($pub->copy()->subMinutes(mt_rand(1, 20))),
                ]);
                $mediaRows[] = $mid;
                $this->st['media']++;
            }

            // إعدادات
            $cm = DemoKit::weighted(['everyone' => 86, 'followers' => 5, 'contacts' => 3, 'none' => 6]);
            if ($vis === 'private') {
                $cm = 'everyone';
            }
            $c = ['react' => 0, 'comments' => 0, 'reposts' => 0, 'saves' => 0, 'shares' => 0, 'views' => 0];

            $repostOf = null;
            if ($isRepost) {
                $orig = DemoKit::pick($this->publicIds);
                $repostOf = $orig[0];
                $pub = Carbon::parse($orig[2])->addHours(mt_rand(2, 200))->min($this->now);
                $publishedAt = $pub;
            }

            if ($status === 'published') {
                $this->engage($id, $a, $vis, $cm, $pub, $c, $plan['kind'], $mediaRows);
            }

            $pinned = null;
            if ($status === 'published' && $vis === 'public' && !isset($pinnedBy[$a['uid']]) && DemoKit::chance(4) && $a['type'] !== 'uni') {
                $pinned = $pub->copy()->addHours(mt_rand(1, 48));
                $pinnedBy[$a['uid']] = 1;
            }
            $this->put('posts', [
                'id' => $id, 'user_id' => $a['uid'], 'university_id' => $this->A['uni_id'], 'faculty_id' => $a['fid'],
                'kind' => $plan['kind'], 'title' => $plan['title'], 'body' => $body, 'link_url' => $plan['link'], 'language' => 'ar',
                'visibility' => $vis, 'status' => $status, 'comments_mode' => $cm,
                'allow_repost' => DemoKit::chance(92) ? 1 : 0, 'allow_download' => DemoKit::chance(85) ? 1 : 0, 'allow_run' => 1,
                'hide_counts' => DemoKit::chance(2) ? 1 : 0, 'is_sensitive' => DemoKit::chance(1) ? 1 : 0,
                'repost_of_id' => $repostOf, 'scheduled_at' => $scheduled ? $this->ts($scheduled) : null,
                'published_at' => $publishedAt ? $this->ts($publishedAt) : null,
                'expires_at' => null, 'pinned_at' => $pinned ? $this->ts($pinned) : null,
                'edited_at' => $status === 'published' && DemoKit::chance(6) ? $this->ts($pub->copy()->addMinutes(mt_rand(5, 600))) : null,
                'removed_reason' => $status === 'removed' ? DemoKit::pick(['مخالف لسياسة النشر', 'محتوى غير لائق', 'معلومات مضلّلة', 'إعلان غير مصرّح به']) : null,
                'reactions_count' => $c['react'], 'comments_count' => $c['comments'], 'reposts_count' => 0, 'saves_count' => $c['saves'],
                'shares_count' => $c['shares'], 'views_count' => $c['views'],
                'created_at' => $this->ts($pub->copy()->subMinutes(mt_rand(0, 30))), 'updated_at' => $this->ts($pub),
            ]);
            $this->st['posts']++;
            if ($isRepost) {
                $this->st['reposts']++;
                $this->repostBump[$repostOf] = ($this->repostBump[$repostOf] ?? 0) + 1;
            }
            if ($status === 'published' && $vis === 'public' && !$isRepost) {
                $this->publicIds[] = [$id, $a['uid'], $this->ts($pub)];
            }

            // الوسوم + إشارات + جمهور مخصص
            foreach (array_unique($tags) as $t) {
                $this->put('post_hashtags', ['post_id' => $id, 'tag' => mb_substr($t, 0, 60)]);
            }
            if (DemoKit::chance(12)) {
                foreach (array_unique(DemoSocialKit::sample($this->everyone, mt_rand(1, 3))) as $m) {
                    if ($m !== $a['uid']) {
                        $this->put('post_mentions', ['post_id' => $id, 'user_id' => $m]);
                    }
                }
            }
            if ($vis === 'selected') {
                foreach (array_unique(DemoSocialKit::sample($this->everyone, mt_rand(3, 10))) as $m) {
                    $this->put('post_audience', ['post_id' => $id, 'user_id' => $m]);
                }
            }
            if (($n + 1) % 250 === 0) {
                $this->flush();
            }
        }
        $this->flush();
        // reposts_count الحقيقي
        foreach ($this->repostBump as $pid => $cnt) {
            DB::table('posts')->where('id', $pid)->update(['reposts_count' => $cnt]);
        }
    }

    private array $repostBump = [];

    /**
     * يقرر شكل المنشور: النوع، النص، الميديا. @return array{kind:string,title:?string,body:string,tags:array,link:?string,media:array}
     */
    private function plan(array $a, string $cat, bool $repost, bool $hasMedia): array
    {
        $K = DemoSocialKit::class;
        $out = ['kind' => 'text', 'title' => null, 'body' => '', 'tags' => [], 'link' => null, 'media' => []];

        if ($repost) {
            $out['body'] = DemoKit::pick(['مشاركة مفيدة للجميع 👇', 'أنصح الجميع بقراءة هذا', 'شاركت المنشور لتعم الفائدة', 'مهم جدًا للطلاب']);
            $out['tags'] = [];

            return $out;
        }

        $codeChance = in_array($a['type'], ['student', 'doctor', 'ta'], true) ? 8 : 0;
        if (DemoKit::chance($codeChance)) {
            [$lang, $ext, $title, $code, $runner] = DemoKit::pick($K::CODE);
            $this->codeSeq++;
            $f = $K::writeText('code_' . $this->codeSeq . '.txt', $code);
            $out['kind'] = 'code';
            $out['title'] = $title;
            $out['body'] = DemoKit::pick(['شاركت معكم هذا المثال البسيط، جربوه وعدّلوا عليه.', 'كود سريع للتوضيح، أي ملاحظات مرحب بها.', 'مثال عملي للمذاكرة والتطبيق.']);
            $out['tags'] = array_values(array_unique([$lang === 'javascript' ? 'javascript' : ($lang === 'python' ? 'python' : 'برمجة'), 'برمجة']));
            $out['media'][] = ['kind' => 'code', 'path' => $f['path'], 'size' => $f['size'], 'name' => 'snippet.' . $ext, 'mime' => 'text/plain', 'ext' => $ext,
                'meta' => ['language' => $lang, 'lines' => substr_count($code, "\n") + 1, 'runner' => $runner]];

            return $out;
        }

        if (DemoKit::chance(4)) {
            [$t, $b, $tg] = DemoKit::pick($K::POST_TEXTS['link']);
            $out = ['kind' => 'link', 'title' => $t, 'body' => $b, 'tags' => $tg, 'link' => DemoKit::pick($K::LINKS), 'media' => []];

            return $out;
        }

        $pool = $K::POST_TEXTS[$cat] ?? $K::POST_TEXTS['student'];
        [$t, $b, $tg] = DemoKit::pick($pool);
        $out['title'] = $t;
        $out['body'] = $b;
        $out['tags'] = $tg;
        if (!$hasMedia) {
            return $out;
        }

        $imgP = match ($cat) { 'announce', 'faculty' => 70, 'student' => 35, 'member' => 20, default => 15 };
        $docP = match ($cat) { 'doctor' => 45, 'study' => 38, 'faculty' => 10, default => 5 };
        $r = mt_rand(1, 100);
        if (DemoKit::chance(2)) {
            $v = mt_rand(1, count($K::VOICES));
            $f = $K::file(sprintf('voice_%02d.m4a', $v));
            if ($f) {
                $out['kind'] = 'audio';
                $out['media'][] = ['kind' => 'audio', 'path' => $f['path'], 'size' => $f['size'], 'name' => 'voice-note.m4a', 'mime' => 'audio/mp4', 'ext' => 'm4a', 'dur' => $K::VOICES[$v - 1]];
            }
        } elseif ($r <= $imgP) {
            $n = DemoKit::chance(18) ? mt_rand(2, 4) : 1;
            $ids = [];
            for ($i = 0; $i < $n; $i++) {
                $ids[] = mt_rand(1, $K::IMAGES);
            }
            foreach (array_unique($ids) as $i) {
                $f = $K::file(sprintf('img_%02d.jpg', $i));
                if ($f) {
                    $out['media'][] = ['kind' => 'image', 'path' => $f['path'], 'size' => $f['size'], 'name' => sprintf('poster-%02d.jpg', $i), 'mime' => 'image/jpeg', 'ext' => 'jpg',
                        'w' => 1200, 'h' => 675, 'alt' => $t ?: 'صورة المنشور'];
                }
            }
            $out['kind'] = $n > 1 ? 'media' : 'media';
        } elseif ($r <= $imgP + $docP) {
            $d = mt_rand(1, $K::DOCS);
            $f = $K::file(sprintf('doc_%02d.pdf', $d));
            if ($f) {
                $out['kind'] = 'document';
                $out['media'][] = ['kind' => 'pdf', 'path' => $f['path'], 'thumb' => $K::file(sprintf('doc_%02d_thumb.jpg', $d))['path'] ?? null, 'size' => $f['size'],
                    'name' => sprintf('lecture-notes-%02d.pdf', $d), 'mime' => 'application/pdf', 'ext' => 'pdf', 'pages' => 4];
                if (DemoKit::chance(12)) {
                    $i = mt_rand(1, $K::IMAGES);
                    $g = $K::file(sprintf('img_%02d.jpg', $i));
                    if ($g) {
                        $out['kind'] = 'mixed';
                        $out['media'][] = ['kind' => 'image', 'path' => $g['path'], 'size' => $g['size'], 'name' => sprintf('image-%02d.jpg', $i), 'mime' => 'image/jpeg', 'ext' => 'jpg', 'w' => 1200, 'h' => 675];
                    }
                }
            }
        }

        return $out;
    }

    /** التفاعل على منشور منشور: ردود فعل + تعليقات + حفظ + مشاركات + مشاهدات. بيحدّث $c. */
    private function engage(int $id, array $a, string $vis, string $cm, Carbon $pub, array &$c, string $kind, array $mediaIds): void
    {
        $pool = ($vis === 'faculty' || ($vis === 'followers' && $a['fid'])) && !empty($this->byFac[$a['fid']] ?? null)
            ? $this->byFac[$a['fid']]
            : $this->everyone;
        if ($vis === 'private') {
            $pool = [$a['uid']];
        }
        $maxN = count($pool);
        $boost = in_array($kind, ['media', 'document', 'mixed'], true) ? 1.4 : 1.0;
        $n = DemoKit::chance(8) ? 0 : (int) floor($a['scale'] * $boost * (mt_rand(1, 100) / 100) ** 2 * 2) + mt_rand(0, 3);
        $n = min($n, $maxN, 400);
        $span = max(3600, min($this->now->getTimestamp() - $pub->getTimestamp(), 14 * 86400));

        $reactors = $n > 0 ? array_unique(DemoSocialKit::sample($pool, $n)) : [];
        foreach ($reactors as $u) {
            if ($u === $a['uid'] && DemoKit::chance(70)) {
                continue;
            }
            $this->put('post_reactions', ['post_id' => $id, 'user_id' => $u, 'type' => DemoSocialKit::reaction(), 'created_at' => $this->ts(Carbon::createFromTimestamp($pub->getTimestamp() + mt_rand(60, $span)))]);
            $c['react']++;
            $this->st['react']++;
        }

        // مشاهدات (أكتر من التفاعل)
        $vn = min($maxN, (int) ($n * mt_rand(15, 40) / 10) + mt_rand(0, 6));
        $viewers = $vn > 0 ? array_unique(DemoSocialKit::sample($pool, $vn)) : [];
        $isLong = in_array($kind, ['document', 'media', 'mixed', 'audio'], true);
        foreach ($viewers as $u) {
            $first = Carbon::createFromTimestamp($pub->getTimestamp() + mt_rand(30, $span));
            $views = DemoKit::chance(18) ? mt_rand(2, 4) : 1;
            $this->put('post_views', [
                'post_id' => $id, 'viewer_id' => $u, 'views' => $views, 'dwell_ms' => mt_rand(1500, $isLong ? 90000 : 25000),
                'completed' => $isLong && DemoKit::chance(40) ? 1 : 0,
                'first_viewed_at' => $this->ts($first), 'last_viewed_at' => $this->ts($first->copy()->addMinutes($views > 1 ? mt_rand(5, 900) : 0)),
            ]);
            $c['views'] += $views;
            $this->st['views']++;
        }
        $c['views'] += mt_rand(0, 5);   // مشاهدات زوّار غير مسجّلة في post_views

        // الحفظ
        $sn = (int) floor($n * mt_rand(2, 12) / 100) + (DemoKit::chance(20) ? 1 : 0);
        foreach (array_slice($reactors, 0, $sn) as $u) {
            $col = isset($this->collections[$u]) && DemoKit::chance(45) ? DemoKit::pick($this->collections[$u]) : null;
            $this->put('post_saves', ['post_id' => $id, 'user_id' => $u, 'collection_id' => $col, 'created_at' => $this->ts($pub->copy()->addMinutes(mt_rand(5, 6000)))]);
            $c['saves']++;
            $this->st['saves']++;
        }
        // المشاركات
        $shn = (int) floor($n * mt_rand(1, 8) / 100);
        foreach (array_slice($reactors, 0, $shn) as $u) {
            $this->put('post_shares', ['post_id' => $id, 'user_id' => $u, 'channel' => DemoKit::weighted(['link' => 50, 'chat' => 35, 'external' => 15]), 'created_at' => $this->ts($pub->copy()->addMinutes(mt_rand(5, 5000)))]);
            $c['shares']++;
        }

        // التعليقات
        if ($cm === 'none') {
            return;
        }
        $cn = min(12, (int) floor($n * mt_rand(5, 25) / 100) + (DemoKit::chance(35) ? mt_rand(1, 3) : 0));
        for ($i = 0; $i < $cn; $i++) {
            $cid = $this->nextComment++;
            $writer = DemoKit::pick($pool);
            $at = Carbon::createFromTimestamp($pub->getTimestamp() + mt_rand(120, $span));
            $deleted = DemoKit::chance(2);
            $replies = DemoKit::chance(35) ? mt_rand(1, 3) : 0;
            $liveReplies = 0;
            $likes = 0;
            foreach (array_unique(DemoSocialKit::sample($pool, min(count($pool), mt_rand(0, 8)))) as $lu) {
                $this->put('post_comment_likes', ['comment_id' => $cid, 'user_id' => $lu, 'type' => DemoSocialKit::reaction(), 'created_at' => $this->ts($at->copy()->addMinutes(mt_rand(1, 3000)))]);
                $likes++;
            }
            for ($r = 0; $r < $replies; $r++) {
                $rid = $this->nextComment++;
                $rdel = DemoKit::chance(2);
                $replier = DemoKit::chance(60) ? $a['uid'] : DemoKit::pick($pool);
                $rat = $at->copy()->addMinutes(mt_rand(5, 2500))->min($this->now);
                $this->put('post_comments', [
                    'id' => $rid, 'post_id' => $id, 'user_id' => $replier, 'parent_id' => $cid, 'body' => DemoKit::pick(DemoSocialKit::REPLIES),
                    'likes_count' => 0, 'replies_count' => 0, 'created_at' => $this->ts($rat), 'updated_at' => $this->ts($rat), 'edited_at' => null,
                    'deleted_at' => $rdel ? $this->ts($rat->copy()->addHours(1)) : null,
                ]);
                if (!$rdel) {
                    $liveReplies++;
                    $c['comments']++;
                    $this->st['comments']++;
                }
            }
            $this->put('post_comments', [
                'id' => $cid, 'post_id' => $id, 'user_id' => $writer, 'parent_id' => null, 'body' => DemoKit::pick(DemoSocialKit::COMMENTS),
                'likes_count' => $likes, 'replies_count' => $liveReplies, 'created_at' => $this->ts($at->min($this->now)), 'updated_at' => $this->ts($at->min($this->now)),
                'edited_at' => DemoKit::chance(5) ? $this->ts($at->copy()->addMinutes(7)->min($this->now)) : null,
                'deleted_at' => $deleted ? $this->ts($at->copy()->addHours(2)->min($this->now)) : null,
            ]);
            if (!$deleted) {
                $c['comments']++;
                $this->st['comments']++;
            }
        }
    }

    // ───────────────────────────── per-user data ─────────────────────────────

    private function seedPersonal(): void
    {
        $this->flush();
        $postIds = DB::table('posts')->where('status', 'published')->where('visibility', 'public')->orderByDesc('id')->limit(600)->pluck('user_id', 'id')->all();
        $ids = array_keys($postIds);
        if (!$ids) {
            return;
        }
        // إخفاء منشورات
        $seen = [];
        foreach (DemoSocialKit::sample($this->studentUids, 450) as $u) {
            $pid = DemoKit::pick($ids);
            if (isset($seen[$u . ':' . $pid]) || (int) $postIds[$pid] === $u) {
                continue;
            }
            $seen[$u . ':' . $pid] = 1;
            $this->put('post_hides', ['user_id' => $u, 'post_id' => $pid, 'reason' => DemoKit::pick(['not_interested', 'seen_too_much', 'irrelevant', 'other']), 'created_at' => $this->ts($this->now->copy()->subDays(mt_rand(0, 30)))]);
        }
        // كتم كُتّاب
        $mut = [];
        foreach (DemoSocialKit::sample($this->studentUids, 140) as $u) {
            $m = DemoKit::pick($this->studentUids);
            if ($m !== $u && !isset($mut[$u . ':' . $m])) {
                $mut[$u . ':' . $m] = 1;
                $this->put('post_author_mutes', ['user_id' => $u, 'muted_user_id' => $m, 'created_at' => $this->ts($this->now->copy()->subDays(mt_rand(0, 60)))]);
            }
        }
        // اهتمامات المستخدمين (للتوصيات)
        foreach (DemoSocialKit::sample($this->everyone, 1500) as $u) {
            foreach (array_unique(DemoSocialKit::sample(DemoSocialKit::HASHTAGS, mt_rand(3, 8))) as $t) {
                $this->put('user_post_interests', ['user_id' => $u, 'tag' => $t, 'weight' => round(mt_rand(10, 300) / 100, 2), 'updated_at' => $this->ts($this->now->copy()->subDays(mt_rand(0, 40)))]);
            }
        }
        // بلاغات: على منشورات + على تعليقات
        $commentIds = DB::table('post_comments')->whereIn('post_id', array_slice($ids, 0, 200))->whereNull('deleted_at')->limit(120)->get(['id', 'post_id'])->all();
        $rep = [];
        for ($i = 0; $i < 70; $i++) {
            $isC = $commentIds && DemoKit::chance(35);
            $cm = $isC ? DemoKit::pick($commentIds) : null;
            $pid = $isC ? (int) $cm->post_id : DemoKit::pick($ids);
            $rid = DemoKit::pick($this->studentUids);
            $key = $pid . ':' . ($isC ? $cm->id : 0) . ':' . $rid;
            if (isset($rep[$key])) {
                continue;
            }
            $rep[$key] = 1;
            $status = DemoKit::weighted(['pending' => 45, 'resolved' => 30, 'dismissed' => 25]);
            $at = $this->now->copy()->subDays(mt_rand(0, 40));
            $this->put('post_reports', [
                'post_id' => $pid, 'comment_id' => $isC ? (int) $cm->id : null, 'reporter_id' => $rid, 'reason' => DemoKit::pick(DemoSocialKit::REPORT_REASONS),
                'details' => DemoKit::pick(DemoSocialKit::REPORT_DETAILS), 'status' => $status,
                'resolved_by' => $status === 'pending' ? null : $this->A['uni_user'], 'resolved_at' => $status === 'pending' ? null : $this->ts($at->copy()->addHours(mt_rand(2, 90))->min($this->now)),
                'resolution' => $status === 'pending' ? null : ($status === 'dismissed' ? 'dismissed' : ($isC ? 'comment_removed' : 'post_removed')),
                'created_at' => $this->ts($at),
            ]);
            $this->st['reports']++;
        }
        $this->flush();
    }
}
