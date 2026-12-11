<?php

namespace Database\Seeders\Demo;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * الجزء 2-ج: الحضور والغياب للفصل الحالي (من 26 سبتمبر لحد 10 ديسمبر 2026)
 *   - موقع كل كلية (campus_lat/lng/radius) للجيوفنس
 *   - نافذة تحضير (attendance_windows) لكل محاضرة اتعقدت فعلًا
 *   - سجل حضور لكل طالب مسجّل (present / late / absent / excused) بإحداثيات وبصمة جهاز
 *   - حصص "لم تُعقد": إجازات رسمية + محاضرات اتلغت (attendance_session_outcomes)
 *   - أعذار غياب (معلّقة/مقبولة/مرفوضة) + تعديلات يدوية من الدكتور + سجل المراجعة (attendance_audit_logs)
 *
 * لازم يشتغل بعد DemoCoursesSeeder و DemoRegistrationSeeder.
 */
class DemoAttendanceSeeder extends Seeder
{
    /** مواقع الكليات (القاهرة): [lat, lng] */
    private const CAMPUS = [
        'cs' => [30.0626, 31.2497], 'med' => [30.0583, 31.2441], 'dent' => [30.0601, 31.2468],
        'pt' => [30.0572, 31.2512], 'eng' => [30.0644, 31.2425],
    ];
    private const HOLIDAYS = ['2026-10-06' => 'إجازة عيد القوات المسلحة'];
    private const EXAM_FROM = '2026-11-15';
    private const EXAM_TO = '2026-11-26';
    private const CANCEL_REASONS = ['اعتذار عضو هيئة التدريس لظرف طارئ', 'تعذّر عقد المحاضرة لأعمال صيانة بالقاعة', 'تم نقل المحاضرة لموعد تعويضي', 'مشاركة عضو هيئة التدريس في مؤتمر علمي'];
    private const EXCUSES = ['ظرف صحي مرفق به تقرير طبي.', 'وفاة أحد الأقارب.', 'حادث طريق أثناء الحضور للجامعة.', 'مشاركة في نشاط جامعي رسمي.', 'ظروف أسرية طارئة.'];

    public function run(): void
    {
        DemoKit::seed(20261214);
        DemoKit::flush();
        $this->command?->info('▶ Demo Attendance: التحضير والغياب والأعذار');

        $uni = DB::table('users')->where('email', DemoCatalog::UNIVERSITY_EMAIL)->first();
        if (!$uni) {
            $this->command?->error('حساب الجامعة غير موجود — شغّل DemoCoreSeeder الأول.');

            return;
        }
        $uniUserId = (int) $uni->id;
        $uniId = (int) DB::table('universities')->where('user_id', $uni->id)->value('id');

        if (!DemoKit::has('attendance_windows') || DB::table('attendance_windows')->where('title', 'like', 'محاضرة رقم%')->exists()) {
            $this->command?->warn('جدول الحضور مش موجود أو الداتا موجودة بالفعل — تم التخطي.');

            return;
        }

        $facs = [];
        foreach (DemoCatalog::faculties() as $key => $f) {
            $id = DB::table('faculties')->where('university_id', $uniId)->where('code', $f['code'])->value('id');
            if ($id) {
                $facs[(int) $id] = $key;
            }
        }
        if (!$facs) {
            $this->command?->error('الكليات مش موجودة — شغّل DemoCoreSeeder الأول.');

            return;
        }

        // مواقع الكليات
        if (DemoKit::has('faculties') && in_array('campus_lat', DemoKit::columns('faculties'), true)) {
            foreach ($facs as $fid => $key) {
                DB::table('faculties')->where('id', $fid)->update(['campus_lat' => self::CAMPUS[$key][0], 'campus_lng' => self::CAMPUS[$key][1], 'campus_radius_m' => 400]);
            }
        }

        $wid = DemoKit::nextId('attendance_windows');
        $stats = ['windows' => 0, 'records' => 0, 'outcomes' => 0, 'audits' => 0, 'excuses' => 0];
        $profile = [];     // student_id => احتمال الحضور (شخصية الطالب)

        foreach (DB::table('courses')->whereIn('faculty_id', array_keys($facs))->where('semester', 1)->orderBy('id')->get(['id', 'faculty_id', 'name_ar']) as $course) {
            $key = $facs[(int) $course->faculty_id];
            $sessions = DB::table('course_sessions as cs')->leftJoin('academic_staff as st', 'st.id', '=', 'cs.academic_staff_id')
                ->where('cs.course_id', $course->id)->where('cs.kind', 'lecture')
                ->get(['cs.id', 'cs.day_of_week', 'cs.start_time', 'cs.end_time', 'cs.room', 'st.user_id as doctor_user_id']);
            if ($sessions->isEmpty()) {
                continue;
            }
            $students = DB::table('course_enrollments')->where('course_id', $course->id)->pluck('student_id')->map(fn ($v) => (int) $v)->all();
            if (!$students) {
                continue;
            }
            foreach ($students as $sid) {
                $profile[$sid] ??= max(0.55, min(0.995, 0.93 + (mt_rand(-100, 100) + mt_rand(-100, 100)) / 1400 - (DemoKit::chance(8) ? 0.25 : 0)));
            }

            $windows = $records = $outcomes = $audits = [];
            foreach ($sessions as $s) {
                $n = 0;
                $d = Carbon::parse(DemoCoursesSeeder::TERM_START);
                $end = Carbon::create(2026, 12, 10);
                while ($d->lte($end)) {
                    if ($d->dayOfWeekIso !== (int) $s->day_of_week) {
                        $d->addDay();
                        continue;
                    }
                    $date = $d->format('Y-m-d');
                    $slotStart = substr($s->start_time, 0, 5);
                    $slotEnd = substr($s->end_time, 0, 5);
                    $d->addDay();
                    if ($date >= self::EXAM_FROM && $date <= self::EXAM_TO) {
                        continue;     // أسابيع الميدتيرم: مفيش محاضرات
                    }
                    if (isset(self::HOLIDAYS[$date])) {
                        $outcomes[] = $this->outcome($course->id, $s->id, $date, $slotStart, $slotEnd, 'holiday', self::HOLIDAYS[$date], 1, null);
                        continue;
                    }
                    if (mt_rand(1, 100) <= 5) {
                        $outcomes[] = $this->outcome($course->id, $s->id, $date, $slotStart, $slotEnd, DemoKit::pick(['cancelled', 'not_held']), DemoKit::pick(self::CANCEL_REASONS), 0, $s->doctor_user_id);
                        continue;
                    }

                    $n++;
                    $opens = Carbon::parse($date . ' ' . $s->start_time);
                    $closes = $opens->copy()->addMinutes(15);
                    [$clat, $clng] = self::CAMPUS[$key];
                    $dlat = $clat + mt_rand(-20, 20) / 100000;
                    $dlng = $clng + mt_rand(-20, 20) / 100000;
                    $windows[] = [
                        'id' => $wid, 'course_id' => $course->id, 'course_session_id' => $s->id, 'opened_by_user_id' => $s->doctor_user_id ?: $uniUserId,
                        'secret' => bin2hex(random_bytes(32)), 'opens_at' => $opens->format('Y-m-d H:i:s'), 'closes_at' => $closes->format('Y-m-d H:i:s'),
                        'closed_at' => $closes->format('Y-m-d H:i:s'), 'status' => 'closed', 'lat' => $dlat, 'lng' => $dlng, 'accuracy_m' => mt_rand(4, 18),
                        'radius_m' => 120, 'title' => 'محاضرة رقم ' . $n . ' - ' . $course->name_ar, 'session_date' => $date, 'slot_start' => $slotStart,
                        'slot_end' => $slotEnd, 'kind' => 'regular', 'mode' => 'qr', 'extended_count' => DemoKit::chance(6) ? 1 : 0,
                        'created_at' => $opens->format('Y-m-d H:i:s'), 'updated_at' => $closes->format('Y-m-d H:i:s'),
                    ];
                    $audits[] = $this->audit($course->id, $wid, null, $s->doctor_user_id, 'academic_staff', 'window_open', null, null, null, $opens->format('Y-m-d H:i:s'));
                    $audits[] = $this->audit($course->id, $wid, null, $s->doctor_user_id, 'academic_staff', 'window_close', null, null, null, $closes->format('Y-m-d H:i:s'));

                    foreach ($students as $sid) {
                        $roll = mt_rand(1, 1000) / 1000;
                        $p = $profile[$sid];
                        $status = $roll <= $p ? ($roll <= $p * 0.93 ? 'present' : 'late') : 'absent';
                        $row = [
                            'window_id' => $wid, 'course_id' => $course->id, 'student_id' => $sid, 'status' => $status,
                            'method' => $status === 'absent' ? 'auto' : 'qr', 'lat' => null, 'lng' => null, 'accuracy_m' => null,
                            'distance_campus_m' => null, 'distance_doctor_m' => null, 'device_hash' => null, 'checked_at' => null,
                            'marked_by_user_id' => null, 'reason' => null, 'note' => null, 'excuse_status' => null, 'excuse_text' => null,
                            'excuse_submitted_at' => null, 'excuse_reviewed_by' => null, 'excuse_reviewed_at' => null, 'excuse_review_note' => null,
                            'edited_at' => null, 'created_at' => $opens->format('Y-m-d H:i:s'), 'updated_at' => $closes->format('Y-m-d H:i:s'),
                        ];
                        if ($status !== 'absent') {
                            $mins = $status === 'late' ? mt_rand(6, 14) : mt_rand(0, 5);
                            $row['lat'] = round($dlat + mt_rand(-30, 30) / 100000, 7);
                            $row['lng'] = round($dlng + mt_rand(-30, 30) / 100000, 7);
                            $row['accuracy_m'] = mt_rand(5, 30);
                            $row['distance_campus_m'] = mt_rand(8, 140);
                            $row['distance_doctor_m'] = mt_rand(3, 60);
                            $row['device_hash'] = hash('sha256', 'device-' . $sid);
                            $row['checked_at'] = $opens->copy()->addMinutes($mins)->addSeconds(mt_rand(0, 59))->format('Y-m-d H:i:s');
                        } else {
                            // غياب: ممكن الدكتور يعدّله لحاضر يدويًا، أو الطالب يقدّم عذر
                            $r = mt_rand(1, 100);
                            if ($r <= 6) {
                                $row['status'] = 'present';
                                $row['method'] = 'manual';
                                $row['marked_by_user_id'] = $s->doctor_user_id;
                                $row['reason'] = 'تم التعديل بعد التأكد من حضور الطالب';
                                $row['edited_at'] = $closes->copy()->addHours(2)->format('Y-m-d H:i:s');
                                $row['checked_at'] = $opens->copy()->addMinutes(3)->format('Y-m-d H:i:s');
                                $audits[] = $this->audit($course->id, $wid, $sid, $s->doctor_user_id, 'academic_staff', 'record_edit', 'absent', 'present', $row['reason'], $row['edited_at']);
                            } elseif ($r <= 22) {
                                $es = DemoKit::weighted(['approved' => 50, 'pending' => 30, 'rejected' => 20]);
                                $row['excuse_status'] = $es;
                                $row['excuse_text'] = DemoKit::pick(self::EXCUSES);
                                $row['excuse_submitted_at'] = $closes->copy()->addDays(mt_rand(1, 3))->format('Y-m-d H:i:s');
                                if ($es !== 'pending') {
                                    $row['excuse_reviewed_by'] = $s->doctor_user_id;
                                    $row['excuse_reviewed_at'] = Carbon::parse($row['excuse_submitted_at'])->addDay()->format('Y-m-d H:i:s');
                                    $row['excuse_review_note'] = $es === 'approved' ? 'تم قبول العذر.' : 'العذر غير مدعوم بمستند رسمي.';
                                    if ($es === 'approved') {
                                        $row['status'] = 'excused';
                                        $audits[] = $this->audit($course->id, $wid, $sid, $s->doctor_user_id, 'academic_staff', 'excuse_approve', 'absent', 'excused', $row['excuse_review_note'], $row['excuse_reviewed_at']);
                                    } else {
                                        $audits[] = $this->audit($course->id, $wid, $sid, $s->doctor_user_id, 'academic_staff', 'excuse_reject', 'absent', 'absent', $row['excuse_review_note'], $row['excuse_reviewed_at']);
                                    }
                                }
                                $stats['excuses']++;
                            }
                        }
                        $records[] = $row;
                    }
                    $wid++;
                }
            }
            DemoKit::insertMany('attendance_windows', $windows);
            DemoKit::insertMany('attendance_records', $records);
            DemoKit::insertMany('attendance_session_outcomes', $outcomes);
            DemoKit::insertMany('attendance_audit_logs', $audits);
            $stats['windows'] += count($windows);
            $stats['records'] += count($records);
            $stats['outcomes'] += count($outcomes);
            $stats['audits'] += count($audits);
        }

        $this->command?->line(sprintf('  • نوافذ التحضير: %d | سجلات الحضور: %d | حصص لم تُعقد: %d | أعذار: %d | سجل المراجعة: %d',
            $stats['windows'], $stats['records'], $stats['outcomes'], $stats['excuses'], $stats['audits']));
        $this->command?->info('✔ تم: الحضور والغياب.');
    }

    private function outcome(int $courseId, int $sessionId, string $date, string $ss, string $se, string $status, string $reason, int $auto, ?int $by): array
    {
        return ['course_id' => $courseId, 'course_session_id' => $sessionId, 'session_date' => $date, 'slot_start' => $ss, 'slot_end' => $se,
            'status' => $status, 'reason' => $reason, 'auto' => $auto, 'recorded_by_user_id' => $by, 'created_at' => $date . ' 20:00:00', 'updated_at' => $date . ' 20:00:00'];
    }

    private function audit(int $courseId, int $windowId, ?int $studentId, ?int $actor, string $role, string $action, ?string $old, ?string $new, ?string $reason, string $at): array
    {
        return ['course_id' => $courseId, 'window_id' => $windowId, 'student_id' => $studentId, 'actor_user_id' => $actor, 'actor_role' => $role,
            'action' => $action, 'old_status' => $old, 'new_status' => $new, 'reason' => $reason ? mb_substr($reason, 0, 300) : null,
            'meta' => json_encode(['demo' => true], JSON_UNESCAPED_UNICODE), 'ip' => '10.20.' . mt_rand(0, 40) . '.' . mt_rand(2, 250), 'created_at' => $at];
    }
}
