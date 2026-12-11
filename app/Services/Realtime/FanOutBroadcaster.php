<?php

namespace App\Services\Realtime;

use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Support\Facades\Log;

/**
 * خطة Pusher الاحتياطي — بند 2: اتصال broadcasting اسمه 'realtime'.
 *
 * بيستقبل كل broadcast (من أي Event) ويبعته للمزوّد/المزوّدين النشطين حسب RealtimeManager:
 *  - مزوّد واحد: نفس السلوك القديم بالظبط (لو فشل الاستثناء بيطلع زي الأول).
 *  - both: بيبعت للاتنين. لو واحد فشل والتاني نجح → الرسالة وصلت، بنسجّل الفشل وبنكمّل.
 *    لو الاتنين فشلوا → بنرمي آخر استثناء (زي ما كان بيحصل لما Reverb يقع).
 *
 * بند 5: كل محاولة بتتسجّل (نجاح/فشل + latency) في HealthStore عن طريق RealtimeManager::recordPublish.
 * بند 8: قنوات الاجتماعات (meeting.<uuid>…) بتروح لمزوّد الغرفة (MeetingRealtimeRoom) مش للمزوّد العام، عشان الغرفة كلها
 *   تفضل على مزوّد واحد وتتحوّل بـ epoch. باقي القنوات زي ما هي.
 *
 * بند 11 — حماية الـ publish (لكل مزوّد، جوه نفس الـ broadcast):
 *   1) Circuit breaker (PublishBreaker): مزوّد دايرته مفتوحة بيفشل فوراً من غير ما ننتظر المهلة، وبعد التبريد بنجرّب محاولة واحدة.
 *   2) Retry: فشل مؤقت (شبكة/5xx/timeout) بيتعاد مرة (config realtime.publish.retries) بس لو المزوّد هو الوحيد في الإرسال.
 *      في both المزوّد التاني بيغطّي، وفي محاولة الـ probe مفيش retry (عشان ما نأخرش الريكويست).
 *   3) حدود Pusher (PusherLimits): قنوات اسمها غلط (زي ':') بتتشال، payload أكبر من الحد أو event name طويل بيتخطّى Pusher،
 *      والقنوات بتتقسّم لحد 100 في الـ trigger. الرفض ده غلط في الرسالة مش عطل في المزوّد: مايتسجّلش في الـ health ولا الـ breaker.
 *   لو مفيش مزوّد وصّل الرسالة بنرمي استثناء زي الأول (الـ callers عندهم try/catch أو الـ queue بتعيد المحاولة).
 *
 * الـ payload (بما فيه 'socket' الخاص بـ toOthers) بيتمرّر زي ما هو، وكل مزوّد بيتعامل معاه.
 * الـ auth القياسي بيتفوّض للمزوّد الأساسي (المشروع أصلاً بيوقّع القنوات يدوياً — بند 4).
 */
class FanOutBroadcaster extends Broadcaster
{
    private const OK = 'ok';
    private const FAILED = 'failed';     // عطل في المزوّد (بعد الـ retries)
    private const REJECTED = 'rejected'; // الرسالة نفسها مرفوضة (حدود Pusher / 400 / 413)
    private const CIRCUIT = 'circuit';   // الدايرة مفتوحة: اتفادينا المحاولة

    public function __construct(private BroadcastManager $manager)
    {
    }

    public function auth($request)
    {
        return $this->primaryConnection()->auth($request);
    }

    public function validAuthenticationResponse($request, $result)
    {
        return $this->primaryConnection()->validAuthenticationResponse($request, $result);
    }

    public function broadcast(array $channels, $event, array $payload = [])
    {
        $default = RealtimeManager::activeProviders();

        // القنوات اتقسّمت حسب المزوّدين اللي لازم تروح لهم: قناة اجتماع متثبّتة = مزوّد الغرفة، أي قناة تانية = المزوّد العام.
        $groups = [];
        foreach ($channels as $channel) {
            $providers = MeetingRealtimeRoom::providersForChannel((string) $channel) ?? $default;
            if ($providers === []) {
                continue;
            }
            $id = implode('|', $providers);
            $groups[$id]['providers'] = $providers;
            $groups[$id]['channels'][] = $channel;
        }
        if ($groups === []) {
            return;
        }

        $lastError = null;
        $failedGroup = false;

        foreach ($groups as $group) {
            $delivered = 0;
            $retry = count($group['providers']) === 1;

            foreach ($group['providers'] as $provider) {
                $r = $this->publish($provider, $group['channels'], (string) $event, $payload, $retry);
                if ($r['status'] === self::OK) {
                    $delivered++;
                } elseif ($r['error'] !== null) {
                    $lastError = $r['error'];
                }
            }
            if ($delivered === 0) {
                $failedGroup = true;
            }
        }

        // مجموعة قنوات ماوصلتش لأي مزوّد: نرمي آخر استثناء (زي ما كان بيحصل لما Reverb يقع).
        if ($failedGroup && $lastError !== null) {
            throw $lastError;
        }
    }

    /**
     * إرسال لمزوّد واحد بالحماية الكاملة (بند 11). ما بيرميش استثناء: بيرجّع حالة + آخر خطأ والـ broadcast() هو اللي يقرر.
     *
     * @param array<int,mixed> $channels
     * @return array{status:string,error:?\Throwable}
     */
    private function publish(string $provider, array $channels, string $event, array $payload, bool $allowRetry): array
    {
        $gate = PublishBreaker::attempt($provider);
        if ($gate === PublishBreaker::SKIP) {
            return ['status' => self::CIRCUIT, 'error' => new BroadcastException('Realtime provider circuit is open: ' . $provider)];
        }

        $chunks = [$channels];
        if ($provider === RealtimeManager::PUSHER) {
            $plan = $this->planForPusher($channels, $event, $payload);
            if ($plan['skip']) {
                return ['status' => self::REJECTED, 'error' => new BroadcastException('Pusher limits: ' . $plan['reason'])];
            }
            $chunks = $plan['chunks'];
        }

        // الـ retries وفاصلها من اللوحة (RealtimeSettings، بند 10) والـ ENV هو الافتراضي.
        $retries = RealtimeSettings::int('publish.retries', (int) config('realtime.publish.retries', 1));
        $attempts = 1 + (($allowRetry && $gate === PublishBreaker::GO) ? max(0, min(3, $retries)) : 0);
        $delayMs = max(0, min(1000, RealtimeSettings::int('publish.retry_delay_ms', (int) config('realtime.publish.retry_delay_ms', 150))));

        $failed = null;
        $clientError = false;
        foreach ($chunks as $chunk) {
            $err = $this->sendChunk($provider, $chunk, $event, $payload, $attempts, $delayMs, $clientError);
            if ($err !== null) {
                $failed = $err; // باقي الـ chunks لسه بتتجرّب: خسارة chunk مش لازم تضيّع الباقي
            }
        }

        if ($failed === null) {
            PublishBreaker::record($provider, true);

            return ['status' => self::OK, 'error' => null];
        }

        PublishBreaker::record($provider, false, $clientError);

        return ['status' => $clientError ? self::REJECTED : self::FAILED, 'error' => $failed];
    }

    /**
     * trigger واحد مع إعادة المحاولة للأخطاء المؤقتة. بيرجّع null لو نجح، أو آخر خطأ.
     * $clientError بيتحوّل true لو الرفض بسبب الرسالة نفسها (مايتسجّلش في الـ health ومايتعادش).
     *
     * @param array<int,mixed> $channels
     */
    private function sendChunk(string $provider, array $channels, string $event, array $payload, int $attempts, int $delayMs, bool &$clientError): ?\Throwable
    {
        $error = null;
        for ($i = 1; $i <= $attempts; $i++) {
            $t0 = hrtime(true);
            try {
                $this->manager->connection($provider)->broadcast($channels, $event, $payload);
                RealtimeManager::recordPublish($provider, true, null, self::elapsedMs($t0));

                return null;
            } catch (\Throwable $e) {
                $error = $e;
                if (PusherLimits::isClientError($e)) {
                    // الرسالة نفسها مرفوضة: مش عطل في المزوّد، ومفيش فايدة من إعادتها.
                    $clientError = true;
                    Log::warning('realtime ' . $provider . ' rejected the message (' . $event . '): ' . HealthStore::sanitize($e->getMessage()));

                    return $e;
                }
                RealtimeManager::recordPublish($provider, false, $e->getMessage(), self::elapsedMs($t0));
                if ($i < $attempts && $delayMs > 0) {
                    usleep($delayMs * 1000);
                }
            }
        }

        return $error;
    }

    /**
     * فحص حدود Pusher (PusherLimits) قبل الإرسال، ورجوع القنوات الصالحة كـ chunks من الكائنات الأصلية.
     *
     * @param array<int,mixed> $channels
     * @return array{skip:bool,reason:?string,chunks:array<int,array<int,mixed>>}
     */
    private function planForPusher(array $channels, string $event, array $payload): array
    {
        $byName = [];
        foreach ($channels as $channel) {
            $byName[(string) $channel] ??= $channel;
        }

        $check = PusherLimits::inspect(array_keys($byName), $event, $payload, (array) config('realtime.limits.pusher', []));

        if ($check['rejected'] !== []) {
            Log::warning('realtime pusher: channels skipped (' . $event . ')', ['channels' => $check['rejected']]);
        }
        if ($check['skip']) {
            Log::warning('realtime pusher: event skipped (' . $event . '): ' . $check['reason'], ['bytes' => $check['bytes']]);

            return ['skip' => true, 'reason' => (string) $check['reason'], 'chunks' => []];
        }

        $chunks = [];
        foreach ($check['chunks'] as $names) {
            $chunks[] = array_map(static fn (string $n) => $byName[$n], $names);
        }

        return ['skip' => false, 'reason' => null, 'chunks' => $chunks];
    }

    /** الزمن بالمللي ثانية من hrtime($t0). */
    private static function elapsedMs(int $t0): int
    {
        return (int) round((hrtime(true) - $t0) / 1_000_000);
    }

    private function primaryConnection()
    {
        $providers = RealtimeManager::activeProviders();

        return $this->manager->connection($providers[0] ?? RealtimeManager::REVERB);
    }
}
