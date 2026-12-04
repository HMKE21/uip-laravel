<?php

namespace App\Console\Commands;

use App\Services\FeeMailer;
use App\Services\FeePricingService;
use Illuminate\Console\Command;

/**
 * المصاريف (scheduler): يطبّق غرامات التأخير على المتأخر، وبيبعت إيميل التذكير قبل الاستحقاق وإيميل التأخير (مرة واحدة لكل مستحق).
 * آمن للتكرار. بيتشغّل كل 5 دقايق من routes/console.php (محتاج cron: schedule:run كل دقيقة).
 */
class FeesProcess extends Command
{
    protected $signature = 'fees:process';
    protected $description = 'Apply late fees and send due-date reminder / overdue emails for student fees.';

    public function handle(FeePricingService $pricing, FeeMailer $mailer): int
    {
        $changed = $pricing->applyLateFees();
        $sent = $mailer->dispatchDue();
        $this->info('Late fees updated: ' . count($changed) . ', emails sent: ' . $sent . '.');

        return self::SUCCESS;
    }
}
