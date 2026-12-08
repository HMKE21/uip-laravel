<?php

namespace App\Jobs;

use App\Services\UIPullJobService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * UIPull — تحميل ملف واحد في الخلفية (yt-dlp ممكن ياخد دقايق).
 * بيشتغل في `php artisan queue:work` (نفس الـ worker بتاع AI Insights).
 *
 * $timeout لازم يبقى أكبر من UIPULL_DOWNLOAD_TIMEOUT (700) بهامش للحفظ في جهازي، وأقل من DB_QUEUE_RETRY_AFTER (780)،
 * وإلا الـ job هيتسلّم لـ worker تاني ويتحمّل مرتين. وكمان الـ worker لازم يشتغل بـ --timeout=780 أو أكتر.
 */
class UIPullDownloadJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 760;
    public int $tries = 1;
    public bool $failOnTimeout = true;

    public function __construct(public int $jobId)
    {
    }

    public function handle(UIPullJobService $service): void
    {
        @set_time_limit(0);
        @ignore_user_abort(true);
        $service->run($this->jobId);
    }

    /** الـ worker اتقتل (timeout / restart) أو الـ job عدّى المحاولات. */
    public function failed(\Throwable $e): void
    {
        try {
            app(UIPullJobService::class)->failedHard($this->jobId, $e->getMessage());
        } catch (\Throwable) {
        }
    }
}
