<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * إعدادات الجدول (نافذة الدراسة اليومية + أيام الدراسة + مدة الحصة).
 *
 * الأولوية: config/timetable.php ← إعداد الجامعة ← إعداد الكلية (القيمة null بتورّث من الأعلى).
 * التعديل للجامعة والكلية فقط.
 */
class TimetableSettingsService
{
    private function ar(string $l): bool
    {
        return $l === 'ar';
    }

    private function fail(string $l, string $ar, string $en, int $code = 422): array
    {
        return ['success' => false, 'message' => $this->ar($l) ? $ar : $en, 'code' => $code];
    }

    private static function minutes(string $hm): int
    {
        [$h, $m] = array_map('intval', explode(':', substr($hm, 0, 5)));
        return $h * 60 + $m;
    }

    /** @return array{day_start:string,day_end:string,study_days:int[],min_minutes:int,max_minutes:int,slot_minutes:int} */
    public function effective(?int $facultyId, ?int $universityId): array
    {
        $out = [
            'day_start'    => (string) config('timetable.day_start', '09:00'),
            'day_end'      => (string) config('timetable.day_end', '15:00'),
            'study_days'   => array_map('intval', (array) config('timetable.study_days', [6, 7, 1, 2, 3, 4])),
            'min_minutes'  => (int) config('timetable.min_minutes', 30),
            'max_minutes'  => (int) config('timetable.max_minutes', 240),
            'slot_minutes' => (int) config('timetable.slot_minutes', 15),
        ];

        $rows = [];
        if ($universityId) {
            $rows[] = DB::table('timetable_settings')->where('scope_type', 'university')->where('scope_id', $universityId)->first();
        }
        if ($facultyId) {
            $rows[] = DB::table('timetable_settings')->where('scope_type', 'faculty')->where('scope_id', $facultyId)->first();
        }
        foreach ($rows as $r) {
            if (!$r) {
                continue;
            }
            foreach (['day_start', 'day_end'] as $k) {
                if ($r->{$k}) {
                    $out[$k] = substr($r->{$k}, 0, 5);
                }
            }
            if ($r->study_days) {
                $days = array_values(array_unique(array_filter(array_map('intval', explode(',', $r->study_days)), fn ($d) => $d >= 1 && $d <= 7)));
                if ($days) {
                    $out['study_days'] = $days;
                }
            }
            foreach (['min_minutes', 'max_minutes'] as $k) {
                if ($r->{$k}) {
                    $out[$k] = (int) $r->{$k};
                }
            }
        }
        return $out;
    }

    /** إعدادات الكلية اللي الكورس تابع لها (أو الجامعة لو المادة لكل الجامعة). */
    public function forCourse(object $course): array
    {
        return $this->effective($course->faculty_id ? (int) $course->faculty_id : null, (int) $course->university_id);
    }

    /** إعدادات المستخدم الحالي (للواجهة). */
    public function forScope(array $scope): array
    {
        return $this->effective($scope['facultyId'] ?? null, $scope['universityId'] ?? null);
    }

    /**
     * فحص الموعد مقابل الإعدادات: داخل نافذة الدراسة، يوم دراسة، مدة معقولة، ومضاعفات الـ slot.
     * @return array|null  null لو سليم
     */
    public function validateSlot(array $settings, int $day, string $start, string $end, string $l): ?array
    {
        if (!in_array($day, $settings['study_days'], true)) {
            return $this->fail($l, 'هذا اليوم خارج أيام الدراسة المحدّدة.', 'That day is outside the configured study days.');
        }
        $s = self::minutes($start);
        $e = self::minutes($end);
        $ws = self::minutes($settings['day_start']);
        $we = self::minutes($settings['day_end']);
        if ($s < $ws || $e > $we) {
            return $this->fail(
                $l,
                "يجب أن تكون الحصة داخل ساعات الدراسة ({$settings['day_start']} – {$settings['day_end']}).",
                "Sessions must fall inside study hours ({$settings['day_start']} – {$settings['day_end']})."
            );
        }
        $len = $e - $s;
        if ($len < $settings['min_minutes'] || $len > $settings['max_minutes']) {
            return $this->fail(
                $l,
                "يجب أن تكون مدة الحصة بين {$settings['min_minutes']} و{$settings['max_minutes']} دقيقة.",
                "A session must last between {$settings['min_minutes']} and {$settings['max_minutes']} minutes."
            );
        }
        $slot = max(1, (int) $settings['slot_minutes']);
        if ($s % $slot !== 0 || $e % $slot !== 0) {
            return $this->fail($l, "اختار وقت على مضاعفات {$slot} دقيقة.", "Pick times in {$slot}-minute steps.");
        }
        return null;
    }

    // ------------------------------------------------------------------ management

    private function level(array $scope): ?array
    {
        if (($scope['role'] ?? null) === 'university') {
            return ['university', (int) $scope['universityId']];
        }
        if (($scope['role'] ?? null) === 'faculty' && !empty($scope['facultyId'])) {
            return ['faculty', (int) $scope['facultyId']];
        }
        return null;
    }

    public function show(array $scope, string $l): array
    {
        $lv = $this->level($scope);
        $row = $lv ? DB::table('timetable_settings')->where('scope_type', $lv[0])->where('scope_id', $lv[1])->first() : null;
        return [
            'success' => true,
            'data'    => [
                'effective' => $this->forScope($scope),
                'own'       => $row ? [
                    'day_start'   => $row->day_start,
                    'day_end'     => $row->day_end,
                    'study_days'  => $row->study_days ? array_map('intval', explode(',', $row->study_days)) : null,
                    'min_minutes' => $row->min_minutes,
                    'max_minutes' => $row->max_minutes,
                ] : null,
                'can_edit'  => (bool) $lv,
                'level'     => $lv[0] ?? null,
            ],
        ];
    }

    public function save(array $scope, array $d, string $l): array
    {
        $lv = $this->level($scope);
        if (!$lv) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }

        $vals = [];
        foreach (['day_start', 'day_end'] as $k) {
            if (array_key_exists($k, $d)) {
                $vals[$k] = ($d[$k] === null || $d[$k] === '') ? null : substr((string) $d[$k], 0, 5);
            }
        }
        if (array_key_exists('study_days', $d)) {
            $days = $d['study_days'] === null ? [] : array_values(array_unique(array_filter(array_map('intval', (array) $d['study_days']), fn ($x) => $x >= 1 && $x <= 7)));
            sort($days);
            $vals['study_days'] = $days ? implode(',', $days) : null;
        }
        foreach (['min_minutes', 'max_minutes'] as $k) {
            if (array_key_exists($k, $d)) {
                $vals[$k] = ($d[$k] === null || $d[$k] === '') ? null : (int) $d[$k];
            }
        }

        // افحص الناتج الفعلي بعد الدمج قبل الحفظ.
        $existing = DB::table('timetable_settings')->where('scope_type', $lv[0])->where('scope_id', $lv[1])->first();
        $pick = fn (string $k, $default) => (array_key_exists($k, $vals) ? $vals[$k] : ($existing->{$k} ?? null)) ?: $default;
        $start = $pick('day_start', config('timetable.day_start'));
        $end = $pick('day_end', config('timetable.day_end'));
        if (self::minutes($end) <= self::minutes($start)) {
            return $this->fail($l, 'يجب أن تكون نهاية اليوم الدراسي بعد بدايته.', 'The end of the study day must be after its start.');
        }
        $min = $pick('min_minutes', config('timetable.min_minutes'));
        $max = $pick('max_minutes', config('timetable.max_minutes'));
        if ((int) $max < (int) $min) {
            return $this->fail($l, 'أقصى مدة أقل من أقل مدة.', 'Maximum duration is below the minimum.');
        }

        // ممنوع تضييق النافذة بحيث حصص موجودة تبقى بره (للجامعة: كل الجامعة، للكلية: مواد الكلية).
        $newStart = self::minutes($start);
        $newEnd = self::minutes($end);
        $days = array_key_exists('study_days', $vals)
            ? ($vals['study_days'] ? array_map('intval', explode(',', $vals['study_days'])) : (array) config('timetable.study_days'))
            : null;
        $q = DB::table('course_sessions as s')->join('courses as c', 'c.id', '=', 's.course_id');
        if ($lv[0] === 'university') {
            $q->where('c.university_id', $lv[1]);
        } else {
            $q->where('c.faculty_id', $lv[1]);
        }
        $outside = 0;
        foreach ($q->get(['s.day_of_week', 's.start_time', 's.end_time']) as $row) {
            $bad = self::minutes(substr($row->start_time, 0, 5)) < $newStart || self::minutes(substr($row->end_time, 0, 5)) > $newEnd
                || ($days !== null && !in_array((int) $row->day_of_week, $days, true));
            if ($bad) {
                $outside++;
            }
        }
        if ($outside > 0) {
            return $this->fail(
                $l,
                "توجد {$outside} حصة خارج الإعدادات الجديدة — عدّلها أو احذفها أولًا.",
                "{$outside} existing session(s) would fall outside the new settings — move or delete them first."
            );
        }

        $now = now();
        if ($existing) {
            DB::table('timetable_settings')->where('id', $existing->id)->update($vals + ['updated_by_user_id' => $scope['userId'], 'updated_at' => $now]);
        } else {
            DB::table('timetable_settings')->insert($vals + ['scope_type' => $lv[0], 'scope_id' => $lv[1], 'updated_by_user_id' => $scope['userId'], 'created_at' => $now, 'updated_at' => $now]);
        }

        return $this->show($scope, $l) + ['message' => $this->ar($l) ? 'تم حفظ إعدادات الجدول.' : 'Timetable settings saved.'];
    }
}
