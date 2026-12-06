<?php

namespace App\Console\Commands;

use App\Services\CourseAssignmentService;
use Illuminate\Console\Command;

/**
 * التكليفات — الصيانة الدورية (بتتشغّل كل دقيقة من الـ scheduler):
 *  1) نشر التكليفات المجدولة (publish_at) وإشعار الطلاب مرة واحدة.
 *  2) تذكيرات الموعد النهائي (config assignments.reminder_hours) للطلاب اللي لسه ما سلّموش.
 * كل إشعار بيتحجز بتحديث ذري (notified_publish_at / reminded_hours) فالتشغيل المتداخل ميكرّرش الإشعارات.
 */
class AssignmentsNotify extends Command
{
    protected $signature = 'assignments:notify';
    protected $description = 'Notify students about scheduled assignment publishing and upcoming deadlines';

    public function handle(CourseAssignmentService $assignments): int
    {
        $r = $assignments->runMaintenance();
        $this->info("Assignments: {$r['published']} published, {$r['reminders']} reminders sent.");

        return self::SUCCESS;
    }
}
