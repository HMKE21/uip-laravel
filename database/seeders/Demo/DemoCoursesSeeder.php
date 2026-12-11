<?php

namespace Database\Seeders\Demo;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * الجزء 2-أ: المواد + الجداول الدراسية
 *   - 288 مادة (6 مواد × كل فصل × كل كلية) بأسماء عربي/إنجليزي، 3 ساعات لكل مادة
 *   - مدرّس المادة + معيدين (course_staff)، مجموعتين (أ/ب) لكل مادة في الفصل الحالي
 *   - الجدول الدراسي (course_sessions): محاضرة + سكشن/معمل لكل مجموعة، من غير أي تعارض (لا للطلاب ولا للمدرسين)
 *   - هيكل الدرجات (course_grade_structures) + مكوّنات الدرجات (course_grade_components)
 *   - تكليفين لكل مادة في الفصل الحالي (course_assignments) + متطلبات المواد (prerequisites)
 *   - التقويم الأكاديمي + إعدادات الجدول (timetable_settings)
 *
 * الفصل الحالي = الفصل الأول 2026/2027 (من 26 سبتمبر 2026 لـ 21 يناير 2027). المواد بتاعة الفصل التاني بتتعمل من غير جداول.
 */
class DemoCoursesSeeder extends Seeder
{
    public const TERM_LABEL = 'Fall 2026-2027';
    public const TERM_START = '2026-09-26';
    public const TERM_END = '2027-01-21';

    /** [بداية, نهاية] الفترات الدراسية */
    private const SLOTS = [['08:30', '10:00'], ['10:15', '11:45'], ['12:00', '13:30'], ['13:45', '15:15'], ['15:30', '17:00']];
    private const DAYS = [6, 7, 1, 2, 3, 4];   // سبت..خميس (1=الاثنين ... 7=الأحد)
    private const DOCTORS = ['Professor', 'Associate Professor', 'Assistant Professor', 'Lecturer'];
    private const ASSISTANTS = ['Assistant Lecturer', 'Demonstrator', 'Teaching Assistant'];

    private int $uniId = 0;
    private int $uniUserId = 0;
    /** @var array<int,array<string,bool>> staff_id => ["day-slot" => true] */
    private array $busy = [];

    public function run(): void
    {
        DemoKit::seed(20261212);
        DemoKit::flush();
        $this->command?->info('▶ Demo Courses: المواد والجداول الدراسية ومكوّنات الدرجات');

        $uni = DB::table('users')->where('email', DemoCatalog::UNIVERSITY_EMAIL)->first();
        if (!$uni) {
            $this->command?->error('حساب الجامعة غير موجود — شغّل DemoCoreSeeder الأول.');

            return;
        }
        $this->uniUserId = (int) $uni->id;
        $this->uniId = (int) DB::table('universities')->where('user_id', $uni->id)->value('id');

        if (DB::table('courses')->where('university_id', $this->uniId)->where('code', 'CS1101')->exists()) {
            $this->command?->warn('المواد الوهمية موجودة بالفعل — تم التخطي.');

            return;
        }

        DB::transaction(function () {
            $facs = $this->loadFaculties();
            if (!$facs) {
                $this->command?->error('الكليات الوهمية مش موجودة — شغّل DemoCoreSeeder الأول.');

                return;
            }
            $courses = $this->seedCourses($facs);
            $this->seedStaffAndTimetable($facs, $courses);
            $this->seedGradeStructures($courses);
            $this->seedPrerequisites($courses);
            $this->seedCalendarAndSettings($facs);
        });

        $this->command?->info('✔ تم: المواد والجداول والتكليفات ومكوّنات الدرجات.');
    }

    /** @return array<string,array{id:int,key:string,years:int}> */
    private function loadFaculties(): array
    {
        $out = [];
        foreach (DemoCatalog::faculties() as $key => $f) {
            $id = DB::table('faculties')->where('university_id', $this->uniId)->where('code', $f['code'])->value('id');
            if ($id) {
                $out[$key] = ['id' => (int) $id, 'key' => $key, 'years' => $f['years'], 'code' => $f['code'], 'short' => $f['short_ar']];
            }
        }

        return $out;
    }

    // ───────────────────────────── courses ─────────────────────────────

    /** @return array<string,array<int,array<string,mixed>>> [facKey][] = course row (مع id) */
    private function seedCourses(array $facs): array
    {
        $id = DemoKit::nextId('courses');
        $rows = [];
        $out = [];
        $now = DemoKit::now();
        foreach ($facs as $key => $f) {
            foreach (DemoCourses::forFaculty($key) as $c) {
                $isProject = (bool) preg_match('/مشروع التخرج|بحث التخرج|Graduation Project|Research Project/u', $c['ar'] . ' ' . $c['en']);
                $row = [
                    'id' => $id, 'university_id' => $this->uniId, 'faculty_id' => $f['id'], 'department_id' => null,
                    'code' => $c['code'], 'name_en' => $c['en'], 'name_ar' => $c['ar'],
                    'description' => 'مقرر «' . $c['ar'] . '» — الفرقة ' . $c['year'] . ' / الفصل ' . ($c['sem'] === 1 ? 'الأول' : 'الثاني')
                        . '. يشمل المحاضرات والتطبيقات العملية والتكليفات والتقييم المستمر وفق لائحة ' . $f['short'] . '.',
                    'credit_hours' => $c['hours'], 'academic_year' => $c['year'], 'semester' => $c['sem'], 'status' => 'active',
                    'is_required' => 1, 'created_by_user_id' => $this->uniUserId, 'created_at' => $now, 'updated_at' => $now,
                ];
                $rows[] = $row;
                $out[$key][] = $row + ['is_project' => $isProject];
                $id++;
            }
        }
        DemoKit::insertMany('courses', $rows);
        $this->command?->line('  • المواد: ' . count($rows));

        return $out;
    }

    // ───────────────────────────── staff + groups + sessions + assignments ─────────────────────────────

    private function seedStaffAndTimetable(array $facs, array $courses): void
    {
        $now = DemoKit::now();
        $csId = DemoKit::nextId('course_groups');
        $sessId = 0;
        $asId = DemoKit::nextId('course_assignments');
        $staffRows = $groupRows = $sessRows = $assignRows = [];
        $term0 = Carbon::parse(self::TERM_START);

        foreach ($facs as $key => $f) {
            $staff = DB::table('academic_staff as s')->join('academic_ranks as r', 'r.id', '=', 's.academic_rank_id')
                ->where('s.faculty_id', $f['id'])->orderBy('s.department_id')->orderBy('s.id')->get(['s.id', 'r.name_en as rank']);
            $docs = $staff->filter(fn ($s) => in_array($s->rank, self::DOCTORS, true))->pluck('id')->map(fn ($v) => (int) $v)->values()->all();
            $tas = $staff->filter(fn ($s) => in_array($s->rank, self::ASSISTANTS, true))->pluck('id')->map(fn ($v) => (int) $v)->values()->all();
            if (!$docs || !$tas) {
                continue;
            }
            $di = 0;
            $ti = 0;
            // ترتيب المواد حسب (سنة، فصل)
            $byYear = [];
            foreach ($courses[$key] as $c) {
                $byYear[(int) $c['academic_year']][(int) $c['semester']][] = $c;
            }

            foreach ($byYear as $year => $sems) {
                // فترات هذه الفرقة اللي اتحجزت (محاضرات + سكاشن) — عشان طالب الفرقة ميتعارضش
                $used = [];
                foreach ($sems as $sem => $list) {
                    foreach ($list as $n => $c) {
                        $doctor = $docs[$di++ % count($docs)];
                        $ta1 = $tas[$ti++ % count($tas)];
                        $ta2 = $tas[$ti++ % count($tas)];
                        $staffRows[] = ['course_id' => $c['id'], 'academic_staff_id' => $doctor, 'created_at' => $now, 'updated_at' => $now];
                        $staffRows[] = ['course_id' => $c['id'], 'academic_staff_id' => $ta1, 'created_at' => $now, 'updated_at' => $now];
                        if ($ta2 !== $ta1) {
                            $staffRows[] = ['course_id' => $c['id'], 'academic_staff_id' => $ta2, 'created_at' => $now, 'updated_at' => $now];
                        }
                        if ($sem !== 1) {
                            continue;   // الجداول والتكليفات للفصل الحالي بس
                        }

                        // مجموعتين
                        $gA = $csId++;
                        $gB = $csId++;
                        foreach ([[$gA, 'مجموعة أ', 0], [$gB, 'مجموعة ب', 1]] as [$gid, $gname, $sort]) {
                            $groupRows[] = ['id' => $gid, 'course_id' => $c['id'], 'name' => $gname, 'capacity' => 320, 'sort_order' => $sort,
                                'created_by_user_id' => $this->uniUserId, 'created_at' => $now, 'updated_at' => $now];
                        }

                        // محاضرة
                        $lec = $this->findCell($used, [$doctor]);
                        $used[$lec] = true;
                        $this->markBusy($doctor, $lec);
                        [$d, $s] = array_map('intval', explode('-', $lec));
                        $sessRows[] = $this->session($c['id'], 'lecture', $d, $s, 'قاعة محاضرات ' . $f['code'] . '-' . $year, null, null, $doctor);

                        // سكشن/معمل (المجموعتين في نفس الوقت بمعيدين مختلفين وقاعات مختلفة)
                        $kind = in_array($key, ['dent', 'pt', 'med'], true) ? 'lab' : ($n % 2 === 0 ? 'section' : 'lab');
                        $sec = $this->findCell($used, [$ta1, $ta2]);
                        $used[$sec] = true;
                        $this->markBusy($ta1, $sec);
                        $this->markBusy($ta2, $sec);
                        [$d2, $s2] = array_map('intval', explode('-', $sec));
                        $room = $kind === 'lab' ? 'معمل ' : 'قاعة تطبيقات ';
                        $sessRows[] = $this->session($c['id'], $kind, $d2, $s2, $room . $f['code'] . '-' . $year . 'أ', 'مجموعة أ', $gA, $ta1);
                        $sessRows[] = $this->session($c['id'], $kind, $d2, $s2, $room . $f['code'] . '-' . $year . 'ب', 'مجموعة ب', $gB, $ta2 !== $ta1 ? $ta2 : $ta1);

                        // تكليفين
                        foreach ([1, 2] as $k) {
                            $due = $term0->copy()->addDays($k === 1 ? 28 + mt_rand(0, 6) : 63 + mt_rand(0, 6))->setTime(23, 59);
                            $assignRows[] = [
                                'id' => $asId++, 'course_id' => $c['id'], 'title' => ($k === 1 ? 'التكليف الأول' : 'التكليف الثاني') . ' — ' . $c['name_ar'],
                                'body' => 'حل المطلوب في ملف واحد وتسليمه قبل الموعد المحدد. التسليم المتأخر بيتخصم منه نسبة يومية. يمنع نقل الإجابات.',
                                'due_at' => $due->format('Y-m-d H:i:s'), 'max_score' => 100, 'weight' => null, 'allow_late' => 1,
                                'status' => 'published', 'publish_at' => $due->copy()->subDays(14)->format('Y-m-d H:i:s'),
                                'late_until' => $due->copy()->addDays(3)->format('Y-m-d H:i:s'), 'late_penalty_per_day' => 10, 'late_penalty_max' => 30,
                                'max_attempts' => 2, 'submission_type' => 'both', 'allowed_extensions' => 'pdf,docx,zip', 'max_file_mb' => 10,
                                'closed_at' => $due->copy()->addDays(3)->format('Y-m-d H:i:s'), 'grades_released' => 1,
                                'created_by_user_id' => null, 'created_at' => $now, 'updated_at' => $now,
                            ];
                        }
                    }
                }
            }
        }

        DemoKit::insertMany('course_staff', $staffRows);
        DemoKit::insertMany('course_groups', $groupRows);
        DemoKit::insertMany('course_sessions', $sessRows);
        DemoKit::insertMany('course_assignments', $assignRows);
        $this->command?->line('  • مجموعات: ' . count($groupRows) . ' | حصص الجدول: ' . count($sessRows) . ' | تكليفات: ' . count($assignRows));
    }

    private function session(int $courseId, string $kind, int $day, int $slot, string $room, ?string $label, ?int $groupId, int $staffId): array
    {
        return [
            'course_id' => $courseId, 'kind' => $kind, 'day_of_week' => $day, 'start_time' => self::SLOTS[$slot][0] . ':00',
            'end_time' => self::SLOTS[$slot][1] . ':00', 'room' => $room, 'group_label' => $label, 'group_id' => $groupId,
            'academic_staff_id' => $staffId, 'starts_on' => null, 'ends_on' => null, 'notes' => null,
            'created_by_user_id' => $this->uniUserId, 'created_at' => DemoKit::now(), 'updated_at' => DemoKit::now(),
        ];
    }

    /** يدوّر على فترة (يوم-فترة) فاضية للفرقة وكل المدرسين المطلوبين. @param array<string,bool> $used @param int[] $staff */
    private function findCell(array $used, array $staff): string
    {
        $cells = [];
        foreach (self::DAYS as $d) {
            foreach (array_keys(self::SLOTS) as $s) {
                $cells[] = $d . '-' . $s;
            }
        }
        for ($i = count($cells) - 1; $i > 0; $i--) {      // خلط ثابت (mt_rand متزرّع)
            $j = mt_rand(0, $i);
            [$cells[$i], $cells[$j]] = [$cells[$j], $cells[$i]];
        }
        foreach ($cells as $cell) {
            if (isset($used[$cell])) {
                continue;
            }
            foreach ($staff as $sid) {
                if (isset($this->busy[$sid][$cell])) {
                    continue 2;
                }
            }

            return $cell;
        }
        // مفيش خلية فاضية للكل: ناخد أول خلية الفرقة فاضية (نادر جدًا)
        foreach ($cells as $cell) {
            if (!isset($used[$cell])) {
                return $cell;
            }
        }

        return $cells[0];
    }

    private function markBusy(int $staffId, string $cell): void
    {
        $this->busy[$staffId][$cell] = true;
    }

    // ───────────────────────────── grade structures + components ─────────────────────────────

    private function seedGradeStructures(array $courses): void
    {
        $now = DemoKit::now();
        $cid = DemoKit::nextId('course_grade_components');
        $structs = $comps = [];
        // ids التكليفات بالترتيب (course_id => [id1, id2])
        $assign = [];
        foreach (DB::table('course_assignments')->orderBy('id')->get(['id', 'course_id']) as $a) {
            $assign[(int) $a->course_id][] = (int) $a->id;
        }

        foreach ($courses as $list) {
            foreach ($list as $c) {
                [$mid, $fin, $cw] = DemoKit::weighted([
                    '25,50,25' => 70, '20,50,30' => 20, '30,40,30' => 10,
                ]) === '25,50,25' ? [25, 50, 25] : (mt_rand(0, 1) ? [20, 50, 30] : [30, 40, 30]);
                $structs[] = ['course_id' => $c['id'], 'midterm_max' => $mid, 'final_max' => $fin, 'coursework_max' => $cw,
                    'final_min_pct' => $c['is_project'] ? null : 30, 'created_at' => $now, 'updated_at' => $now];

                $sort = 0;
                $comps[] = $this->comp($cid++, $c['id'], 'manual', 'midterm', null, 'امتحان منتصف الفصل', $mid, $mid, $sort++);
                if (isset($assign[$c['id']]) && count($assign[$c['id']]) === 2) {
                    $a1 = (int) round($cw * 0.4);
                    $a2 = (int) round($cw * 0.4);
                    $att = $cw - $a1 - $a2;
                    $comps[] = $this->comp($cid++, $c['id'], 'assignment', 'coursework', $assign[$c['id']][0], 'التكليف الأول', $a1, null, $sort++);
                    $comps[] = $this->comp($cid++, $c['id'], 'assignment', 'coursework', $assign[$c['id']][1], 'التكليف الثاني', $a2, null, $sort++);
                    $comps[] = $this->comp($cid++, $c['id'], 'attendance', 'coursework', null, 'الحضور والمشاركة', $att, null, $sort++);
                } else {
                    $comps[] = $this->comp($cid++, $c['id'], 'manual', 'coursework', null, 'أعمال الفصل', $cw, $cw, $sort++);
                }
                $comps[] = $this->comp($cid++, $c['id'], 'manual', 'final', null, 'الامتحان النهائي', $fin, $fin, $sort++);
            }
        }
        DemoKit::insertMany('course_grade_structures', $structs);
        DemoKit::insertMany('course_grade_components', $comps);

        // وزن التكليف = وزن مكوّنه من درجة المادة
        foreach ($comps as $r) {
            if ($r['kind'] === 'assignment' && $r['ref_id']) {
                DB::table('course_assignments')->where('id', $r['ref_id'])->update(DemoKit::filter('course_assignments', ['weight' => $r['weight'], 'max_score' => 100]));
            }
        }
        $this->command?->line('  • هياكل الدرجات: ' . count($structs) . ' | مكوّنات: ' . count($comps));
    }

    private function comp(int $id, int $courseId, string $kind, string $cat, ?int $ref, string $title, float|int $w, float|int|null $max, int $sort): array
    {
        return ['id' => $id, 'course_id' => $courseId, 'kind' => $kind, 'category' => $cat, 'ref_id' => $ref, 'title' => $title,
            'weight' => $w, 'max_score' => $max, 'sort' => $sort, 'created_at' => DemoKit::now(), 'updated_at' => DemoKit::now()];
    }

    // ───────────────────────────── prerequisites ─────────────────────────────

    private function seedPrerequisites(array $courses): void
    {
        $rows = [];
        $now = DemoKit::now();
        $special = [
            'CS1201' => 'CS1102', 'CS2101' => 'CS1201', 'CS2201' => 'CS2101', 'CS3101' => 'CS2103', 'CS3201' => 'CS3102', 'CS4102' => 'CS3201',
            'ENG1202' => 'ENG1102', 'ENG2102' => 'ENG1201', 'ENG2201' => 'ENG2101', 'ENG1201' => 'ENG1101',
            'MED1201' => 'MED1101', 'MED2101' => 'MED1204', 'DEN1201' => 'DEN1101', 'PT1201' => 'PT1101',
        ];
        foreach ($courses as $key => $list) {
            $byCode = [];
            foreach ($list as $c) {
                $byCode[$c['code']] = $c;
            }
            // "(2)" يتطلب "(1)" من نفس المادة
            foreach ($list as $c) {
                if (preg_match('/^(.*)\(([2-9])\)\s*$/u', $c['name_ar'], $m)) {
                    $base = trim($m[1]);
                    $prev = (int) $m[2] - 1;
                    foreach ($list as $p) {
                        if ($p['id'] !== $c['id'] && preg_match('/^(.*)\(' . $prev . '\)\s*$/u', $p['name_ar'], $pm) && trim($pm[1]) === $base) {
                            $rows[$c['id'] . '-' . $p['id']] = ['course_id' => $c['id'], 'prerequisite_course_id' => $p['id'], 'created_at' => $now, 'updated_at' => $now];
                        }
                    }
                }
            }
            foreach ($special as $code => $pre) {
                if (isset($byCode[$code], $byCode[$pre]) && $code !== $pre) {
                    $rows[$byCode[$code]['id'] . '-' . $byCode[$pre]['id']] = ['course_id' => $byCode[$code]['id'], 'prerequisite_course_id' => $byCode[$pre]['id'], 'created_at' => $now, 'updated_at' => $now];
                }
            }
        }
        DemoKit::insertMany('course_prerequisites', array_values($rows));
        $this->command?->line('  • متطلبات المواد: ' . count($rows));
    }

    // ───────────────────────────── calendar + timetable settings ─────────────────────────────

    private function seedCalendarAndSettings(array $facs): void
    {
        $now = DemoKit::now();
        $ev = [
            ['بداية الفصل الدراسي الأول 2026/2027', 'term', '2026-09-26', '2026-09-26', 'بداية الدراسة للفصل الأول.'],
            ['فترة تسجيل المواد (الفصل الأول)', 'registration', '2026-09-12', '2026-09-24', 'تسجيل المواد وسداد المصروفات.'],
            ['آخر موعد للحذف والإضافة', 'deadline', '2026-10-10', null, 'آخر يوم لحذف أو إضافة مادة بدون تقدير.'],
            ['إجازة عيد القوات المسلحة', 'holiday', '2026-10-06', null, null],
            ['امتحانات منتصف الفصل', 'exams', '2026-11-15', '2026-11-26', 'امتحانات الميدتيرم لكل الفرق.'],
            ['آخر موعد للانسحاب من المواد', 'deadline', '2026-12-17', null, 'بعده لا يجوز الانسحاب من المادة.'],
            ['إجازة رأس السنة الميلادية', 'holiday', '2027-01-01', null, null],
            ['إجازة عيد الميلاد المجيد', 'holiday', '2027-01-07', null, null],
            ['امتحانات نهاية الفصل الأول', 'exams', '2027-01-09', '2027-01-21', 'الامتحانات النهائية للفصل الأول.'],
            ['إعلان نتيجة الفصل الأول', 'deadline', '2027-02-04', null, 'إعلان النتائج واعتمادها.'],
            ['إجازة نصف العام', 'holiday', '2027-01-22', '2027-02-05', null],
            ['بداية الفصل الدراسي الثاني', 'term', '2027-02-06', null, null],
            ['التسجيل الصيفي', 'registration', '2027-06-10', '2027-06-20', 'تسجيل المواد في الفصل الصيفي.'],
        ];
        $rows = [];
        foreach ($ev as [$t, $k, $s, $e, $n]) {
            $rows[] = ['university_id' => $this->uniId, 'faculty_id' => null, 'title' => $t, 'kind' => $k, 'starts_on' => $s, 'ends_on' => $e,
                'note' => $n, 'created_by_user_id' => $this->uniUserId, 'created_at' => $now, 'updated_at' => $now];
        }
        foreach ($facs as $f) {
            $rows[] = ['university_id' => $this->uniId, 'faculty_id' => $f['id'], 'title' => 'يوم النشاط الطلابي - ' . $f['short'], 'kind' => 'other',
                'starts_on' => '2026-12-22', 'ends_on' => null, 'note' => 'فعاليات وأنشطة طلابية.', 'created_by_user_id' => $this->uniUserId,
                'created_at' => $now, 'updated_at' => $now];
            $rows[] = ['university_id' => $this->uniId, 'faculty_id' => $f['id'], 'title' => 'ملتقى التوظيف - ' . $f['short'], 'kind' => 'other',
                'starts_on' => '2026-12-29', 'ends_on' => null, 'note' => 'لقاء مع شركات التوظيف.', 'created_by_user_id' => $this->uniUserId,
                'created_at' => $now, 'updated_at' => $now];
        }
        DemoKit::insertMany('academic_calendar_events', $rows);

        if (DemoKit::has('timetable_settings') && !DB::table('timetable_settings')->where('scope_type', 'university')->where('scope_id', $this->uniId)->exists()) {
            DemoKit::insert('timetable_settings', [
                'scope_type' => 'university', 'scope_id' => $this->uniId, 'day_start' => '08:30', 'day_end' => '17:00',
                'study_days' => implode(',', self::DAYS), 'min_minutes' => 60, 'max_minutes' => 180, 'enforce_schedule' => 1,
                'updated_by_user_id' => $this->uniUserId, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $this->command?->line('  • أحداث التقويم: ' . count($rows));
    }
}
