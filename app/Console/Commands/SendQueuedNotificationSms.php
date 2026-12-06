<?php

namespace App\Console\Commands;

use App\Services\Comms\CommNotifier;
use Illuminate\Console\Command;

/**
 * معالج طابور SMS الإشعارات (notification_sms_queue) — نظير notifications:send-emails.
 * مسجّل في routes/console.php كل دقيقة. بيحترم ساعات الهدوء (التأجيل بيتحدد وقت الإدخال)، وبيلغي المتقادم.
 *   --dry-run  يعرض كام رسالة مستحقة من غير ما يبعت أو يغيّر حاجة.
 */
class SendQueuedNotificationSms extends Command
{
    protected $signature = 'comms:send-sms-queue {--limit=100} {--dry-run}';

    protected $description = 'Sends the queued notification SMS messages that are due (quiet hours respected).';

    public function handle(CommNotifier $notifier): int
    {
        $r = $notifier->processQueue(max(1, (int) $this->option('limit')), (bool) $this->option('dry-run'));
        $this->info(($this->option('dry-run') ? '[dry-run] ' : '') . sprintf(
            'sent=%d retried=%d failed=%d skipped=%d expired=%d',
            $r['sent'], $r['retried'], $r['failed'], $r['skipped'], $r['expired']
        ));

        return self::SUCCESS;
    }
}
