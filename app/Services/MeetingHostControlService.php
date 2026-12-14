<?php

namespace App\Services;

use App\Events\Meetings\ChatSettingsChanged;
use App\Events\Meetings\MeetingHostTransferred;
use App\Events\Meetings\MeetingMuteAll;
use App\Events\Meetings\MeetingLinkChanged;
use App\Events\Meetings\MeetingLockChanged;
use App\Events\Meetings\ParticipantCameraDisabledByHost;
use App\Events\Meetings\ParticipantMediaStateChanged;
use App\Events\Meetings\ParticipantMutedByHost;
use App\Events\Meetings\ParticipantRemovedFromMeeting;
use App\Events\Meetings\ParticipantRoleChanged;
use App\Models\Meeting;
use App\Models\MeetingJoinRequest;
use App\Models\MeetingParticipant;
use App\Repositories\MeetingRepository;

/**
 * Meetings & Collaboration Platform — Round 6 (Host Controls): بند 5
 * (الجزء الخاص بأوامر الهوست/moderator في الـ toolbar — Mute/Remove/
 * Disable camera/Make host/Promote/Remove moderator/Lock meeting)، بند
 * 10 (Participant Management panel — نفس الأوامر من ناحية اللوحة).
 * "End meeting for everyone" و"Manage waiting room" و"Manage
 * permissions (screen sharing)" مش هنا — دول Round 1/2/5 بالفعل
 * (MeetingService::end()، MeetingsApiController::waitingRoom*()،
 * MeetingSignalingService::setScreenSharingLock()) — الملف ده بيغطي
 * بس أوامر الهوست الجديدة اللي محتاجاله Round 6 تحديدًا.
 *
 * نفس فلسفة MeetingChatService بالظبط: المنطق كله هنا، الكنترولر بس
 * بيتحقق من شكل الـ input ويحوّل الاستثناءات لردود API.
 *
 * "actor يدير حد تاني" (مش نفسه) هنا طول الوقت — بعكس
 * MeetingSignalingService اللي فيه actor بيتحكم في حالته هو. الهوست/
 * co-host اللي بيبعت الأمر بيوصلنا كـ $actorUserId (int عادي من
 * uip_user_id في التوكن، زي باقي MeetingsApiController — الهوست/
 * co-host دايمًا مستخدم مسجّل، مفيش ضيف يقدر يدير اجتماع)، والهدف
 * بيوصلنا كـ actor key ('user:5'/'guest:12') بيتحل عبر
 * MeetingSignalingService::resolveTargetActor() — نفس الأسلوب اللي
 * stopParticipantScreenShare() في Round 5 بنته أصلًا.
 *
 * صلاحيات متدرّجة عمدًا (مش "canManage بس" لكل حاجة): mute/disable-
 * camera/remove(مشارك عادي)/lock — هوست أو co-host (canManage).
 * remove(co-host)/promote/demote/make-host — الهوست الأساسي بس
 * (isHost) — عشان co-host مايقدرش يشيل co-host تاني أو يرقّي حد لنفس
 * مستواه من غير علم الهوست الحقيقي.
 */
class MeetingHostControlService
{
    public function __construct(
        private MeetingRepository $meetings,
        private MeetingPolicyService $policy,
        private MeetingSignalingService $signaling,
        private ?MeetingChatService $chat = null
    ) {
    }

    /** Admin → Meetings Control: نسخة من الخدمة بتتخطى فحص هوست/co-host، والأحداث بتظهر باسم "Administrator". */
    private bool $adminMode = false;

    public function asAdmin(): static
    {
        $clone = clone $this;
        $clone->adminMode = true;

        return $clone;
    }

    /** @throws \RuntimeException actor مش هوست ولا co-host. */
    private function requireManager(Meeting $meeting, int $actorUserId): void
    {
        if ($this->adminMode) {
            return;
        }
        if (!$this->policy->canManage($meeting, $actorUserId, $this->meetings)) {
            throw new \RuntimeException('Only the host or co-host can perform this action.');
        }
    }

    /** @throws \RuntimeException actor مش الهوست الأساسي. */
    private function requirePrimaryHost(Meeting $meeting, int $actorUserId): void
    {
        if ($this->adminMode) {
            return;
        }
        if (!$this->policy->isHost($meeting, $actorUserId)) {
            throw new \RuntimeException('Only the host can perform this action.');
        }
    }

    /** @return array{key:string, display_name:string} هوية الـ actor (الهوست/co-host) نفسه لغرض الأحداث/رسائل النظام. */
    private function actorIdentity(Meeting $meeting, int $userId): array
    {
        if ($this->adminMode) {
            return ['key' => 'admin:' . $userId, 'display_name' => 'Administrator'];
        }

        $participant = $this->meetings->findParticipant($meeting->id, $userId);

        return [
            'key'          => 'user:' . $userId,
            'display_name' => $participant?->user->full_name ?? ('User #' . $userId),
        ];
    }

    /** الهدف لازم يكون مستخدم مسجّل (مشارك حقيقي في meeting_participants) — مش ضيف. @throws \RuntimeException الهدف ضيف. */
    private function resolveRegisteredTarget(Meeting $meeting, string $targetKey, string $actionForMessage): array
    {
        $target = $this->signaling->resolveTargetActor($meeting, $targetKey);
        if ($target['type'] !== 'participant') {
            throw new \RuntimeException('Guests cannot be ' . $actionForMessage . '.');
        }

        return $target;
    }

    // -----------------------------------------------------------------
    // بند 5 — "Lock meeting"
    // -----------------------------------------------------------------

    public function setLock(Meeting $meeting, int $actorUserId, bool $locked): bool
    {
        $this->requireManager($meeting, $actorUserId);

        $meeting->locked = $locked;
        $meeting->save();

        event(new MeetingLockChanged($meeting->uuid, $locked));

        $actor = $this->actorIdentity($meeting, $actorUserId);
        $this->chat?->postSystemMessage(
            $meeting,
            $actor['display_name'] . ($locked ? ' locked the meeting' : ' unlocked the meeting')
        );

        return $locked;
    }

    // -----------------------------------------------------------------
    // "Disable meeting link" — يقفل اللينك/الكود لحد معين أو لحد ما الهوست يفعّله تاني
    // -----------------------------------------------------------------

    /**
     * @param int|null $minutes لو disabled=true: عدد الدقايق اللي اللينك يفضل فيها متعطّل (بعدها يرجع لوحده).
     * @param \Carbon\Carbon|null $until أو وقت محدد يرجع فيه (بياخد الأولوية على $minutes). الاتنين null = لحد ما الهوست يفعّله.
     * @return array{link_disabled:bool, link_disabled_until:?string}
     */
    public function setLinkDisabled(Meeting $meeting, int $actorUserId, bool $disabled, ?int $minutes = null, $until = null): array
    {
        $this->requireManager($meeting, $actorUserId);

        $meeting->link_disabled = $disabled;
        if (!$disabled) {
            $meeting->link_disabled_until = null;
        } elseif ($until !== null) {
            $meeting->link_disabled_until = $until->copy()->setTimezone(config('app.timezone'));
        } else {
            $meeting->link_disabled_until = ($minutes !== null && $minutes > 0) ? now()->addMinutes($minutes) : null;
        }
        $meeting->save();

        $until = $meeting->link_disabled_until?->toIso8601String();
        event(new MeetingLinkChanged($meeting->uuid, $disabled, $until));

        return ['link_disabled' => $disabled, 'link_disabled_until' => $until];
    }

    // -----------------------------------------------------------------
    // "Remove everyone" — إخراج كل الحاضرين (الهوست بيفضل) من غير ما الاجتماع يتنهي
    // -----------------------------------------------------------------

    /**
     * بيشيل كل المشاركين والضيوف الحاليين. الهوست مابيتشالش أبدًا؛ الـ co-hosts بيتشالوا بس لو اللي نفّذ هو الهوست الأساسي (نفس قاعدة remove()).
     * مفيش حاجة بتمنعهم يدخلوا تاني بنفس اللينك — لو عايز كده عطّل اللينك (setLinkDisabled).
     *
     * @return int عدد اللي اتشالوا
     */
    public function removeAll(Meeting $meeting, int $actorUserId): int
    {
        $this->requireManager($meeting, $actorUserId);
        $actor = $this->actorIdentity($meeting, $actorUserId);
        $canRemoveModerators = $this->adminMode || $this->policy->isHost($meeting, $actorUserId);
        $now = now();
        $count = 0;

        $participants = MeetingParticipant::with('user')
            ->where('meeting_id', $meeting->id)
            ->where('status', 'joined')
            ->where('user_id', '!=', (int) $meeting->host_user_id)
            ->get();

        foreach ($participants as $p) {
            if ($p->role === 'host' || (int) $p->user_id === $actorUserId) {
                continue;
            }
            if ($p->role === 'co_host' && !$canRemoveModerators) {
                continue;
            }

            $p->status = 'removed';
            $p->left_at = $now;
            $p->connection_state = 'disconnected';
            $p->hand_raised = false;
            $p->screen_sharing = false;
            $p->removed_by_user_id = $actorUserId;
            $p->removed_at = $now;
            $p->save();

            event(new ParticipantRemovedFromMeeting(
                $meeting->uuid, 'user:' . $p->user_id, $p->user->full_name ?? ('User #' . $p->user_id), $actor['key'], $actor['display_name']
            ));
            $count++;
        }

        // ضيوف (وطلبات دخول مستنية): admitted بيتطرد فورًا، pending بيترفض بصمت.
        $requests = MeetingJoinRequest::where('meeting_id', $meeting->id)->whereIn('status', ['admitted', 'pending'])->get();
        foreach ($requests as $r) {
            $wasAdmitted = $r->status === 'admitted';
            $r->status = 'rejected';
            $r->left_at = $now;
            $r->connection_state = 'disconnected';
            $r->hand_raised = false;
            $r->screen_sharing = false;
            $r->removed_by_user_id = $actorUserId;
            $r->removed_at = $now;
            $r->save();

            // مستخدم مسجّل admitted عنده صف participant فوق واتشال هناك بالفعل — الحدث بتاعه اتبعت.
            if ($wasAdmitted && $r->user_id === null) {
                event(new ParticipantRemovedFromMeeting(
                    $meeting->uuid, 'guest:' . $r->id, (string) $r->guest_name, $actor['key'], $actor['display_name']
                ));
                $count++;
            }
        }

        return $count;
    }

    // -----------------------------------------------------------------
    // بند 5/10 — "Mute participant" / "Disable participant camera"
    // -----------------------------------------------------------------

    /** @return array{mic_enabled:bool} */
    public function mute(Meeting $meeting, int $actorUserId, string $targetKey): array
    {
        $this->requireManager($meeting, $actorUserId);
        $target = $this->signaling->resolveTargetActor($meeting, $targetKey);

        /** @var MeetingParticipant|\App\Models\MeetingJoinRequest $model */
        $model = $target['model'];
        $model->mic_enabled = false;
        $model->save();

        $actor = $this->actorIdentity($meeting, $actorUserId);

        event(new ParticipantMediaStateChanged(
            $meeting->uuid,
            $targetKey,
            $target['display_name'],
            false,
            (bool) $model->camera_enabled,
            (bool) $model->screen_sharing
        ));
        event(new ParticipantMutedByHost($meeting->uuid, $targetKey, $actor['key'], $actor['display_name']));

        return ['mic_enabled' => false];
    }

    /** @return array{camera_enabled:bool} */
    public function disableCamera(Meeting $meeting, int $actorUserId, string $targetKey): array
    {
        $this->requireManager($meeting, $actorUserId);
        $target = $this->signaling->resolveTargetActor($meeting, $targetKey);

        /** @var MeetingParticipant|\App\Models\MeetingJoinRequest $model */
        $model = $target['model'];
        $model->camera_enabled = false;
        $model->save();

        $actor = $this->actorIdentity($meeting, $actorUserId);

        event(new ParticipantMediaStateChanged(
            $meeting->uuid,
            $targetKey,
            $target['display_name'],
            (bool) $model->mic_enabled,
            false,
            (bool) $model->screen_sharing
        ));
        event(new ParticipantCameraDisabledByHost($meeting->uuid, $targetKey, $actor['key'], $actor['display_name']));

        return ['camera_enabled' => false];
    }

    // -----------------------------------------------------------------
    // Chat moderation + "mute everyone"
    // -----------------------------------------------------------------

    /**
     * Live chat policy. Any of: chat_enabled (bool), chat_history ('keep'|'hide' — what people who join LATER can read),
     * capture_alerts (bool — screenshot / screen-recording warnings for everyone in the room).
     *
     * @param array{chat_enabled?:bool, chat_history?:string, capture_alerts?:bool} $changes
     * @return array{chat_enabled:bool, chat_history:string, muted_keys:array<int,string>}
     */
    public function setChatSettings(Meeting $meeting, int $actorUserId, array $changes): array
    {
        $this->requireManager($meeting, $actorUserId);
        $actor = $this->actorIdentity($meeting, $actorUserId);

        $settings = $meeting->settings ?? [];
        $notes = [];

        if (array_key_exists('chat_enabled', $changes) && $changes['chat_enabled'] !== null) {
            $on = (bool) $changes['chat_enabled'];
            if ($on !== (bool) ($settings['allow_chat'] ?? true)) {
                $notes[] = $on ? 'turned the chat on' : 'turned the chat off';
            }
            $settings['allow_chat'] = $on;
        }
        if (array_key_exists('chat_history', $changes) && $changes['chat_history'] !== null) {
            if (!in_array($changes['chat_history'], ['keep', 'hide'], true)) {
                throw new \RuntimeException('Chat history must be "keep" or "hide".');
            }
            if ($changes['chat_history'] !== ($settings['chat_history'] ?? 'keep')) {
                $notes[] = $changes['chat_history'] === 'hide'
                    ? 'hid earlier chat from people who join from now on'
                    : 'let people who join from now on read earlier chat';
            }
            $settings['chat_history'] = $changes['chat_history'];
        }

        if (array_key_exists('capture_alerts', $changes) && $changes['capture_alerts'] !== null) {
            $on = filter_var($changes['capture_alerts'], FILTER_VALIDATE_BOOLEAN);
            if ($on !== (bool) ($settings['capture_alerts'] ?? true)) {
                $notes[] = $on ? 'turned screenshot alerts on' : 'turned screenshot alerts off';
            }
            $settings['capture_alerts'] = $on;
        }

        $meeting->settings = $settings;
        $meeting->save();

        $state = $this->chat ? $this->chat->chatSettings($meeting) : [
            'chat_enabled' => (bool) ($settings['allow_chat'] ?? true),
            'chat_history' => $settings['chat_history'] ?? 'keep',
            'muted_keys'   => (array) ($settings['chat_muted_keys'] ?? []),
            'capture_alerts' => (bool) ($settings['capture_alerts'] ?? true),
        ];
        event(new ChatSettingsChanged($meeting->uuid, $state));

        foreach ($notes as $note) {
            $this->chat?->postSystemMessage($meeting, $actor['display_name'] . ' ' . $note);
        }

        return $state;
    }

    /**
     * Silence (or un-silence) one person in the chat. They stay in the meeting and keep reading; they just can't post.
     *
     * @throws \RuntimeException target is a host/co-host, or isn't in the meeting
     */
    public function setChatMuted(Meeting $meeting, int $actorUserId, string $targetKey, bool $muted): array
    {
        $this->requireManager($meeting, $actorUserId);
        $target = $this->signaling->resolveTargetActor($meeting, $targetKey);

        if ($target['type'] === 'participant'
            && $this->policy->canManage($meeting, (int) $target['model']->user_id, $this->meetings)) {
            throw new \RuntimeException('You cannot restrict the host or a co-host.');
        }

        $settings = $meeting->settings ?? [];
        $keys = array_values(array_filter((array) ($settings['chat_muted_keys'] ?? []), 'is_string'));
        $keys = $muted ? array_values(array_unique(array_merge($keys, [$targetKey]))) : array_values(array_diff($keys, [$targetKey]));
        $settings['chat_muted_keys'] = $keys;
        $meeting->settings = $settings;
        $meeting->save();

        $state = $this->chat ? $this->chat->chatSettings($meeting) : [
            'chat_enabled' => (bool) ($settings['allow_chat'] ?? true),
            'chat_history' => $settings['chat_history'] ?? 'keep',
            'muted_keys'   => $keys,
        ];
        event(new ChatSettingsChanged($meeting->uuid, $state));

        return $state;
    }

    /** Wipe the public chat for everybody. */
    public function clearChat(Meeting $meeting, int $actorUserId): int
    {
        $this->requireManager($meeting, $actorUserId);
        $actor = $this->actorIdentity($meeting, $actorUserId);

        if (!$this->chat) {
            throw new \RuntimeException('Chat is not available.');
        }
        $count = $this->chat->clearPublic($meeting, $actor['display_name']);
        $this->chat->postSystemMessage($meeting, $actor['display_name'] . ' cleared the chat');

        return $count;
    }

    /** Mute every participant except the host/co-hosts. Each client then switches its own microphone off. */
    public function muteAll(Meeting $meeting, int $actorUserId): int
    {
        $this->requireManager($meeting, $actorUserId);
        $actor = $this->actorIdentity($meeting, $actorUserId);

        $count = \App\Models\MeetingParticipant::where('meeting_id', $meeting->id)
            ->where('status', 'joined')
            ->where('role', '!=', 'co_host')
            ->where('user_id', '!=', (int) $meeting->host_user_id)
            ->update(['mic_enabled' => false]);
        $count += \App\Models\MeetingJoinRequest::where('meeting_id', $meeting->id)
            ->where('status', 'admitted')
            ->update(['mic_enabled' => false]);

        event(new MeetingMuteAll($meeting->uuid, $actor['key'], $actor['display_name']));

        return $count;
    }

    // -----------------------------------------------------------------
    // بند 5/10 — "Remove participant"
    // -----------------------------------------------------------------

    /**
     * @throws \RuntimeException actor مش هوست/co-host، أو الهدف هو
     *         الهوست نفسه (استخدم transferHost() أو end() بدلًا)، أو
     *         الهدف co-host وactor مش الهوست الأساسي.
     */
    public function remove(Meeting $meeting, int $actorUserId, string $targetKey): void
    {
        $this->requireManager($meeting, $actorUserId);
        $target = $this->signaling->resolveTargetActor($meeting, $targetKey);

        if ($target['role'] === 'host') {
            throw new \RuntimeException('The host cannot be removed from the meeting.');
        }
        if ($target['role'] === 'co_host' && !$this->adminMode && !$this->policy->isHost($meeting, $actorUserId)) {
            throw new \RuntimeException('Only the host can remove a moderator.');
        }

        /** @var MeetingParticipant|\App\Models\MeetingJoinRequest $model */
        $model = $target['model'];
        $now = now();

        // راجع docblock migration 2026_08_31_070000 ليه الضيف بياخد
        // 'rejected' هنا بدل قيمة enum جديدة، والمشارك المسجّل بياخد
        // 'removed' الموجودة أصلًا من Round 1.
        $model->status = $model instanceof MeetingParticipant ? 'removed' : 'rejected';
        $model->left_at = $now;
        $model->connection_state = 'disconnected';
        $model->hand_raised = false;
        $model->screen_sharing = false;
        $model->removed_by_user_id = $actorUserId;
        $model->removed_at = $now;
        $model->save();

        $actor = $this->actorIdentity($meeting, $actorUserId);

        event(new ParticipantRemovedFromMeeting($meeting->uuid, $targetKey, $target['display_name'], $actor['key'], $actor['display_name']));

        $this->chat?->postSystemMessage($meeting, $target['display_name'] . ' was removed from the meeting');
    }

    // -----------------------------------------------------------------
    // بند 5/10 — "Promote moderator" / "Remove moderator" (Demote)
    // -----------------------------------------------------------------

    /** @throws \RuntimeException actor مش الهوست الأساسي، الهدف ضيف، أو الهدف هوست بالفعل. */
    public function promote(Meeting $meeting, int $actorUserId, string $targetKey): void
    {
        $this->requirePrimaryHost($meeting, $actorUserId);
        $target = $this->resolveRegisteredTarget($meeting, $targetKey, 'promoted to moderator');

        if ($target['role'] === 'host') {
            throw new \RuntimeException('This participant is already the host.');
        }
        if ($target['role'] === 'co_host') {
            throw new \RuntimeException('This participant is already a moderator.');
        }

        /** @var MeetingParticipant $model */
        $model = $target['model'];
        $model->role = 'co_host';
        $model->save();

        event(new ParticipantRoleChanged($meeting->uuid, $targetKey, $target['display_name'], 'co_host', 'user:' . $actorUserId));
        $this->chat?->postSystemMessage($meeting, $target['display_name'] . ' was promoted to moderator');
    }

    /** @throws \RuntimeException actor مش الهوست الأساسي، الهدف ضيف، أو الهدف مش co-host أصلًا. */
    public function demote(Meeting $meeting, int $actorUserId, string $targetKey): void
    {
        $this->requirePrimaryHost($meeting, $actorUserId);
        $target = $this->resolveRegisteredTarget($meeting, $targetKey, 'demoted');

        if ($target['role'] !== 'co_host') {
            throw new \RuntimeException('This participant is not currently a moderator.');
        }

        /** @var MeetingParticipant $model */
        $model = $target['model'];
        $model->role = 'participant';
        $model->save();

        event(new ParticipantRoleChanged($meeting->uuid, $targetKey, $target['display_name'], 'participant', 'user:' . $actorUserId));
        $this->chat?->postSystemMessage($meeting, $target['display_name'] . ' is no longer a moderator');
    }

    // -----------------------------------------------------------------
    // بند 5 — "Make participant host"
    // -----------------------------------------------------------------

    /**
     * الهوست القديم بيتحوّل لـ co_host تلقائيًا (مش بيرجع participant
     * عادي) — نفس سلوك Zoom القياسي، عشان محدش يفضل الاجتماع من غير
     * حد قادر يديره لو الهوست الجديد قطع اتصاله فجأة.
     *
     * @throws \RuntimeException actor مش الهوست الأساسي، الهدف ضيف، أو الهدف هوست بالفعل.
     */
    public function transferHost(Meeting $meeting, int $actorUserId, string $targetKey): void
    {
        $this->requirePrimaryHost($meeting, $actorUserId);
        $target = $this->resolveRegisteredTarget($meeting, $targetKey, 'made host');

        if ($target['role'] === 'host') {
            throw new \RuntimeException('This participant is already the host.');
        }

        /** @var MeetingParticipant $newHostParticipant */
        $newHostParticipant = $target['model'];
        $newHostParticipant->role = 'host';
        $newHostParticipant->save();

        $oldHostParticipant = $this->meetings->findParticipant($meeting->id, $this->adminMode ? (int) $meeting->host_user_id : $actorUserId);
        if ($oldHostParticipant) {
            $oldHostParticipant->role = 'co_host';
            $oldHostParticipant->save();
        }

        $meeting->host_user_id = $newHostParticipant->user_id;
        $meeting->save();

        event(new MeetingHostTransferred($meeting->uuid, $this->adminMode ? 'admin:' . $actorUserId : 'user:' . $actorUserId, $targetKey, $target['display_name']));
        $this->chat?->postSystemMessage($meeting, $target['display_name'] . ' is now the host');
    }
}
