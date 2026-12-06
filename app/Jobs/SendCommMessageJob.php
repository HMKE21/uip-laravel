<?php

namespace App\Jobs;

use App\Services\Comms\Gateway;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * بيبعت SMS اتسجّل queued في comm_messages. بيتنادي بـ dispatchAfterResponse فبيشتغل بعد رد الطلب (من غير queue worker).
 * الفشل المؤقت (شبكة/5xx/429) بيتعاد لحد 3 محاولات بتأخير قصير؛ بعدها الصف بيتعلّم failed.
 */
class SendCommMessageJob
{
    use Dispatchable;

    private const BACKOFF = [0, 2, 6];

    public function __construct(public int $rowId, public string $e164, public string $text, public ?int $universityId = null)
    {
    }

    public function handle(Gateway $gateway): void
    {
        $last = null;
        foreach (self::BACKOFF as $i => $wait) {
            if ($i > 0) {
                sleep($wait);
            }
            $last = $gateway->deliver($this->rowId, $this->e164, $this->text, false, $this->universityId);
            if ($last['ok'] || $last['status'] !== 'retry') {
                return;
            }
        }
        $gateway->markFailed($this->rowId, (string) ($last['error_code'] ?? 'retries_exhausted'), (string) ($last['error'] ?? 'Retries exhausted.'));
    }
}
