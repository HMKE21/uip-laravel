<?php

namespace App\Services;

use App\Repositories\NotificationRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * إشعارات الريلز (نفس فكرة PostNotifier). أنواعها: reel_comment | reel_reply.
 * (NotificationService بيصنّف النوع بالكلمة: comment/reply => messages.)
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

    public function blocked(int $a, int $b): bool
    {
        return DB::table('user_blocks')->where(function ($w) use ($a, $b) {
            $w->where(fn ($x) => $x->where('blocker_user_id', $a)->where('blocked_user_id', $b))
                ->orWhere(fn ($x) => $x->where('blocker_user_id', $b)->where('blocked_user_id', $a));
        })->exists();
    }
}
