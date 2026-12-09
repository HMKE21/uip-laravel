<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * قايمة الثلاث نقاط في الريلز: إبلاغ / "عرض أقل" / "شيء ما لا يعمل".
 *
 *  - كل عملية بتفحص إن المستخدم يقدر يشوف الريل أصلًا (ReelService::find) — مفيش تسريب لوجود ريل خاص.
 *  - الإبلاغ idempotent: نفس المستخدم على نفس الريل مرة واحدة (إعادة الإرسال مبتعملش بلاغ جديد ولا بتزوّد العدّاد).
 *  - لما عدد المبلّغين المختلفين (pending) يوصل REELS_AUTO_HIDE_REPORTS الريل بيتوقّف (archived) لحد مراجعة الأدمن.
 *  - الرسائل الحرة مبتتخزّنش HTML (strip_tags) وبتتقصّ على حدود الأعمدة.
 */
class ReelMenuService
{
    public function __construct(private ReelService $reels)
    {
    }

    private function visible(int $uid, int $reelId): object
    {
        $reel = $this->reels->find($uid, $reelId, false);
        if (!$reel) {
            throw new \RuntimeException('Reel not found.');
        }

        return $reel;
    }

    private function clean(?string $text, int $max): ?string
    {
        if ($text === null) {
            return null;
        }
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($text)) ?? '');

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    /** @return array{reported:bool,already:bool} */
    public function report(int $uid, int $reelId, string $reason, ?string $details): array
    {
        $reel = $this->visible($uid, $reelId);
        if ((int) $reel->user_id === $uid) {
            throw new \RuntimeException('You cannot report your own reel.');
        }
        if (!in_array($reason, (array) config('reels.report_reasons'), true)) {
            throw new \RuntimeException('Invalid report reason.');
        }
        $details = $this->clean($details, 1000);

        $already = DB::table('reel_reports')->where('reel_id', $reelId)->where('reporter_id', $uid)->exists();
        if (!$already) {
            DB::table('reel_reports')->insertOrIgnore([
                'reel_id' => $reelId, 'reporter_id' => $uid, 'reason' => $reason,
                'details' => $details, 'status' => 'pending', 'created_at' => now(),
            ]);
            $this->autoHide($reelId);
        }
        // المبلّغ مش عايز يشوف الريل تاني.
        DB::table('reel_hides')->insertOrIgnore(['reel_id' => $reelId, 'user_id' => $uid, 'reason' => 'other', 'created_at' => now()]);

        return ['reported' => true, 'already' => $already];
    }

    private function autoHide(int $reelId): void
    {
        $threshold = (int) config('reels.auto_hide_reports');
        if ($threshold <= 0) {
            return;
        }
        $distinct = (int) DB::table('reel_reports')->where('reel_id', $reelId)->where('status', 'pending')->distinct()->count('reporter_id');
        if ($distinct >= $threshold) {
            DB::table('reels')->where('id', $reelId)->where('status', 'published')
                ->update(['status' => 'archived', 'removed_reason' => 'Pending moderator review']);
        }
    }

    public function hide(int $uid, int $reelId, ?string $reason): void
    {
        $reel = $this->visible($uid, $reelId);
        if ((int) $reel->user_id === $uid) {
            throw new \RuntimeException('You cannot hide your own reel.');
        }
        $reason = in_array($reason, (array) config('reels.hide_reasons'), true) ? $reason : 'not_interested';
        DB::table('reel_hides')->insertOrIgnore(['reel_id' => $reelId, 'user_id' => $uid, 'reason' => $reason, 'created_at' => now()]);
    }

    public function unhide(int $uid, int $reelId): void
    {
        DB::table('reel_hides')->where('reel_id', $reelId)->where('user_id', $uid)->delete();
    }

    /** "شيء ما لا يعمل": reel_id اختياري (مشكلة عامة في الريلز). */
    public function feedback(int $uid, ?int $reelId, string $category, ?string $message, ?string $device): void
    {
        if ($reelId) {
            $this->visible($uid, $reelId);
        }
        if (!in_array($category, (array) config('reels.feedback_categories'), true)) {
            $category = 'other';
        }
        $message = $this->clean($message, 1000);
        $sentToday = (int) DB::table('reel_feedback')->where('user_id', $uid)->where('created_at', '>=', now()->startOfDay())->count();
        if ($sentToday >= (int) config('reels.feedback_daily')) {
            throw new \RuntimeException('Too many problem reports today. Please try again tomorrow.');
        }
        DB::table('reel_feedback')->insert([
            'user_id' => $uid, 'reel_id' => $reelId ?: null, 'category' => $category,
            'message' => $message, 'device' => $this->clean($device, 300), 'status' => 'open', 'created_at' => now(),
        ]);
    }
}
