<?php

namespace App\Services\Realtime;

use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;

/**
 * خطة Pusher الاحتياطي — بند 2: اتصال broadcasting اسمه 'realtime'.
 *
 * بيستقبل كل broadcast (من أي Event) ويبعته للمزوّد/المزوّدين النشطين حسب RealtimeManager:
 *  - مزوّد واحد: نفس السلوك القديم بالظبط (لو فشل الاستثناء بيطلع زي الأول).
 *  - both: بيبعت للاتنين. لو واحد فشل والتاني نجح → الرسالة وصلت، بنسجّل الفشل وبنكمّل.
 *    لو الاتنين فشلوا → بنرمي آخر استثناء (زي ما كان بيحصل لما Reverb يقع).
 *
 * بند 5: كل محاولة بتتسجّل (نجاح/فشل + latency) في HealthStore عن طريق RealtimeManager::recordPublish.
 *
 * الـ payload (بما فيه 'socket' الخاص بـ toOthers) بيتمرّر زي ما هو، وكل مزوّد بيتعامل معاه.
 * الـ auth القياسي بيتفوّض للمزوّد الأساسي (المشروع أصلاً بيوقّع القنوات يدوياً — بند 4).
 */
class FanOutBroadcaster extends Broadcaster
{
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
        $providers = RealtimeManager::activeProviders();
        if ($providers === []) {
            return;
        }

        $lastError = null;
        $delivered = 0;

        foreach ($providers as $provider) {
            $t0 = hrtime(true);
            try {
                $this->manager->connection($provider)->broadcast($channels, $event, $payload);
                RealtimeManager::recordPublish($provider, true, null, self::elapsedMs($t0));
                $delivered++;
            } catch (\Throwable $e) {
                $lastError = $e;
                RealtimeManager::recordPublish($provider, false, $e->getMessage(), self::elapsedMs($t0));
            }
        }

        if ($delivered === 0 && $lastError !== null) {
            throw $lastError;
        }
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
