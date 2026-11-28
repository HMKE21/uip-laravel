<?php

namespace App\Jobs;

use App\Services\AIInsightsService;
use App\Services\AuditLogService;
use App\Support\AiInsightsCancelled;
use App\Support\AiInsightsRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * توليد تقرير AI Insights في الخلفية (نداءين لموديل بطيء = ممكن دقايق).
 * كان بيتشغّل بـ dispatch(closure)->afterResponse() جوه عملية الويب، وده بيتقتل (proxy / FPM / redeploy) من غير ما يسجّل أي حاجة.
 * دلوقتي بيشتغل في `php artisan queue:work` (لازم يكون شغّال — شوف AI-INSIGHTS-QUEUE-README.md).
 *
 * النتيجة (completed / failed) بتتسجل دايمًا في ai_insight_reports بواسطة AIInsightsService::generate()،
 * والحالة الجارية (queued/running) في App\Support\AiInsightsRun.
 */
class GenerateAiInsightsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** لازم يبقى أقل من retry_after بتاع الـ queue connection (config/queue.php) وإلا الـ job هيتسلّم لـ worker تاني ويتولّد مرتين. */
    public int $timeout = 720;
    public int $tries = 1;
    public bool $failOnTimeout = true;

    public function __construct(public int $userId, public string $locale = 'en', public string $runId = '')
    {
    }

    public function handle(AIInsightsService $insights, AuditLogService $audit): void
    {
        @set_time_limit(0);
        @ignore_user_abort(true);

        // اتلغت وهي لسه في الطابور؟ مانعملش حاجة.
        if (!AiInsightsRun::isCurrent($this->runId)) {
            return;
        }
        AiInsightsRun::markRunning();
        // الـ worker مالوش request: لغة التقرير لازم تتبعت صراحةً (AIInsightsService::generate بيقراها من app()->getLocale()).
        app()->setLocale($this->locale === 'ar' ? 'ar' : 'en');

        try {
            $report = $insights->generate($this->userId, fn () => AiInsightsRun::isCurrent($this->runId));
            $audit->record($this->userId, 'ai_insights.generate', 'ai_insight_report', $report->id, null, ['status' => 'completed']);
        } catch (AiInsightsCancelled) {
            $audit->record($this->userId, 'ai_insights.generate_cancelled', 'ai_insight_report', null, null, null);
        } catch (\Throwable $e) {
            // generate() سجّل صف 'failed' بنفسه — مانرميش تاني عشان مايتسجلش مرتين ولا يتعاد.
            $audit->record($this->userId, 'ai_insights.generate_failed', 'ai_insight_report', null, null, ['error' => $e->getMessage()]);
        } finally {
            AiInsightsRun::clearIf($this->runId);
        }
    }

    /** بيتنادى بس لو الـ worker اتقتل (timeout) أو الـ job عدّى المحاولات — يعني generate() ماسجّلش فشل. */
    public function failed(\Throwable $e): void
    {
        if (AiInsightsRun::isCurrent($this->runId)) { // لو اتلغت مانسجّلش فشل
            $message = $e->getMessage();
            if ($e instanceof \Illuminate\Queue\MaxAttemptsExceededException) {
                // الـ job اتسلّمت لـ worker تاني بعد retry_after: الـ worker الأول اتقتل في النص (redeploy / restart / --timeout أقل من 720).
                $message = 'the queue worker stopped before the report finished (restart or a too-short --timeout). Run the worker with --timeout=780 and try again.';
            }
            try {
                app(AIInsightsService::class)->recordFailure($this->userId, $message);
            } catch (\Throwable) {
                // مفيش حاجة تانية نعملها هنا
            }
        }
        AiInsightsRun::clearIf($this->runId);
    }
}
