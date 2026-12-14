<?php

namespace App\Events\Meetings;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

/**
 * دفعة أحداث ماوس/كيبورد من المتحكم لصاحب الشاشة. السيرفر بس هو اللي بيبثها بعد ما يتأكد إن المرسل هو المتحكم المصرّح له حاليًا، فمفيش مشارك يقدر ينتحل صفة المتحكم.
 *
 * بتتبعت على قناة الإنبوكس الشخصية لصاحب الشاشة بس (مش على قناة الاجتماع كلها): قبل كده كل حركة ماوس (حوالي 20 دفعة في الثانية)
 * كانت بتتوزّع على كل المشاركين وبتعمل حمل على كل المتصفحات، وده سبب إن الاجتماع كله كان بيهنّج أول ما حد يتحكم.
 */
class RemoteControlInput implements ShouldBroadcastNow
{
    use InteractsWithSockets, SerializesModels;

    public function __construct(
        public string $meetingUuid,
        public string $controllerKey,
        public string $targetKey,
        public array $events
    ) {
    }

    /** نفس تسمية MeetingSignalingService::personalChannelName() / channelSafeKey() (':' -> '-'). */
    private function targetChannel(): string
    {
        return 'meeting.' . $this->meetingUuid . '.inbox.' . str_replace(':', '-', $this->targetKey);
    }

    /** @return array<int,Channel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel($this->targetChannel())];
    }

    public function broadcastAs(): string
    {
        return 'remote_control.input';
    }

    /** @return array<string,mixed> */
    public function broadcastWith(): array
    {
        return [
            'controller_key' => $this->controllerKey,
            'target_key' => $this->targetKey,
            'events' => $this->events,
        ];
    }
}
