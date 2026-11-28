<?php

namespace App\Events\Meetings;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

/**
 * Host control: the join link was disabled / re-enabled. Only used to keep every moderator's panel in sync.
 * People already inside the room are not affected by it.
 */
class MeetingLinkChanged implements ShouldBroadcastNow
{
    use InteractsWithSockets, SerializesModels;

    public function __construct(
        public string $meetingUuid,
        public bool $linkDisabled,
        public ?string $disabledUntil
    ) {
    }

    /** @return array<int,Channel> */
    public function broadcastOn(): array
    {
        return [new PresenceChannel('meeting.' . $this->meetingUuid)];
    }

    public function broadcastAs(): string
    {
        return 'meeting.link_changed';
    }

    /** @return array<string,mixed> */
    public function broadcastWith(): array
    {
        return ['link_disabled' => $this->linkDisabled, 'link_disabled_until' => $this->disabledUntil];
    }
}
