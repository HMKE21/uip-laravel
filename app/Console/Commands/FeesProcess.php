<?php

namespace App\Console\Commands;

use App\Services\FeeMailer;
use App\Services\FeeService;
use App\Services\FeePricingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * المصاريف (scheduler): يطبّق غرامات التأخير على المتأخر (وبيحدّث الخصومات بالشرط على غير المسدّد)، وبيبعت إيميل التذكير قبل الاستحقاق وإيميل التأخير (مرة واحدة لكل مستحق).
 * آمن للتكرار. بيتشغّل كل 5 دقايق من routes/console.php (محتاج cron: schedule:run كل دقيقة).
 */
class FeesProcess extends Command
{
    protected $signature = 'fees:process';
    protected $description = 'Apply late fees and send due-date reminder / overdue emails for student fees.';

    public function handle(FeePricingService $pricing, FeeMailer $mailer, FeeService $fees): int
    {
        // الخصومات بالشرط (معدل/فرقة/قسم) بتتطبّق أوتوماتيك على غير المسدّد — مرة كل ساعة بالكتير.
        $discounted = Cache::add('fees:auto_discounts', 1, 3600) ? $fees->autoApplyDiscounts() : 0;
        $changed = $pricing->applyLateFees();
        $sent = $mailer->dispatchDue();
        $this->info('Late fees updated: ' . count($changed) . ', discounts applied: ' . $discounted . ', emails sent: ' . $sent . '.');

        return self::SUCCESS;
    }
}
