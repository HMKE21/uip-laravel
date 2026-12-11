<?php

namespace Database\Seeders\Demo;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * الجزء 2-ب: تسجيل المواد
 *   - تسجيل كل طالب "بيدرس" في مواد فرقته للفصل الحالي (course_enrollments) + مجموعته (أ/ب)
 *   - فترات التسجيل + سياسات التسجيل (جامعة + كلية)
 *   - طلبات حذف/إضافة المواد + قرارات الكلية عليها
 *   - تسجيل الجدول (schedule_submissions) المعتمد/المعلّق/المرفوض
 *   - مجموعات الإرشاد الأكاديمي + المرشد الأكاديمي لكل مجموعة
 *   - الفصل الصيفي (فصل 2026 المنتهي + فصل 2027 القادم) + المواد المطروحة
 *
 * لازم يشتغل بعد DemoCoreSeeder و DemoCoursesSeeder.
 * الطلاب الموقوفين/المنسحبين/المفصولين/الخريجين/الجاهزين للتخرج: مفيش لهم تسجيل في الفصل الحالي.
 */
class DemoRegistrationSeeder extends Seeder
{
    private int $uniId = 0;
    private int $uniUserId = 0;

    public function run(): void
    {
        DemoKit::seed(20261213);
        DemoKit::flush();
        $this->command?->info('▶ Demo Registration: تسجيل المواد والجداول والإرشاد والفصل الصيفي');

        $uni = DB::table('users')->where('email', DemoCatalog::UNIVERSITY_EMAIL)->first();
        if (!$uni) {
            $this->command?->error('حساب الجامعة غير موجود — شغّل DemoCoreSeeder الأول.');

            return;
        }
        $this->uniUserId = (int) $uni->id;
        $this->uniId = (int) DB::table('universities')->where('user_id', $uni->id)->value('id');

        if (!DB::table('courses')->where('university_id', $this->uniId)->where('code', 'CS1101')->exists()) {
            $this->command?->error('المواد مش موجودة — شغّل DemoCoursesSeeder الأول.');

            return;
        }
        if (DB::table('registration_periods')->where('scope_type', 'university')->where('scope_id', $this->uniId)->where('name', 'like', '%2026/2027%')->exists()) {
            $this->command?->warn('تسجيل الفصل الحالي موجود بالفعل — تم التخطي.');

            return;
        }

        DB::transaction(function () {
            $facs = $this->loadFaculties();
            $this->seedPeriodsAndPolicies($facs);
            $students = $this->loadActiveStudents($facs);
            $enrolled = $this->seedEnrollments($facs, $students);
            $this->seedRequests($facs, $students, $enrolled);
            $this->seedScheduleSubmissions($facs, $students, $enrolled);
            $this->seedAdvising($facs, $students);
            $this->seedSummer($facs);
        });

        $this->command?->info('✔ تم: التسجيل والإرشاد والفصل الصيفي.');
    }

    /** @return array<string,array<string,mixed>> */
    private function loadFaculties(): array
    {
        $out = [];
        foreach (DemoCatalog::faculties() as $key => $f) {
            $row = DB::table('faculties')->where('university_id', $this->uniId)->where('code', $f['code'])->first(['id', 'user_id']);
            if ($row) {
                $out[$key] = $f + ['id' => (int) $row->id, 'user_id' => (int) $row->user_id, 'key' => $key];
            }
        }

        return $out;
    }

    // ───────────────────────────── periods + policies ─────────────────────────────

    private function seedPeriodsAndPolicies(array $facs): void
    {
        $now = DemoKit::now();
        $periods = [
            ['university', $this->uniId, 'تسجيل المواد - الفصل الأول 2026/2027', 'both', '2026-09-12 09:00:00', '2026-09-24 23:59:00'],
            ['university', $this->uniId, 'الحذف والإضافة - الفصل الأول 2026/2027', 'both', '2026-09-26 09:00:00', '2026-10-10 23:59:00'],
            ['university', $this->uniId, 'تسجيل المواد - الفصل الثاني 2026/2027', 'both', '2027-01-31 09:00:00', '2027-02-11 23:59:00'],
        ];
        foreach ($facs as $f) {
            $periods[] = ['faculty', $f['id'], 'فترة سحب المواد - ' . $f['short_ar'], 'drop', '2026-11-29 09:00:00', '2026-12-17 23:59:00'];
        }
        $rows = [];
        foreach ($periods as [$st, $sid, $name, $kind, $o, $c]) {
            $rows[] = ['scope_type' => $st, 'scope_id' => $sid, 'name' => $name, 'kind' => $kind, 'opens_at' => $o, 'closes_at' => $c,
                'created_by_user_id' => $this->uniUserId, 'created_at' => $now, 'updated_at' => $now];
        }
        DemoKit::insertMany('registration_periods', $rows);

        $pol = [[
            'scope_type' => 'university', 'scope_id' => $this->uniId, 'enforce_period' => 1, 'enforce_prerequisites' => 1, 'enforce_hours' => 1,
            'enforce_conflicts' => 1, 'enforce_payment' => 1, 'max_hours' => 18, 'low_gpa_threshold' => 2.0, 'low_gpa_max_hours' => 12,
            'high_gpa_threshold' => 3.2, 'high_gpa_max_hours' => 21, 'updated_by_user_id' => $this->uniUserId, 'created_at' => $now, 'updated_at' => $now,
        ]];
        foreach (['med' => 24, 'dent' => 21, 'eng' => 20] as $key => $max) {
            if (isset($facs[$key])) {
                $pol[] = ['scope_type' => 'faculty', 'scope_id' => $facs[$key]['id'], 'max_hours' => $max, 'high_gpa_max_hours' => $max + 3,
                    'updated_by_user_id' => $this->uniUserId, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        DemoKit::insertMany('registration_policies', $pol);
    }

    // ───────────────────────────── students ─────────────────────────────

    /** @return array<string,array<int,array<string,mixed>>> [facKey][] = طالب بيدرس حاليًا */
    private function loadActiveStudents(array $facs): array
    {
        $out = [];
        foreach ($facs as $key => $f) {
            $rows = DB::table('students')->where('faculty_id', $f['id'])->where('academic_status', 'active')
                ->where('earned_hours', '<', $f['hours'])->orderBy('id')
                ->get(['id', 'user_id', 'academic_year', 'gpa', 'department_id', 'student_number']);
            foreach ($rows as $s) {
                $out[$key][] = ['id' => (int) $s->id, 'user_id' => (int) $s->user_id, 'year' => (int) $s->academic_year, 'gpa' => $s->gpa !== null ? (float) $s->gpa : null,
                    'dept' => $s->department_id ? (int) $s->department_id : null, 'group' => ((int) $s->id) % 2 === 0 ? 'مجموعة أ' : 'مجموعة ب'];
            }
        }
        $this->command?->line('  • الطلاب النشطين: ' . array_sum(array_map('count', $out)));

        return $out;
    }

    // ───────────────────────────── enrollments ─────────────────────────────

    /** @return array<int,array<int,array{course_id:int,group_id:?int}>> [student_id] = المواد المسجلة */
    private function seedEnrollments(array $facs, array $students): array
    {
        $groups = [];
        foreach (DB::table('course_groups')->get(['id', 'course_id', 'name']) as $g) {
            $groups[(int) $g->course_id][$g->name] = (int) $g->id;
        }
        $enrolled = [];
        $rows = [];
        foreach ($facs as $key => $f) {
            $byYear = [];
            foreach (DB::table('courses')->where('faculty_id', $f['id'])->where('semester', 1)->orderBy('id')->get(['id', 'academic_year']) as $c) {
                $byYear[(int) $c->academic_year][] = (int) $c->id;
            }
            foreach ($students[$key] ?? [] as $s) {
                foreach ($byYear[min($s['year'], $f['years'])] ?? [] as $cid) {
                    $gid = $groups[$cid][$s['group']] ?? null;
                    $at = Carbon::create(2026, 9, mt_rand(12, 24), mt_rand(9, 21), mt_rand(0, 59))->format('Y-m-d H:i:s');
                    $rows[] = ['course_id' => $cid, 'student_id' => $s['id'], 'source' => DemoKit::chance(80) ? 'self' : 'staff', 'enrolled_at' => $at,
                        'group_id' => $gid, 'created_at' => $at, 'updated_at' => $at];
                    $enrolled[$s['id']][] = ['course_id' => $cid, 'group_id' => $gid];
                }
            }
        }
        // انسحاب بعض الطلاب من مادة واحدة (طلب حذف معتمد) — بنشيل التسجيل نفسه
        $dropped = [];
        foreach ($rows as $i => $r) {
            if (mt_rand(1, 1000) <= 12) {     // ~1.2%
                $dropped[] = $r;
                unset($rows[$i]);
            }
        }
        foreach ($dropped as $r) {
            $enrolled[$r['student_id']] = array_values(array_filter($enrolled[$r['student_id']], fn ($e) => $e['course_id'] !== $r['course_id']));
        }
        $this->approvedDrops = $dropped;
        DemoKit::insertMany('course_enrollments', array_values($rows));
        $this->command?->line('  • تسجيلات المواد: ' . count($rows));

        return $enrolled;
    }

    /** @var array<int,array<string,mixed>> */
    private array $approvedDrops = [];

    // ───────────────────────────── add/drop requests ─────────────────────────────

    private function seedRequests(array $facs, array $students, array $enrolled): void
    {
        $facByStudent = [];
        $courseFacYear = [];
        foreach ($facs as $key => $f) {
            foreach ($students[$key] ?? [] as $s) {
                $facByStudent[$s['id']] = $f;
            }
        }
        foreach (DB::table('courses')->get(['id', 'faculty_id', 'academic_year', 'semester']) as $c) {
            $courseFacYear[(int) $c->id] = [(int) $c->faculty_id, (int) $c->academic_year, (int) $c->semester];
        }
        $rid = DemoKit::nextId('course_enrollment_requests');
        $reqs = $decs = [];
        $now = DemoKit::now();
        $dropMsgs = ['ظروف صحية تمنعني من استكمال المادة.', 'تعارض في مواعيد التدريب العملي مع المحاضرات.', 'أرغب في تأجيل المادة لفصل لاحق لتخفيف العبء الدراسي.', 'ظروف عائلية طارئة.'];
        $enrollMsgs = ['أرغب في تسجيل المادة لإعادة الدراسة وتحسين المعدل التراكمي.', 'أرجو الموافقة على تسجيل المادة ضمن الساعات الإضافية.', 'المادة مطلوبة لاستكمال متطلبات التخرج.'];
        $notesRej = ['تجاوز الحد الأقصى للساعات المسموح بها في الفصل.', 'تعارض مع جدول الطالب الحالي.', 'لم يتم استيفاء المتطلب السابق للمادة.', 'خارج فترة التسجيل المعلنة.'];

        // 1) طلبات الحذف المعتمدة (مرتبطة بالتسجيلات اللي اتشالت)
        foreach ($this->approvedDrops as $d) {
            $f = $facByStudent[$d['student_id']] ?? null;
            if (!$f) {
                continue;
            }
            $at = Carbon::create(2026, 10, mt_rand(1, 9), mt_rand(9, 20), mt_rand(0, 59));
            $reqs[] = $this->req($rid, $d['course_id'], $d['student_id'], 'drop', 'approved', DemoKit::pick($dropMsgs), $f, 'تمت الموافقة على الحذف.', $at, $now);
            $decs[] = ['request_id' => $rid, 'user_id' => $f['user_id'], 'role' => 'faculty', 'decision' => 'approved', 'note' => 'موافقة على الحذف.', 'created_at' => $at->copy()->addDay()->format('Y-m-d H:i:s'), 'updated_at' => $now];
            $rid++;
        }

        // 2) طلبات حذف تانية (معلّقة/مرفوضة/ملغاة) على مواد لسه مسجّل فيها الطالب
        $pool = array_keys($enrolled);
        for ($i = 0; $i < 70 && $pool; $i++) {
            $sid = $pool[mt_rand(0, count($pool) - 1)];
            if (empty($enrolled[$sid]) || !isset($facByStudent[$sid])) {
                continue;
            }
            $f = $facByStudent[$sid];
            $e = $enrolled[$sid][mt_rand(0, count($enrolled[$sid]) - 1)];
            $st = DemoKit::weighted(['pending' => 45, 'rejected' => 30, 'cancelled' => 25]);
            $at = Carbon::create(2026, mt_rand(11, 12), mt_rand(1, 9), mt_rand(9, 20), mt_rand(0, 59));
            $reqs[] = $this->req($rid, $e['course_id'], $sid, 'drop', $st, DemoKit::pick($dropMsgs), $f, $st === 'rejected' ? DemoKit::pick($notesRej) : null, $at, $now);
            if ($st === 'rejected') {
                $decs[] = ['request_id' => $rid, 'user_id' => $f['user_id'], 'role' => 'faculty', 'decision' => 'rejected', 'note' => DemoKit::pick($notesRej), 'created_at' => $at->copy()->addDay()->format('Y-m-d H:i:s'), 'updated_at' => $now];
            }
            $rid++;
        }

        // 3) طلبات إضافة مادة من فرقة تانية (بدون موافقة نهائية — معلّقة أو مرفوضة أو ملغاة)
        for ($i = 0; $i < 60 && $pool; $i++) {
            $sid = $pool[mt_rand(0, count($pool) - 1)];
            if (!isset($facByStudent[$sid])) {
                continue;
            }
            $f = $facByStudent[$sid];
            $mine = array_column($enrolled[$sid] ?? [], 'course_id');
            $cands = array_keys(array_filter($courseFacYear, fn ($c, $cid) => $c[0] === $f['id'] && !in_array($cid, $mine, true), ARRAY_FILTER_USE_BOTH));
            if (!$cands) {
                continue;
            }
            $cid = $cands[mt_rand(0, count($cands) - 1)];
            $st = DemoKit::weighted(['pending' => 50, 'rejected' => 35, 'cancelled' => 15]);
            $at = Carbon::create(2026, mt_rand(9, 12), mt_rand(1, 9), mt_rand(9, 20), mt_rand(0, 59));
            if ($at->gt(Carbon::create(2026, 12, 10))) {
                $at = Carbon::create(2026, 12, 8, 11, 0);
            }
            $reqs[] = $this->req($rid, $cid, $sid, 'enroll', $st, DemoKit::pick($enrollMsgs), $f, $st === 'rejected' ? DemoKit::pick($notesRej) : null, $at, $now);
            if ($st === 'rejected') {
                $decs[] = ['request_id' => $rid, 'user_id' => $f['user_id'], 'role' => 'faculty', 'decision' => 'rejected', 'note' => DemoKit::pick($notesRej), 'created_at' => $at->copy()->addDay()->format('Y-m-d H:i:s'), 'updated_at' => $now];
            }
            $rid++;
        }

        DemoKit::insertMany('course_enrollment_requests', $reqs);
        DemoKit::insertMany('course_enrollment_request_decisions', $decs);
        $this->command?->line('  • طلبات الحذف/الإضافة: ' . count($reqs));
    }

    private function req(int $id, int $courseId, int $studentId, string $type, string $status, string $msg, array $f, ?string $note, Carbon $at, string $now): array
    {
        $decided = in_array($status, ['approved', 'rejected'], true);

        return [
            'id' => $id, 'course_id' => $courseId, 'student_id' => $studentId, 'type' => $type, 'status' => $status, 'message' => $msg,
            'decided_by_user_id' => $decided ? $f['user_id'] : null, 'decided_by_role' => $decided ? 'faculty' : null,
            'decision_note' => $decided ? $note : null, 'decided_at' => $decided ? $at->copy()->addDay()->format('Y-m-d H:i:s') : null,
            'created_at' => $at->format('Y-m-d H:i:s'), 'updated_at' => $now,
        ];
    }

    // ───────────────────────────── schedule submissions ─────────────────────────────

    private function seedScheduleSubmissions(array $facs, array $students, array $enrolled): void
    {
        $sid = DemoKit::nextId('schedule_submissions');
        $subs = $items = [];
        $now = DemoKit::now();
        $groupNames = [];
        foreach (DB::table('course_groups')->get(['id', 'name']) as $g) {
            $groupNames[(int) $g->id] = $g->name;
        }
        foreach ($facs as $key => $f) {
            foreach ($students[$key] ?? [] as $s) {
                $list = $enrolled[$s['id']] ?? [];
                if (!$list) {
                    continue;
                }
                $status = DemoKit::weighted(['approved' => 86, 'pending' => 10, 'rejected' => 2, 'cancelled' => 2]);
                $at = Carbon::create(2026, 9, mt_rand(12, 23), mt_rand(9, 21), mt_rand(0, 59));
                $decided = in_array($status, ['approved', 'rejected'], true);
                $subs[] = [
                    'id' => $sid, 'student_id' => $s['id'], 'university_id' => $this->uniId, 'faculty_id' => $f['id'], 'term_label' => DemoCoursesSeeder::TERM_LABEL,
                    'group_key' => $s['group'] === 'مجموعة أ' ? 'n1' : 'n2', 'status' => $status, 'total_hours' => count($list) * 3,
                    'student_note' => DemoKit::chance(15) ? 'أرجو اعتماد الجدول، وشكرًا.' : null,
                    'decision_note' => $status === 'approved' ? 'تم اعتماد الجدول.' : ($status === 'rejected' ? 'يرجى تعديل المجموعات لوجود تعارض.' : null),
                    'decided_by_user_id' => $decided ? $f['user_id'] : null, 'decided_by_role' => $decided ? 'faculty' : null,
                    'submitted_at' => $at->format('Y-m-d H:i:s'), 'decided_at' => $decided ? $at->copy()->addDays(mt_rand(1, 3))->format('Y-m-d H:i:s') : null,
                    'created_at' => $at->format('Y-m-d H:i:s'), 'updated_at' => $now,
                ];
                foreach ($list as $e) {
                    $items[] = ['submission_id' => $sid, 'course_id' => $e['course_id'], 'group_id' => $e['group_id'], 'created_at' => $at->format('Y-m-d H:i:s'), 'updated_at' => $now];
                }
                $sid++;
            }
        }
        DemoKit::insertMany('schedule_submissions', $subs);
        DemoKit::insertMany('schedule_submission_items', $items);
        $this->command?->line('  • تسجيل الجداول: ' . count($subs));
    }

    // ───────────────────────────── advising ─────────────────────────────

    private function seedAdvising(array $facs, array $students): void
    {
        $agId = DemoKit::nextId('advising_groups');
        $groups = $members = [];
        $now = DemoKit::now();
        foreach ($facs as $key => $f) {
            $advisors = DB::table('academic_staff as s')->join('academic_ranks as r', 'r.id', '=', 's.academic_rank_id')
                ->where('s.faculty_id', $f['id'])->whereIn('r.name_en', ['Assistant Professor', 'Associate Professor', 'Lecturer'])
                ->orderBy('s.id')->pluck('s.id')->map(fn ($v) => (int) $v)->all();
            $ai = 0;
            $buckets = [];
            foreach ($students[$key] ?? [] as $s) {
                $buckets[$s['year']][$s['group']][] = $s['id'];
            }
            ksort($buckets);
            foreach ($buckets as $year => $byGroup) {
                foreach ($byGroup as $gname => $ids) {
                    $groups[] = ['id' => $agId, 'university_id' => $this->uniId, 'faculty_id' => $f['id'],
                        'name' => 'الإرشاد الأكاديمي - ' . $f['short_ar'] . ' - الفرقة ' . $year . ' - ' . $gname,
                        'advisor_staff_id' => $advisors ? $advisors[$ai++ % count($advisors)] : null, 'created_by_user_id' => $this->uniUserId,
                        'created_at' => $now, 'updated_at' => $now];
                    foreach ($ids as $stId) {
                        $members[] = ['advising_group_id' => $agId, 'student_id' => $stId, 'created_at' => $now, 'updated_at' => $now];
                    }
                    $agId++;
                }
            }
        }
        DemoKit::insertMany('advising_groups', $groups);
        DemoKit::insertMany('advising_group_students', $members);
        $this->command?->line('  • مجموعات الإرشاد: ' . count($groups));
    }

    // ───────────────────────────── summer ─────────────────────────────

    private function seedSummer(array $facs): void
    {
        if (!DemoKit::has('summer_terms')) {
            return;
        }
        $now = DemoKit::now();
        $terms = [
            ['الفصل الصيفي 2026', '2026-06-01 09:00:00', '2026-06-10 23:59:00', '2026-06-20', '2026-08-05'],
            ['الفصل الصيفي 2027', '2027-06-01 09:00:00', '2027-06-10 23:59:00', '2027-06-20', '2027-08-05'],
        ];
        $off = [];
        foreach ($terms as [$name, $o, $c, $s, $e]) {
            $tid = DemoKit::insert('summer_terms', [
                'university_id' => $this->uniId, 'faculty_id' => null, 'name' => $name, 'opens_at' => $o, 'closes_at' => $c, 'starts_on' => $s, 'ends_on' => $e,
                'max_hours' => 9, 'only_failed' => 1, 'created_by_user_id' => $this->uniUserId, 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($facs as $f) {
                // المواد المطروحة: أول 3 سنين × 4 مواد لكل فرقة (ثابتة بين الفصلين)
                $cs = DB::table('courses')->where('faculty_id', $f['id'])->where('academic_year', '<', $f['years'])->orderBy('id')->pluck('id')->all();
                foreach ($cs as $i => $cid) {
                    if ($i % 4 !== 0) {
                        continue;
                    }
                    $off[] = ['term_id' => $tid, 'course_id' => $cid, 'capacity' => 300, 'created_at' => $now, 'updated_at' => $now];
                }
            }
        }
        DemoKit::insertMany('summer_offerings', $off);
        $this->command?->line('  • مواد الفصل الصيفي المطروحة: ' . count($off));
    }
}
