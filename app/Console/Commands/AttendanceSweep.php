<?php

namespace App\Console\Commands;

use App\Services\CourseAttendanceService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * الحضور والغياب — الصيانة الدورية (بتتشغّل كل دقيقة من الـ scheduler):
 *  1) بتقفل أي تحضير انتهى وقته (وبتسجّل الغياب، أو بتعتبره "لم يُعقد" لو محدش اتسجّل فيه).
 *  2) بتسجّل "لم تُعقد" تلقائيًا لحصص الجدول اللي عدّى وقتها (+ grace) من غير ما الدكتور يفتح لها تحضير،
 *     عشان متتحسبش غياب على أي طالب والسبب يفضل مسجّل.
 * من غيرها كل ده بيحصل برضه لكن "بالكسل" أول ما حد يفتح صفحة الحضور.
 */
class AttendanceSweep extends Command
{
    protected $signature = 'attendance:sweep';
    protected $description = 'Close expired attendance sessions and record un-held timetable sessions';

    public function handle(CourseAttendanceService $attendance): int
    {
        $attendance->sweep();

        $n = 0;
        DB::table('course_sessions')->select('course_id')->distinct()->orderBy('course_id')->chunk(200, function ($rows) use ($attendance, &$n) {
            foreach ($rows as $r) {
                $attendance->recordMissed((int) $r->course_id, true);
                $n++;
            }
        });

        $this->info("Attendance sweep done ({$n} courses checked).");

        return self::SUCCESS;
    }
}
