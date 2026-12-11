<?php

namespace App\Console\Commands;

use App\Services\SupervisionReminderService;
use Illuminate\Console\Command;

/**
 * تذكيرات مراحل المشاريع (3 أيام / يوم / متأخرة) واجتماعات الإشراف (24 ساعة / ساعة).
 * مسجّل في routes/console.php كل 5 دقايق؛ الـ dedup بيمنع التكرار.
 */
class SendSupervisionReminders extends Command
{
    protected $signature = 'supervision:send-reminders';

    protected $description = 'Sends milestone due/overdue reminders and supervision meeting reminders.';

    public function handle(SupervisionReminderService $reminders): int
    {
        $r = $reminders->sweep();
        $this->info("Milestone reminders sent: {$r['milestones']}. Meeting reminders sent: {$r['meetings']}.");

        return self::SUCCESS;
    }
}
