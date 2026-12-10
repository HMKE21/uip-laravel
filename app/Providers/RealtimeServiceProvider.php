<?php

namespace App\Providers;

use App\Services\Realtime\FanOutBroadcaster;
use App\Services\Realtime\HealthStore;
use App\Services\Realtime\RealtimeManager;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * خطة Pusher الاحتياطي — بند 2.
 *
 * 1) بيسجّل driver 'realtime' (FanOutBroadcaster).
 * 2) لو BROADCAST_CONNECTION هو reverb أو pusher (الحالات الحقيقية)، بنحوّل الـ default لـ 'realtime'
 *    عشان كل Event بيتبعت من غير ما نعدّل ولا واحد فيهم. لو log/null (تطوير/اختبارات) مفيش أي تغيير.
 *    بنحوّل وقت الـ boot (مش في ملف الـ config) عشان قراءة config('broadcasting.default') في أي مكان
 *    تفضل ثابتة، و`config:cache` ما يكسرش حاجة.
 * 3) بند 5: قياسات الصحة بتتجمّع في الذاكرة وقت البث، وبتتكتب في قاعدة المنصة الأم هنا:
 *    بعد ما الرد يتبعت (terminating)، وبعد كل job في الـ queue worker، وبعد كل أمر artisan.
 *    فالبث نفسه ما يبطأش ومفيش كتابة جوه transaction.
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

        // بند 5 — تفريغ قياسات الصحة. HealthStore::flush() ما بترميش استثناء أبداً.
        $this->app->terminating(static fn () => HealthStore::flush());
        $flush = static fn () => HealthStore::flush();
        Event::listen(JobProcessed::class, $flush);
        Event::listen(JobFailed::class, $flush);
        Event::listen(JobExceptionOccurred::class, $flush);
        Event::listen(CommandFinished::class, $flush);
    }
}
