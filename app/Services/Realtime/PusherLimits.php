<?php

namespace App\Services\Realtime;

/**
 * خطة Pusher الاحتياطي — بند 11: حدود Pusher Channels (دوال نقية: من غير cache/DB/config عشان تتختبر لوحدها).
 *
 * Reverb مابيفرضش الحدود دي، فحدث بيعدّي طبيعي على Reverb ممكن Pusher يرفضه (HTTP 400/413). الرفض ده
 * غلط في الرسالة نفسها مش عطل في المزوّد، فمايتحسبش في الـ health ولا في الـ circuit breaker (PublishBreaker).
 *
 * الحدود (الافتراضية لخطط Pusher Channels):
 *   - اسم القناة: لحد 164 حرف، وبس [A-Za-z0-9_\-=@,.;] — يعني ':' ممنوعة (Reverb بيقبلها).
 *   - اسم الـ event: لحد 200 حرف.
 *   - بيانات الـ event (data): لحد 10KB (10240 bytes).
 *   - trigger واحد: لحد 100 قناة.
 *   - presence: user_id لحد 128 حرف، و channel_data (user_id + user_info) لحد 1KB — Reverb مابيفرضهاش، فاسم مشارك طويل جداً
 *     كان هيخلّي الـ auth يفشل على Pusher بس (fitPresenceData بيقصّ الاسم).
 *   - client events (whisper): لازم تتفعّل من لوحة Pusher، ولو مقفولة المتصفح بياخد pusher:error 4301 (بيتلقطها الفرونت).
 *
 * الأرقام بتتبعت كمعاملات (من config('realtime.limits')) فمفيش ثوابت متخبية لو Pusher غيّر خطتك.
 */
final class PusherLimits
{
    public const MAX_CHANNEL_NAME = 164;
    public const MAX_EVENT_NAME = 200;
    public const MAX_DATA_BYTES = 10240;
    public const MAX_CHANNELS_PER_TRIGGER = 100;
    public const MAX_PRESENCE_BYTES = 1024;
    public const MAX_PRESENCE_USER_ID = 128;

    /** @return array{max_channel_name:int,max_event_name:int,max_data_bytes:int,max_channels:int} */
    public static function defaults(): array
    {
        return [
            'max_channel_name' => self::MAX_CHANNEL_NAME,
            'max_event_name'   => self::MAX_EVENT_NAME,
            'max_data_bytes'   => self::MAX_DATA_BYTES,
            'max_channels'     => self::MAX_CHANNELS_PER_TRIGGER,
        ];
    }

    /**
     * سبب رفض اسم قناة على Pusher، أو null لو سليم.
     *
     * @return string|null 'empty' | 'too_long' | 'invalid_chars'
     */
    public static function channelProblem(string $name, int $maxLen = self::MAX_CHANNEL_NAME): ?string
    {
        if ($name === '') {
            return 'empty';
        }
        if (strlen($name) > $maxLen) {
            return 'too_long';
        }
        if (!preg_match('/^[A-Za-z0-9_\-=@,.;]+$/D', $name)) {
            return 'invalid_chars'; // أشهرها ':' و' ' والحروف غير اللاتينية
        }

        return null;
    }

    /**
     * حجم data بالـ bytes زي ما Laravel/Pusher هيبعتها (JSON بدون مفتاح 'socket' الداخلي بتاع toOthers).
     * لو الـ payload مش قابل للتحويل لـ JSON بنرجع null (مش هنحكم عليه — المزوّد هو اللي هيرفضه).
     */
    public static function dataBytes(array $payload): ?int
    {
        unset($payload['socket']);
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json === false ? null : strlen($json);
    }

    /**
     * يضمن إن channel_data بتاع presence داخل حد Pusher (1KB) من غير ما نغيّر الهوية (user_id/id/role/is_guest).
     * لو كبير: بنقصّ user_info.name (وبعدين أي حقل نصي تاني) بالتدريج. user_id أطول من 128 مش بنعدّله (بيرجع كما هو والمزوّد يرفضه).
     * نقي: بياخد ويرجّع array.
     *
     * @param array<string,mixed> $channelData ['user_id'=>..., 'user_info'=>[...]]
     * @return array<string,mixed>
     */
    public static function fitPresenceData(array $channelData, int $maxBytes = self::MAX_PRESENCE_BYTES): array
    {
        $size = static fn (array $d): int => strlen((string) json_encode($d, JSON_UNESCAPED_SLASHES));
        if ($size($channelData) <= $maxBytes || !is_array($channelData['user_info'] ?? null)) {
            return $channelData;
        }

        $protected = ['id', 'role', 'is_guest'];
        // اسم المشارك أولاً (أكبر حقل عادةً)، وبعدين باقي الحقول النصية.
        $fields = array_values(array_unique(array_merge(['name'], array_diff(array_keys($channelData['user_info']), $protected))));

        foreach ($fields as $field) {
            $v = $channelData['user_info'][$field] ?? null;
            if (!is_string($v)) {
                continue;
            }
            while ($v !== '' && $size($channelData) > $maxBytes) {
                $v = mb_substr($v, 0, max(0, mb_strlen($v) - max(1, intdiv(mb_strlen($v), 4))));
                $channelData['user_info'][$field] = $v;
            }
            if ($size($channelData) <= $maxBytes) {
                break;
            }
        }

        return $channelData;
    }

    /**
     * فحص broadcast كامل قبل ما يروح لـ Pusher.
     *
     * - القنوات الغلط بتتشال (والباقي يتبعت): قناة واحدة بايظة ماتبوّظش الباقي.
     * - حجم data أو اسم event زيادة: الرسالة كلها ماتتبعتش (مفيش حاجة نقدر نعدّلها فيها) — skip = true.
     * - القنوات الصالحة بتتقسّم chunks بحد أقصى max_channels لكل trigger.
     *
     * @param string[] $channels أسماء القنوات بعد formatChannels (زي 'private-x' / 'presence-x').
     * @param array{max_channel_name?:int,max_event_name?:int,max_data_bytes?:int,max_channels?:int} $limits
     * @return array{skip:bool,reason:?string,bytes:?int,chunks:array<int,string[]>,rejected:array<string,string>}
     */
    public static function inspect(array $channels, string $event, array $payload, array $limits = []): array
    {
        $l = $limits + self::defaults();
        $rejected = [];
        $ok = [];

        foreach ($channels as $channel) {
            $name = (string) $channel;
            $problem = self::channelProblem($name, (int) $l['max_channel_name']);
            if ($problem !== null) {
                $rejected[$name] = $problem;
                continue;
            }
            $ok[$name] = $name; // dedupe
        }
        $ok = array_values($ok);

        $bytes = self::dataBytes($payload);

        $reason = null;
        if (strlen($event) > (int) $l['max_event_name']) {
            $reason = 'event_name_too_long';
        } elseif ($bytes !== null && $bytes > (int) $l['max_data_bytes']) {
            $reason = 'payload_too_large';
        } elseif ($ok === []) {
            $reason = $rejected !== [] ? 'no_valid_channels' : 'no_channels';
        }

        return [
            'skip'     => $reason !== null,
            'reason'   => $reason,
            'bytes'    => $bytes,
            'chunks'   => $reason === null ? array_chunk($ok, max(1, (int) $l['max_channels'])) : [],
            'rejected' => $rejected,
        ];
    }

    /**
     * هل الخطأ ده من النوع اللي سببه الرسالة نفسها (مش المزوّد)؟ يعني: مايتحسبش عطل ومايفيدش نعيد المحاولة.
     * بيمشي على سلسلة previous لأن Laravel بيلف استثناء Pusher في BroadcastException.
     */
    public static function isClientError(\Throwable $e): bool
    {
        for ($i = 0; $e !== null && $i < 5; $i++, $e = $e->getPrevious()) {
            $code = (int) $e->getCode();
            if ($code === 400 || $code === 413 || $code === 422) {
                return true;
            }
            $msg = strtolower($e->getMessage());
            if (str_contains($msg, 'payload too large')
                || str_contains($msg, 'content of this event exceeds')
                || str_contains($msg, 'exceeds the maximum')
                || str_contains($msg, 'invalid channel')
                || str_contains($msg, 'request entity too large')) {
                return true;
            }
        }

        return false;
    }
}
