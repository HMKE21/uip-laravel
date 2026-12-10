<?php

namespace App\Services;

use App\Repositories\NotificationRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * إشعارات الريلز (نفس فكرة PostNotifier). أنواعها:
 *   reel_comment | reel_reply   (بند 4)
 *   reel_like | reel_repost     (بند 8) — بتتبعت مرة واحدة لكل (مستخدم، ريل، نوع) كل 24 ساعة، فالضغط على اللايك/شيله المتكرر مبيغرّقش صاحب الريل.
 *   reel_removed | reel_restored (بند 8) — قرار الأدمن على الريل (حذف بعد بلاغ / استرجاع).
 * (NotificationService بيصنّف النوع بالكلمة: comment/reply => messages، وأي نوع reel_* تاني => university.)
 * الرابط /{portal}/reels?reel={id} — نفس شكل رابط المشاركة اللي الفرونت بيفتحه، والـ portal بيتحدد من دور المستلم.
 * أي فشل بيتبلع: الإشعار مش لازم يكسر الكومنت نفسه. مفيش إشعار لنفسك، ولا بين مستخدمين بينهم حظر.
 */
class ReelNotifier
{
    public function __construct(private NotificationService $notifications, private RoleService $roles)
    {
    }

    public function notify(int $toUserId, int $fromUserId, string $type, string $verb, ?int $reelId = null, ?string $snippet = null): void
    {
        if ($toUserId <= 0 || $toUserId === $fromUserId) {
            return;
        }
        try {
            if ($this->blocked($toUserId, $fromUserId)) {
                return;
            }
            $name = (string) DB::table('users')->where('id', $fromUserId)->value('full_name');
            $portal = NotificationRepository::portalsForRole($this->roles->primaryRoleFor($toUserId))[0] ?? 'student';
            $link = $reelId ? "/{$portal}/reels?reel={$reelId}" : "/{$portal}/reels";
            $this->notifications->notify(
                $toUserId,
                $type,
                trim($name . ' ' . $verb),
                $snippet !== null ? mb_substr(trim($snippet), 0, 140) : null,
                $link
            );
        } catch (\Throwable $e) {
            Log::debug('reel notification failed: ' . $e->getMessage());
        }
    }

    /**
     * زي notify() بس بيتخطّى لو نفس المستخدم بعت نفس النوع على نفس الريل في آخر $hours ساعة (لايك/ريبوست).
     * الفحص بالعنوان + الرابط + النوع عشان إشعار مستخدم تاني ميتحسبش تكرار.
     */
    public function notifyOnce(int $toUserId, int $fromUserId, string $type, string $verb, int $reelId, int $hours = 24): void
    {
        if ($toUserId <= 0 || $toUserId === $fromUserId) {
            return;
        }
        try {
            $name = (string) DB::table('users')->where('id', $fromUserId)->value('full_name');
            $portal = NotificationRepository::portalsForRole($this->roles->primaryRoleFor($toUserId))[0] ?? 'student';
            $exists = DB::table('notifications')
                ->where('user_id', $toUserId)->where('type', $type)
                ->where('title', trim($name . ' ' . $verb))
                ->where('link_url', "/{$portal}/reels?reel={$reelId}")
                ->where('created_at', '>=', now()->subHours(max(1, $hours)))
                ->exists();
            if ($exists) {
                return;
            }
        } catch (\Throwable $e) {
            Log::debug('reel notification dedupe failed: ' . $e->getMessage());
        }
        $this->notify($toUserId, $fromUserId, $type, $verb, $reelId);
    }

    /**
     * إشعار من النظام/الأدمن (قرار مراجعة): من غير اسم المرسل — العنوان نص كامل جاهز، والسبب في الـ body.
     * أي فشل بيتبلع.
     */
    public function notifySystem(int $toUserId, string $type, string $title, ?int $reelId = null, ?string $body = null): void
    {
        if ($toUserId <= 0) {
            return;
        }
        try {
            $portal = NotificationRepository::portalsForRole($this->roles->primaryRoleFor($toUserId))[0] ?? 'student';
            $link = $reelId ? "/{$portal}/reels?reel={$reelId}" : "/{$portal}/reels/mine";
            $this->notifications->notify(
                $toUserId,
                $type,
                $title,
                $body !== null ? mb_substr(trim($body), 0, 140) : null,
                $link
            );
        } catch (\Throwable $e) {
            Log::debug('reel system notification failed: ' . $e->getMessage());
        }
    }

    public function blocked(int $a, int $b): bool
    {
        return DB::table('user_blocks')->where(function ($w) use ($a, $b) {
            $w->where(fn ($x) => $x->where('blocker_user_id', $a)->where('blocked_user_id', $b))
                ->orWhere(fn ($x) => $x->where('blocker_user_id', $b)->where('blocked_user_id', $a));
        })->exists();
    }
}
