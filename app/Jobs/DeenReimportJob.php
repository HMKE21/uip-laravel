<?php

namespace App\Jobs;

use App\Services\Deen\DeenReimport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * قسم الدين — بند 4: تنفيذ مهمة إعادة استيراد (deen_admin_tasks). بيتنادى بـ DeenReimportJob::send($taskId).
 *
 * deen_admin.reimport.mode:
 *   after_response (الافتراضي) → بيتنفّذ بعد ما الرد يتبعت، في نفس الـ worker، من غير queue worker.
 *   queue                      → بيتحط في الـ queue العادية (لازم php artisan queue:work).
 * المهمة نفسها بتسجّل أي خطأ في deen_admin_tasks، فالـ job مبيفشلش ولا بيتعاد تلقائيًا (tries = 1).
 */
class DeenReimportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use SerializesModels;

    public int $tries = 1;
    public int $timeout = 1800;

    public function __construct(public int $taskId)
    {
        $this->timeout = max(60, (int) config('deen_admin.reimport.timeout', 1800));
    }

    public static function send(int $taskId): void
    {
        if (config('deen_admin.reimport.mode', 'after_response') === 'queue') {
            static::dispatch($taskId);
        } else {
            static::dispatchAfterResponse($taskId);
        }
    }

    public function handle(DeenReimport $reimport): void
    {
        $reimport->run($this->taskId);
    }
}
