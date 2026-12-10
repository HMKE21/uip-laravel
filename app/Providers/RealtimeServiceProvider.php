<?php

namespace App\Providers;

use App\Services\Realtime\FanOutBroadcaster;
use App\Services\Realtime\RealtimeManager;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\ServiceProvider;

/**
 * خطة Pusher الاحتياطي — بند 2.
 *
 * 1) بيسجّل driver 'realtime' (FanOutBroadcaster).
 * 2) لو BROADCAST_CONNECTION هو reverb أو pusher (الحالات الحقيقية)، بنحوّل الـ default لـ 'realtime'
 *    عشان كل Event بيتبعت من غير ما نعدّل ولا واحد فيهم. لو log/null (تطوير/اختبارات) مفيش أي تغيير.
 *    بنحوّل وقت الـ boot (مش في ملف الـ config) عشان قراءة config('broadcasting.default') في أي مكان
 *    تفضل ثابتة، و`config:cache` ما يكسرش حاجة.
 */
class RealtimeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->make(BroadcastManager::class)->extend(
            RealtimeManager::CONNECTION,
            fn ($app, array $config) => new FanOutBroadcaster($app->make(BroadcastManager::class))
        );

        if (in_array((string) config('broadcasting.default'), RealtimeManager::PROVIDERS, true)) {
            config(['broadcasting.default' => RealtimeManager::CONNECTION]);
        }
    }
}
