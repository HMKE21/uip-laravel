<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * تفاعلات الريلز: لايك / حفظ / ريبوست / مشاركة / مشاهدة.
 *
 *  - كل لايك/حفظ/ريبوست idempotent (on = true بيضيف لو مش موجود، on = false بيشيل لو موجود)، فالضغط المزدوج على الفيديو للايك
 *    مبيلغيش اللايك أبدًا، وإعادة إرسال نفس الطلب مبتزوّدش العدّاد. العدّاد بيتحرّك بس لما الصف فعلًا اتضاف/اتشال.
 *  - كل عملية بتعدّي على ReelService::find (الرؤية: حظر / بروفايل مقفول / خصوصية الريل) ولازم الريل يكون published.
 *  - العدّادات المخفية (hide_counts) مبترجعش لغير صاحب الريل.
 *  - إشعارات (بند 8): اللايك والريبوست بيبعتوا إشعار لصاحب الريل بس لما الصف اتضاف فعلًا (مش على إعادة الإرسال)،
 *    ومرة واحدة كل 24 ساعة لكل مستخدم (ReelNotifier::notifyOnce) — لايك/شيل/لايك مبيغرّقش صاحب الريل.
 */
class ReelInteractionService
{
    /** @var array<string,array{table:string,col:string,flag:string}> */
    private const KINDS = [
        'like'   => ['table' => 'reel_likes',   'col' => 'likes_count',   'flag' => 'liked_by_me'],
        'save'   => ['table' => 'reel_saves',   'col' => 'saves_count',   'flag' => 'saved_by_me'],
        'repost' => ['table' => 'reel_reposts', 'col' => 'reposts_count', 'flag' => 'reposted_by_me'],
    ];

    private const MAX_CHAT_TARGETS = 10;
    private const SHARE_CHANNELS = ['link', 'chat', 'embed', 'other'];
    private const VIEW_DEDUPE_MINUTES = 30;
    private const VIEW_MIN_MS = 1500;

    public function __construct(private ReelService $reels, private ReelNotifier $notifier)
    {
    }

    /**
     * @return array<string,mixed> { liked_by_me|saved_by_me|reposted_by_me: bool, counts: ?array }
     * @throws \RuntimeException
     */
    public function set(int $uid, int $reelId, string $kind, bool $on): array
    {
        $k = self::KINDS[$kind] ?? null;
        if (!$k) {
            throw new \RuntimeException('Invalid action.');
        }
        $reel = $this->target($uid, $reelId);
        if ($kind === 'repost' && (int) $reel->user_id === $uid) {
            throw new \RuntimeException('You cannot repost your own reel.');
        }

        $added = 0;
        DB::transaction(function () use ($uid, $reelId, $k, $on, &$added) {
            if ($on) {
                $added = DB::table($k['table'])->insertOrIgnore(['reel_id' => $reelId, 'user_id' => $uid, 'created_at' => now()]);
                if ($added) {
                    DB::table('reels')->where('id', $reelId)->increment($k['col']);
                }
            } else {
                $removed = DB::table($k['table'])->where('reel_id', $reelId)->where('user_id', $uid)->delete();
                if ($removed) {
                    DB::table('reels')->where('id', $reelId)->where($k['col'], '>', 0)->decrement($k['col']);
                }
            }
        });

        // الإشعار بعد الـ commit (فشله مبيأثرش على التفاعل نفسه — ReelNotifier بيبلع أي استثناء).
        if ($on && $added) {
            if ($kind === 'like') {
                $this->notifier->notifyOnce((int) $reel->user_id, $uid, 'reel_like', 'liked your reel', $reelId);
            } elseif ($kind === 'repost') {
                $this->notifier->notifyOnce((int) $reel->user_id, $uid, 'reel_repost', 'reposted your reel', $reelId);
            }
        }

        return [$k['flag'] => $on ? true : false] + $this->state($uid, $reelId);
    }

    /**
     * مشاركة (نسخ رابط / شات / تضمين): كل مشاركة بتتسجّل وبتزوّد العدّاد.
     *
     * @return array<string,mixed>
     * @throws \RuntimeException
     */
    public function share(int $uid, int $reelId, string $channel = 'link'): array
    {
        $this->target($uid, $reelId);
        $channel = in_array($channel, self::SHARE_CHANNELS, true) ? $channel : 'other';
        DB::transaction(function () use ($uid, $reelId, $channel) {
            DB::table('reel_shares')->insert(['reel_id' => $reelId, 'user_id' => $uid, 'channel' => $channel, 'created_at' => now()]);
            DB::table('reels')->where('id', $reelId)->increment('shares_count');
        });

        return $this->state($uid, $reelId);
    }

    /**
     * مشاركة الريل في محادثات المنصة: السيرفر هو اللي بيبعت الرسالة، والعدّاد بيزيد بعدد الرسائل اللي اتبعتت فعلاً
     * (فشل الإرسال = مفيش زيادة). كل محادثة ليها نتيجة لوحدها عشان الفرونت يعرض اللي نجح واللي فشل.
     *
     * @param array<int,mixed> $conversationIds
     * @return array{results:array<int,array<string,mixed>>,sent:int,counts:?array<string,int>}
     * @throws \RuntimeException
     */
    public function shareToChats(int $uid, int $reelId, array $conversationIds, string $link, string $note = ''): array
    {
        $this->target($uid, $reelId);
        $ids = array_values(array_unique(array_filter(array_map('intval', $conversationIds), fn ($i) => $i > 0)));
        if (!$ids) {
            throw new \RuntimeException('Pick at least one conversation.');
        }
        if (count($ids) > self::MAX_CHAT_TARGETS) {
            throw new \RuntimeException('You can send to at most ' . self::MAX_CHAT_TARGETS . ' conversations at once.');
        }
        // الرابط لازم يبقى رابط ريل بتاع الريل ده بالظبط (مفيش نص حر بيتحوّل لرسالة باسم المستخدم).
        if (!preg_match('~^https?://[^\s/]+/(?:[a-z0-9-]+/)?reels\?reel=' . $reelId . '$~i', $link)) {
            throw new \RuntimeException('Invalid reel link.');
        }
        $note = trim(mb_substr($note, 0, 500));
        $body = $note !== '' ? $note . "\n" . $link : $link;

        $messaging = app(MessagingService::class);
        $results = [];
        $sent = 0;
        foreach ($ids as $cid) {
            try {
                $messaging->sendMessage($cid, $uid, $body);
                DB::transaction(function () use ($uid, $reelId) {
                    DB::table('reel_shares')->insert(['reel_id' => $reelId, 'user_id' => $uid, 'channel' => 'chat', 'created_at' => now()]);
                    DB::table('reels')->where('id', $reelId)->increment('shares_count');
                });
                $results[] = ['conversation_id' => $cid, 'ok' => true];
                $sent++;
            } catch (\RuntimeException $e) {
                $results[] = ['conversation_id' => $cid, 'ok' => false, 'error' => $e->getMessage()];
            }
        }

        return ['results' => $results, 'sent' => $sent] + $this->state($uid, $reelId);
    }

    /**
     * مشاهدة: بتتحسب (views_count) لو اتفرّج أكتر من ثانية ونص أو خلّص الريل، ومرة واحدة لكل مستخدم كل 30 دقيقة
     * (إعادة التشغيل/اللوب مبتزوّدش). مشاهدات صاحب الريل لنفسه مبتتحسبش. الصف الأخير بيتحدّث بأطول مدة مشاهدة.
     *
     * @return array<string,mixed>
     * @throws \RuntimeException
     */
    public function view(int $uid, int $reelId, int $watchedMs, bool $completed): array
    {
        $reel = $this->target($uid, $reelId);
        $watchedMs = min(3600000, max(0, $watchedMs));
        if ((int) $reel->user_id === $uid || (!$completed && $watchedMs < self::VIEW_MIN_MS)) {
            return $this->state($uid, $reelId);
        }

        DB::transaction(function () use ($uid, $reelId, $watchedMs, $completed) {
            $recent = DB::table('reel_views')->where('reel_id', $reelId)->where('user_id', $uid)
                ->where('created_at', '>=', now()->subMinutes(self::VIEW_DEDUPE_MINUTES))
                ->orderByDesc('id')->lockForUpdate()->first();
            if ($recent) {
                DB::table('reel_views')->where('id', $recent->id)->update([
                    'watched_ms' => max((int) $recent->watched_ms, $watchedMs),
                    'completed'  => ((bool) $recent->completed || $completed) ? 1 : 0,
                ]);

                return;
            }
            DB::table('reel_views')->insert([
                'reel_id' => $reelId, 'user_id' => $uid, 'watched_ms' => $watchedMs, 'completed' => $completed ? 1 : 0, 'created_at' => now(),
            ]);
            DB::table('reels')->where('id', $reelId)->increment('views_count');
        });

        return $this->state($uid, $reelId);
    }

    /** الريل لو المستخدم يقدر يشوفه وهو منشور، وإلا استثناء. */
    private function target(int $uid, int $reelId): object
    {
        $r = $this->reels->find($uid, $reelId, false);
        if (!$r || $r->status !== 'published' || $r->deleted_at !== null) {
            throw new \RuntimeException('Reel not found.');
        }

        return $r;
    }

    /** @return array{counts:?array<string,int>} */
    private function state(int $uid, int $reelId): array
    {
        $r = DB::table('reels')->where('id', $reelId)->first(['user_id', 'hide_counts', 'likes_count', 'comments_count', 'reposts_count', 'saves_count', 'shares_count', 'views_count']);
        $show = $r && ((int) $r->user_id === $uid || !(bool) $r->hide_counts);

        return ['counts' => $show ? [
            'likes' => (int) $r->likes_count, 'comments' => (int) $r->comments_count, 'reposts' => (int) $r->reposts_count,
            'saves' => (int) $r->saves_count, 'shares' => (int) $r->shares_count, 'views' => (int) $r->views_count,
        ] : null];
    }
}
