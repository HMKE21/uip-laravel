<?php

namespace App\Services;

use App\Models\Course;
use App\Repositories\SettingRepository;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * الحضور والغياب بالـ QR + الموقع الجغرافي + جدول المحاضرات.
 *
 *  - الفتح / الإغلاق / التمديد / التعديل اليدوي / التقارير: لمديري المادة فقط (أستاذ المادة، الكلية، الجامعة) — CourseService::manageableCourse.
 *  - جلسة الحضور مرتبطة بحصة من جدول المحاضرات: لا يمكن فتحها قبل بداية الحصة (إلا ضمن مهلة early_open_minutes) ولا بعد نهايتها (+ grace).
 *    الحصة الإضافية/التعويضية لا تُفتح إلا بسبب مكتوب (kind = makeup). ولا يمكن للطالب تسجيل حضوره خارج وقت الحصة.
 *  - إذا لم يأخذ أستاذ المادة الحضور (لم تُفتح جلسة للحصة) ← تُسجَّل الحصة "لم تُعقد" مع السبب، ولا يُحتسب غياب على أي طالب.
 *    وكذلك إذا فُتحت الجلسة وأُغلقت دون أي حضور ← تُعتبر "لم تُعقد" (void) ولا يُحتسب غياب.
 *  - الحضور اليدوي: قائمة بجميع المسجّلين مع بياناتهم، تسجيل فردي / جماعي / للمحدَّدين / بالبحث، مع سبب إلزامي للعذر.
 *  - طلب العذر من الطالب + مراجعة أستاذ المادة (القبول ← "بعذر" ولا يدخل في نسبة الغياب).
 *  - سجل دائم (attendance_audit_logs) لكل حدث بما فيه المحاولات المرفوضة + تصدير CSV (تقرير / سجل / تحضير واحد / التدقيق).
 *  - الـ QR: رمز HMAC يتغيّر كل `qr_step_seconds`، ولا يُقبل إلا الحالي والسابق. جهاز واحد = طالب واحد في كل جلسة.
 *  - الحماية: حظر مؤقت للطالب بعد تكرار المحاولات المرفوضة في الجلسة نفسها.
 *  - الحرمان: نسبة الغياب = الغياب ÷ (الحصص المسجّلة دون الغياب بعذر) — الحدود في config/attendance.php.
 *
 * جميع الدوال تُرجع array: ['success' => bool, 'message' => ..., 'code' => ..., 'data' => ...].
 */
class CourseAttendanceService
{
    public const STATUSES = ['present', 'late', 'absent', 'excused'];

    /** الحالات المسموح بها في التعديل اليدوي (pending = إزالة التسجيل — وذلك أثناء فتح الجلسة فقط). */
    public const MARKABLE = ['present', 'late', 'absent', 'excused', 'pending'];

    private const DAYS_AR = [1 => 'الاثنين', 2 => 'الثلاثاء', 3 => 'الأربعاء', 4 => 'الخميس', 5 => 'الجمعة', 6 => 'السبت', 7 => 'الأحد'];
    private const DAYS_EN = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    /**
     * الإعدادات القابلة للتعديل من بوابة مدير النظام (جدول settings، المفتاح = 'attendance_' + الاسم).
     * القيمة الافتراضية من config/attendance.php (.env). type: int | float | bool.
     */
    public const SETTINGS = [
        'max_absence_percent'     => ['type' => 'float', 'min' => 1, 'max' => 100],
        'warn_absence_percent'    => ['type' => 'float', 'min' => 0, 'max' => 100],
        'default_minutes'         => ['type' => 'int', 'min' => 1, 'max' => 600],
        'max_minutes'             => ['type' => 'int', 'min' => 1, 'max' => 600],
        'late_after_minutes'      => ['type' => 'int', 'min' => 0, 'max' => 600],
        'qr_step_seconds'         => ['type' => 'int', 'min' => 10, 'max' => 120],
        'default_campus_radius_m' => ['type' => 'int', 'min' => 50, 'max' => 5000],
        'doctor_radius_m'         => ['type' => 'int', 'min' => 20, 'max' => 2000],
        'max_accuracy_m'          => ['type' => 'int', 'min' => 10, 'max' => 500],
        'geofence_enabled'        => ['type' => 'bool', 'min' => 0, 'max' => 1],
        'one_device_per_student'  => ['type' => 'bool', 'min' => 0, 'max' => 1],
        'early_open_minutes'      => ['type' => 'int', 'min' => 0, 'max' => 120],
        'grace_after_end_minutes' => ['type' => 'int', 'min' => 0, 'max' => 120],
        'require_schedule'        => ['type' => 'bool', 'min' => 0, 'max' => 1],
        'void_if_empty'           => ['type' => 'bool', 'min' => 0, 'max' => 1],
        'max_failed_attempts'     => ['type' => 'int', 'min' => 3, 'max' => 50],
        'edit_window_hours'       => ['type' => 'int', 'min' => 1, 'max' => 8760],
        'excuse_window_days'      => ['type' => 'int', 'min' => 0, 'max' => 90],
    ];

    /** الإعدادات التي تكون قيمتها الافتراضية true إذا لم توجد قيمة في config. */
    private const BOOL_DEFAULT_TRUE = ['geofence_enabled', 'one_device_per_student', 'require_schedule', 'void_if_empty'];

    private ?array $overrides = null;

    public function __construct(
        private CourseService $courses,
        private NotificationService $notifications,
        private SettingRepository $settings
    ) {
    }

    /** القيمة الفعلية للإعداد: تعديل مدير النظام إن وُجد، وإلا قيمة config/.env. */
    public function setting(string $k)
    {
        $def = self::SETTINGS[$k] ?? null;
        if ($this->overrides === null) {
            $this->overrides = [];
            try {
                foreach ($this->settings->allFor('global') as $key => $v) {
                    if (str_starts_with((string) $key, 'attendance_') && $v !== null && $v !== '') {
                        $this->overrides[substr((string) $key, 11)] = $v;
                    }
                }
            } catch (\Throwable $e) {
                // settings table unavailable: fall back to config
            }
        }
        $raw = $this->overrides[$k] ?? config('attendance.' . $k, in_array($k, self::BOOL_DEFAULT_TRUE, true) ? true : null);
        return match ($def['type'] ?? null) {
            'int' => (int) $raw,
            'float' => (float) $raw,
            'bool' => filter_var($raw, FILTER_VALIDATE_BOOLEAN),
            default => $raw,
        };
    }

    // ------------------------------------------------------------------ helpers

    private function ar(string $l): bool
    {
        return $l === 'ar';
    }

    private function fail(string $l, string $ar, string $en, int $code = 422): array
    {
        return ['success' => false, 'message' => $this->ar($l) ? $ar : $en, 'code' => $code];
    }

    private function ok($data = null, string $msg = 'OK'): array
    {
        return ['success' => true, 'message' => $msg, 'data' => $data];
    }

    private function isFail($v): bool
    {
        return is_array($v) && array_key_exists('success', $v);
    }

    /** المسافة بالمتر بين نقطتين (Haversine). */
    public static function distanceM(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000.0;
        $p1 = deg2rad($lat1);
        $p2 = deg2rad($lat2);
        $dp = $p2 - $p1;
        $dl = deg2rad($lng2 - $lng1);
        $a = sin($dp / 2) ** 2 + cos($p1) * cos($p2) * sin($dl / 2) ** 2;
        return 2 * $r * asin(min(1.0, sqrt($a)));
    }

    private function cfg(string $k)
    {
        return $this->setting($k);
    }

    private function dayName(int $n, string $l): string
    {
        return ($this->ar($l) ? self::DAYS_AR : self::DAYS_EN)[$n] ?? (string) $n;
    }

    // ------------------------------------------------------------------ time (التوقيت المحلي للمؤسسة)

    private function tz(): string
    {
        return (string) (config('attendance.timezone') ?: 'Africa/Cairo');
    }

    private function localNow(): Carbon
    {
        return Carbon::now($this->tz());
    }

    private function hm($t): string
    {
        return $t ? substr((string) $t, 0, 5) : '';
    }

    private function localAt(string $date, string $hhmm): Carbon
    {
        return Carbon::parse($date . ' ' . substr($hhmm, 0, 5) . ':00', $this->tz());
    }

    /** وقت مخزَّن في قاعدة البيانات (توقيت التطبيق) ← الوقت المحلي للمؤسسة بصيغة Y-m-d H:i. */
    private function loc($v): ?string
    {
        if (!$v) {
            return null;
        }
        try {
            return Carbon::parse((string) $v, (string) config('app.timezone', 'UTC'))->setTimezone($this->tz())->format('Y-m-d H:i');
        } catch (\Throwable $e) {
            return (string) $v;
        }
    }

    private function dbTime(Carbon $c): Carbon
    {
        return $c->copy()->setTimezone((string) config('app.timezone', 'UTC'));
    }

    private function slotRunsOn(object $s, Carbon $day): bool
    {
        if ((int) $s->day_of_week !== (int) $day->dayOfWeekIso) {
            return false;
        }
        $d = $day->toDateString();
        if (!empty($s->starts_on) && $d < substr((string) $s->starts_on, 0, 10)) {
            return false;
        }
        if (!empty($s->ends_on) && $d > substr((string) $s->ends_on, 0, 10)) {
            return false;
        }
        return true;
    }

    private function slotCreatedLocal(object $s): ?Carbon
    {
        if (empty($s->created_at)) {
            return null;
        }
        try {
            return Carbon::parse((string) $s->created_at, (string) config('app.timezone', 'UTC'))->setTimezone($this->tz());
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @return array{slot:object,start:Carbon,end:Carbon}|null أقرب حصة قادمة (بعد $from). */
    private function nextOccurrence($sessions, Carbon $from, int $days = 14): ?array
    {
        $best = null;
        for ($i = 0; $i <= $days; $i++) {
            $day = $from->copy()->startOfDay()->addDays($i);
            foreach ($sessions as $s) {
                if (!$this->slotRunsOn($s, $day)) {
                    continue;
                }
                $start = $this->localAt($day->toDateString(), $this->hm($s->start_time));
                if ($start->lte($from)) {
                    continue;
                }
                if ($best === null || $start->lt($best['start'])) {
                    $best = ['slot' => $s, 'start' => $start, 'end' => $this->localAt($day->toDateString(), $this->hm($s->end_time))];
                }
            }
        }
        return $best;
    }

    // ------------------------------------------------------------------ audit (السجل الدائم)

    private function ip(): ?string
    {
        try {
            return app()->bound('request') ? request()->ip() : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** سجل دائم: يُكتب فيه فقط (append-only). فشله لا يُعطّل العملية. */
    public function audit(string $action, array $a = []): void
    {
        try {
            DB::table('attendance_audit_logs')->insert([
                'course_id'     => $a['course_id'] ?? null,
                'window_id'     => $a['window_id'] ?? null,
                'student_id'    => $a['student_id'] ?? null,
                'actor_user_id' => $a['actor_user_id'] ?? null,
                'actor_role'    => $a['actor_role'] ?? null,
                'action'        => $action,
                'old_status'    => $a['old_status'] ?? null,
                'new_status'    => $a['new_status'] ?? null,
                'reason'        => isset($a['reason']) ? mb_substr((string) $a['reason'], 0, 300) : null,
                'meta'          => isset($a['meta']) ? json_encode($a['meta'], JSON_UNESCAPED_UNICODE) : null,
                'ip'            => $a['ip'] ?? $this->ip(),
                'created_at'    => now(),
            ]);
        } catch (\Throwable $e) {
            // التدقيق ليس شرطًا لنجاح العملية.
        }
    }

    private function actorAudit(array $scope, string $action, array $a = []): void
    {
        $this->audit($action, $a + ['actor_user_id' => $scope['userId'] ?? null, 'actor_role' => $scope['role'] ?? null]);
    }

    // ------------------------------------------------------------------ QR token

    private function step(): int
    {
        return max(10, (int) $this->cfg('qr_step_seconds'));
    }

    private function sign(object $w, int $slot): string
    {
        return substr(hash_hmac('sha256', $w->id . '|' . $slot, $w->secret . '|' . config('app.key')), 0, 20);
    }

    private function tokenFor(object $w, ?int $now = null): string
    {
        $slot = intdiv($now ?? time(), $this->step());
        return 'att.' . $w->id . '.' . $slot . '.' . $this->sign($w, $slot);
    }

    /** @return int|null window id إذا كان الرمز سليمًا وغير منتهٍ. */
    private function windowIdFromToken(string $token, ?object &$window): ?int
    {
        $window = null;
        $p = explode('.', trim($token));
        if (count($p) !== 4 || $p[0] !== 'att' || !ctype_digit($p[1]) || !ctype_digit($p[2])) {
            return null;
        }
        $w = DB::table('attendance_windows')->where('id', (int) $p[1])->first();
        if (!$w) {
            return null;
        }
        $slot = (int) $p[2];
        $cur = intdiv(time(), $this->step());
        if ($slot > $cur || $slot < $cur - 1) {
            return null;
        }
        if (!hash_equals($this->sign($w, $slot), $p[3])) {
            return null;
        }
        $window = $w;
        return (int) $w->id;
    }

    // ------------------------------------------------------------------ stats / sweeping

    /** يغلق أي جلسة حضور انتهى وقتها (ويسجّل الغياب، أو يعتبرها "لم تُعقد" إذا كانت فارغة). */
    public function sweep(?int $courseId = null): void
    {
        $q = DB::table('attendance_windows')->where('status', 'open')->where('closes_at', '<=', now());
        if ($courseId) {
            $q->where('course_id', $courseId);
        }
        foreach ($q->get() as $w) {
            $this->closeNow($w, null, false, 'auto');
        }
    }

    /**
     * حصص الجدول التي انقضى وقتها (+ grace) ولم تُفتح لها جلسة ← تُسجَّل "لم تُعقد" (دون غياب على أحد).
     * تفحص آخر ٣٠ يومًا بحد أقصى، وابتداءً من تاريخ إنشاء الحصة في الجدول.
     */
    public function recordMissed(int $courseId, bool $force = false): void
    {
        try {
            // تُستدعى مع كل طلب من الطالب أو أستاذ المادة ← تكفي مرة كل ٤٥ ثانية للمادة (إلا عند force).
            if (!$force && !Cache::add('att_missed_' . $courseId, 1, 45)) {
                return;
            }
            $sessions = DB::table('course_sessions')->where('course_id', $courseId)->get();
            if ($sessions->isEmpty()) {
                return;
            }
            $now = $this->localNow();
            $grace = (int) $this->cfg('grace_after_end_minutes');
            $from = $now->copy()->subDays(30)->startOfDay();

            $have = [];
            foreach (DB::table('attendance_windows')->where('course_id', $courseId)->whereNotNull('course_session_id')->get(['course_session_id', 'session_date']) as $w) {
                $have[$w->course_session_id . '|' . substr((string) $w->session_date, 0, 10)] = true;
            }
            foreach (DB::table('attendance_session_outcomes')->where('course_id', $courseId)->get(['course_session_id', 'session_date']) as $o) {
                $have[$o->course_session_id . '|' . substr((string) $o->session_date, 0, 10)] = true;
            }

            $rows = [];
            $stamp = now();
            for ($day = $from->copy(); $day->lte($now); $day->addDay()) {
                foreach ($sessions as $s) {
                    if (!$this->slotRunsOn($s, $day)) {
                        continue;
                    }
                    $date = $day->toDateString();
                    if (isset($have[$s->id . '|' . $date])) {
                        continue;
                    }
                    $end = $this->localAt($date, $this->hm($s->end_time));
                    if ($end->copy()->addMinutes($grace)->gt($now)) {
                        continue;
                    }
                    $created = $this->slotCreatedLocal($s);
                    if ($created && $end->lte($created)) {
                        continue;
                    }
                    $rows[] = [
                        'course_id' => $courseId, 'course_session_id' => (int) $s->id, 'session_date' => $date,
                        'slot_start' => $this->hm($s->start_time), 'slot_end' => $this->hm($s->end_time),
                        'status' => 'not_held', 'reason' => null, 'auto' => 1, 'created_at' => $stamp, 'updated_at' => $stamp,
                    ];
                }
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('attendance_session_outcomes')->insertOrIgnore($chunk);
            }
        } catch (\Throwable $e) {
            // best-effort
        }
    }

    /** @return array<int, array{total:int,present:int,late:int,absent:int,excused:int}> student_id => counts (دون الجلسات الملغاة) */
    public function counts(int $courseId, ?array $studentIds = null, ?string $from = null, ?string $to = null): array
    {
        $q = DB::table('attendance_records as r')->join('attendance_windows as w', 'w.id', '=', 'r.window_id')
            ->where('r.course_id', $courseId)->whereNull('w.voided_at')
            ->select('r.student_id', 'r.status', DB::raw('COUNT(*) as n'))->groupBy('r.student_id', 'r.status');
        if ($studentIds !== null) {
            $q->whereIn('r.student_id', $studentIds ?: [0]);
        }
        if ($from) {
            $q->where('w.opens_at', '>=', $this->dbTime(Carbon::parse($from, $this->tz())->startOfDay()));
        }
        if ($to) {
            $q->where('w.opens_at', '<=', $this->dbTime(Carbon::parse($to, $this->tz())->endOfDay()));
        }
        $out = [];
        foreach ($q->get() as $r) {
            $o = &$out[(int) $r->student_id];
            $o ??= ['total' => 0, 'present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
            $o[$r->status] = (int) $r->n;
            $o['total'] += (int) $r->n;
            unset($o);
        }
        return $out;
    }

    /** @return array{percent_absent: float, state: string, counted:int} */
    public function standing(?array $c): array
    {
        $c ??= ['total' => 0, 'present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
        $counted = $c['total'] - $c['excused'];
        $pct = $counted > 0 ? round($c['absent'] / $counted * 100, 1) : 0.0;
        $state = 'ok';
        if ($counted > 0 && $pct >= (float) $this->cfg('max_absence_percent')) {
            $state = 'deprived';
        } elseif ($counted > 0 && $pct >= (float) $this->cfg('warn_absence_percent')) {
            $state = 'warning';
        }
        return ['percent_absent' => $pct, 'percent_attended' => $counted > 0 ? round(100 - $pct, 1) : null, 'state' => $state, 'counted' => $counted];
    }

    private function enrolledStudents(int $courseId, ?int $groupId = null)
    {
        $q = DB::table('course_enrollments as e')
            ->join('students as s', 's.id', '=', 'e.student_id')
            ->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->where('e.course_id', $courseId);
        if ($groupId) {
            $q->where('e.group_id', $groupId);
        }
        return $q->select('s.id', 's.user_id', 's.student_number', 's.academic_year', 's.department', 'u.full_name', 'u.email', 'u.phone', 'e.group_id')
            ->orderBy('u.full_name')->get();
    }

    /** @return int[] */
    private function enrolledIds(int $courseId, ?int $groupId = null): array
    {
        $q = DB::table('course_enrollments')->where('course_id', $courseId);
        if ($groupId) {
            $q->where('group_id', $groupId);
        }
        return $q->pluck('student_id')->map(fn ($v) => (int) $v)->all();
    }

    private function isEnrolledFor(object $w, int $studentId): bool
    {
        $q = DB::table('course_enrollments')->where('course_id', $w->course_id)->where('student_id', $studentId);
        if (!empty($w->group_id)) {
            $q->where('group_id', (int) $w->group_id);
        }
        return $q->exists();
    }

    /** @return array<int,string> group_id => name */
    private function groupNames(int $courseId): array
    {
        try {
            return DB::table('course_groups')->where('course_id', $courseId)->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function courseLabel(Course $c): string
    {
        return $c->code . ' — ' . ($c->name_ar ?: $c->name_en);
    }

    private function courseBrief(Course $c): array
    {
        return ['id' => (int) $c->id, 'code' => $c->code, 'name' => $c->name_ar ?: $c->name_en];
    }

    // ------------------------------------------------------------------ windows (managers)

    /**
     * هل توجد جلسة مفتوحة تتعارض مع الجلسة الجديدة؟ يمكن فتح جلستين لمجموعتين مختلفتين (معمل/سكشن)
     * في الوقت نفسه؛ وفيما عدا ذلك لا تُفتح للمادة إلا جلسة واحدة.
     */
    private function conflictingOpenWindow(int $courseId, ?int $groupId, ?int $exceptId = null): ?object
    {
        $q = DB::table('attendance_windows')->where('course_id', $courseId)->where('status', 'open')->where('closes_at', '>', now());
        if ($exceptId) {
            $q->where('id', '!=', $exceptId);
        }
        foreach ($q->get() as $o) {
            $og = $o->group_id ? (int) $o->group_id : null;
            if ($og === null || $groupId === null || $og === $groupId) {
                return $o;
            }
        }
        return null;
    }

    /** @return array{0:object,1:Course}|array fail */
    private function managedWindow(array $scope, $wid, string $l)
    {
        $w = DB::table('attendance_windows')->where('id', (int) $wid)->first();
        if (!$w) {
            return $this->fail($l, 'جلسة الحضور غير موجودة.', 'Attendance session not found.', 404);
        }
        $c = $this->courses->manageableCourse($scope, $w->course_id, $l);
        if (is_array($c)) {
            return $c;
        }
        return [$w, $c];
    }

    private function campusFor(Course $c, array $scope): ?object
    {
        $fid = $c->faculty_id ?: ($scope['facultyId'] ?? null);
        if (!$fid) {
            return null;
        }
        $f = DB::table('faculties')->where('id', $fid)->first();
        if (!$f || $f->campus_lat === null || $f->campus_lng === null) {
            return null;
        }
        return (object) [
            'lat' => (float) $f->campus_lat,
            'lng' => (float) $f->campus_lng,
            'radius' => (int) ($f->campus_radius_m ?: $this->cfg('default_campus_radius_m')),
        ];
    }

    /** يعدّل أستاذ المادة خلال edit_window_hours فقط من نهاية الجلسة؛ أما الكلية والجامعة فدائمًا. */
    private function editableUntil(array $scope, object $w): ?string
    {
        if ($w->status === 'open') {
            return null;
        }
        if (in_array($scope['role'] ?? '', ['university', 'faculty'], true)) {
            return null;
        }
        $ref = $w->closed_at ?: $w->closes_at;
        return $this->loc(date('Y-m-d H:i:s', strtotime((string) $ref) + 3600 * (int) $this->cfg('edit_window_hours')));
    }

    private function canEditWindow(array $scope, object $w): bool
    {
        if ($w->status === 'open' && strtotime((string) $w->closes_at) > time()) {
            return true;
        }
        if (in_array($scope['role'] ?? '', ['university', 'faculty'], true)) {
            return true;
        }
        $ref = $w->closed_at ?: $w->closes_at;
        return strtotime((string) $ref) + 3600 * (int) $this->cfg('edit_window_hours') > time();
    }

    /**
     * يحدد الحصة التي ستُفتح لها جلسة الحضور الآن (من جدول المحاضرات).
     *
     * @return array{slot:?object,start:?Carbon,end:?Carbon}|array fail
     */
    private function resolveSlot(int $courseId, $sessionId, Carbon $now, string $l)
    {
        $sessions = DB::table('course_sessions')->where('course_id', $courseId)->get();
        if ($sessions->isEmpty()) {
            if ($this->cfg('require_schedule')) {
                return $this->fail(
                    $l,
                    'لا يوجد جدول محاضرات لهذه المادة. يجب إضافة حصصها إلى الجدول أولًا حتى تُفتح جلسة الحضور في وقتها (أو افتح حصة تعويضية بسبب مكتوب).',
                    'This course has no timetable. Add its sessions to the timetable first so attendance can open at the right time (or open a make-up session with a reason).',
                    422
                );
            }
            return ['slot' => null, 'start' => null, 'end' => null];
        }

        $sid = $sessionId ? (int) $sessionId : 0;
        if ($sid && !$sessions->contains(fn ($s) => (int) $s->id === $sid)) {
            return $this->fail($l, 'هذه الحصة لا تتبع المادة.', 'That timetable session does not belong to this course.');
        }

        $early = (int) $this->cfg('early_open_minutes');
        $grace = (int) $this->cfg('grace_after_end_minutes');
        $date = $now->toDateString();
        $cands = [];
        foreach ($sessions as $s) {
            if ($sid && (int) $s->id !== $sid) {
                continue;
            }
            if (!$this->slotRunsOn($s, $now)) {
                continue;
            }
            $start = $this->localAt($date, $this->hm($s->start_time));
            $end = $this->localAt($date, $this->hm($s->end_time));
            if ($now->lt($start->copy()->subMinutes($early)) || $now->gt($end->copy()->addMinutes($grace))) {
                continue;
            }
            $cands[] = ['slot' => $s, 'start' => $start, 'end' => $end];
        }
        if ($cands) {
            usort($cands, fn ($a, $b) => abs($now->timestamp - $a['start']->timestamp) <=> abs($now->timestamp - $b['start']->timestamp));
            return $cands[0];
        }

        // لا توجد حصة الآن ← رسالة توضح موعد أقرب حصة.
        $pool = $sid ? $sessions->filter(fn ($s) => (int) $s->id === $sid) : $sessions;
        $next = $this->nextOccurrence($pool, $now);
        if ($next) {
            $opensAt = $next['start']->copy()->subMinutes($early);
            $when = $this->dayName((int) $next['slot']->day_of_week, 'ar') . ' ' . $next['start']->format('Y-m-d') . ' ' . $next['start']->format('H:i') . '–' . $next['end']->format('H:i');
            $whenEn = $this->dayName((int) $next['slot']->day_of_week, 'en') . ' ' . $next['start']->format('Y-m-d') . ' ' . $next['start']->format('H:i') . '–' . $next['end']->format('H:i');
            return $this->fail(
                $l,
                'لا يمكن فتح جلسة الحضور الآن — لا توجد حصة للمادة في هذا الوقت. أقرب حصة: ' . $when . '، ويمكن فتح الجلسة ابتداءً من ' . $opensAt->format('H:i') . '.',
                'Attendance cannot be opened now — the course has no session at this time. Next session: ' . $whenEn . '; attendance opens from ' . $opensAt->format('H:i') . '.',
                403
            );
        }
        return $this->fail(
            $l,
            'لا يمكن فتح جلسة الحضور الآن — لا توجد حصة قادمة للمادة في الجدول.',
            'Attendance cannot be opened now — the course has no upcoming session in the timetable.',
            403
        );
    }

    /** فتح جلسة حضور. $d: session_id?, minutes?, mode? (qr|manual), kind? (regular|makeup), reason?, lat?, lng?, accuracy?, title? */
    public function open(array $scope, $courseId, array $d, string $l): array
    {
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        $cid = (int) $c->id;
        $this->sweep($cid);
        $this->recordMissed($cid, true);

        $mode = ($d['mode'] ?? 'qr') === 'manual' ? 'manual' : 'qr';
        $kind = ($d['kind'] ?? 'regular') === 'makeup' ? 'makeup' : 'regular';
        $now = $this->localNow();
        $slot = null;
        $start = null;
        $end = null;
        $groupId = null;
        $makeupReason = null;
        $sessionDate = $now->toDateString();

        if ($kind === 'makeup') {
            $makeupReason = trim((string) ($d['reason'] ?? ''));
            if (mb_strlen($makeupReason) < 5) {
                return $this->fail($l, 'تتطلب الحصة التعويضية سببًا مكتوبًا (٥ أحرف على الأقل).', 'A make-up session needs a written reason (at least 5 characters).');
            }
            $makeupReason = mb_substr($makeupReason, 0, 300);
            if (!empty($d['group_id'])) {
                $gid = (int) $d['group_id'];
                if (!DB::table('course_groups')->where('id', $gid)->where('course_id', $cid)->exists()) {
                    return $this->fail($l, 'هذه المجموعة لا تتبع المادة.', 'That group does not belong to this course.');
                }
                $groupId = $gid;
            }
        } else {
            $res = $this->resolveSlot($cid, $d['session_id'] ?? null, $now, $l);
            if ($this->isFail($res)) {
                return $res;
            }
            $slot = $res['slot'];
            $start = $res['start'];
            $end = $res['end'];
            if ($slot) {
                $groupId = $slot->group_id ? (int) $slot->group_id : null;
                $dup = DB::table('attendance_windows')->where('course_session_id', $slot->id)->where('session_date', $sessionDate)->first();
                if ($dup) {
                    return $this->fail(
                        $l,
                        'فُتحت جلسة حضور لهذه الحصة اليوم بالفعل. لاستكمالها استخدم "إعادة الفتح" أو عدّل الحضور يدويًا من السجل.',
                        'Attendance was already opened for this session today. Use "Reopen" or edit it manually from the log.',
                        409
                    );
                }
                $out = DB::table('attendance_session_outcomes')->where('course_session_id', $slot->id)->where('session_date', $sessionDate)->first();
                if ($out && in_array($out->status, ['cancelled', 'holiday'], true)) {
                    return $this->fail(
                        $l,
                        'هذه الحصة مسجّلة على أنها ' . ($out->status === 'holiday' ? 'إجازة' : 'ملغاة') . ($out->reason ? ' (' . $out->reason . ')' : '') . '.',
                        'This session is marked as ' . $out->status . ($out->reason ? ' (' . $out->reason . ')' : '') . '.',
                        409
                    );
                }
            }
        }

        if ($this->conflictingOpenWindow($cid, $groupId)) {
            return $this->fail($l, 'توجد جلسة حضور مفتوحة بالفعل لهذه المادة. أغلقها أولًا.', 'An attendance session is already open for this course.', 409);
        }

        // ---- الموقع (للـ QR فقط؛ الحضور اليدوي لا يحتاج إلى موقع)
        $lowAccuracy = false;
        $hasLoc = false;
        $campus = $this->campusFor($c, $scope);
        if ($mode === 'qr') {
            $hasLoc = isset($d['lat'], $d['lng']) && $d['lat'] !== null && $d['lng'] !== null;
            if ($this->cfg('geofence_enabled') && !$hasLoc && !$campus) {
                return $this->fail(
                    $l,
                    'لا يوجد موقع مرجعي: فعّل خدمة الموقع على جهازك لربط الجلسة بمكانك، أو اطلب من الكلية تحديد موقعها.',
                    'No reference location: allow location access so attendance can be tied to where you are, or ask the faculty to set its campus location.'
                );
            }
            if ($hasLoc) {
                $acc = isset($d['accuracy']) ? (int) round((float) $d['accuracy']) : null;
                if ($acc !== null && $acc > (int) $this->cfg('max_accuracy_m')) {
                    if (!$campus) {
                        return $this->fail($l, 'دقة الموقع ضعيفة (' . $acc . 'م) ولا يوجد موقع مسجّل للكلية. افتح الجلسة من هاتف مزوّد بـ GPS في مكان مكشوف، أو اطلب من الكلية تحديد موقعها.', 'Location accuracy is too low (' . $acc . ' m) and the faculty has no campus location set. Open from a phone with GPS, or ask the faculty to set its campus location.');
                    }
                    $lowAccuracy = true;
                    $hasLoc = false;
                }
            }
            if ($hasLoc && $campus && $this->cfg('geofence_enabled')) {
                $dist = self::distanceM((float) $d['lat'], (float) $d['lng'], $campus->lat, $campus->lng);
                if ($dist > $campus->radius + 100) {
                    return $this->fail($l, 'موقعك الحالي بعيد عن الكلية (' . (int) $dist . 'م) — لا يمكنك فتح جلسة حضور من هنا.', 'You are too far from the campus (' . (int) $dist . ' m) to open attendance.', 403);
                }
            }
        }

        $minutes = (int) ($d['minutes'] ?? $this->cfg('default_minutes'));
        $minutes = max(1, min($minutes, (int) $this->cfg('max_minutes')));
        $nowDb = now();
        $closes = $nowDb->copy()->addMinutes($minutes);
        if ($end) {
            $cap = $this->dbTime($end->copy()->addMinutes((int) $this->cfg('grace_after_end_minutes')));
            if ($closes->gt($cap)) {
                $closes = $cap;
            }
        }
        if ($closes->lte($nowDb)) {
            return $this->fail($l, 'انتهى وقت الحصة.', 'The session time is over.', 403);
        }

        $title = isset($d['title']) ? mb_substr(trim((string) $d['title']), 0, 200) : null;
        $id = DB::table('attendance_windows')->insertGetId([
            'course_id'          => $cid,
            'course_session_id'  => $slot ? (int) $slot->id : null,
            'opened_by_user_id'  => $scope['userId'],
            'secret'             => Str::random(48),
            'opens_at'           => $nowDb,
            'closes_at'          => $closes,
            'status'             => 'open',
            'lat'                => $hasLoc ? round((float) $d['lat'], 7) : null,
            'lng'                => $hasLoc ? round((float) $d['lng'], 7) : null,
            'accuracy_m'         => $hasLoc && isset($d['accuracy']) ? (int) round((float) $d['accuracy']) : null,
            'radius_m'           => $hasLoc ? (int) $this->cfg('doctor_radius_m') : null,
            'title'              => $title ?: null,
            'session_date'       => $sessionDate,
            'slot_start'         => $start ? $start->format('H:i') : null,
            'slot_end'           => $end ? $end->format('H:i') : null,
            'kind'               => $kind,
            'mode'               => $mode,
            'group_id'           => $groupId,
            'makeup_reason'      => $makeupReason,
            'created_at'         => $nowDb,
            'updated_at'         => $nowDb,
        ]);

        $this->actorAudit($scope, 'window_open', [
            'course_id' => $cid, 'window_id' => $id, 'reason' => $makeupReason,
            'meta' => ['mode' => $mode, 'kind' => $kind, 'session_id' => $slot ? (int) $slot->id : null, 'slot' => $start ? $start->format('H:i') . '-' . $end->format('H:i') : null, 'minutes' => $minutes, 'has_location' => $hasLoc, 'low_accuracy' => $lowAccuracy],
        ]);

        if ($mode === 'qr') {
            $this->notifyOpen($c, $groupId);
        }
        $msg = $mode === 'manual' ? 'تم فتح جلسة الحضور اليدوي.' : 'تم فتح جلسة الحضور.';
        if ($lowAccuracy) {
            $msg = 'تم فتح جلسة الحضور. دقة موقعك ضعيفة، لذا سُجّلت الجلسة بنطاق الكلية فقط (دون نقطة مرجعية حولك).';
        }
        return $this->detail($scope, $id, $l, $msg);
    }

    private function notifyOpen(Course $c, ?int $groupId = null): void
    {
        try {
            $q = DB::table('course_enrollments as e')->join('students as s', 's.id', '=', 'e.student_id')
                ->where('e.course_id', $c->id)->whereNotNull('s.user_id');
            if ($groupId) {
                $q->where('e.group_id', $groupId);
            }
            foreach ($q->pluck('s.user_id') as $uid) {
                $this->notifications->notify((int) $uid, 'course_attendance', 'جلسة الحضور مفتوحة: ' . $this->courseLabel($c), 'امسح رمز QR من شاشة أستاذ المادة أثناء وجودك داخل الكلية.', '/student/attendance', 'high');
            }
        } catch (\Throwable $e) {
            // الإشعار ليس شرطًا لنجاح العملية.
        }
    }

    private function presentWindow(object $w, Course $c, array $extra = []): array
    {
        $open = $w->status === 'open' && strtotime((string) $w->closes_at) > time();
        $groups = $w->group_id ? $this->groupNames((int) $c->id) : [];
        return array_merge([
            'id'            => (int) $w->id,
            'course_id'     => (int) $w->course_id,
            'course'        => $this->courseBrief($c),
            'session_id'    => $w->course_session_id ? (int) $w->course_session_id : null,
            'title'         => $w->title,
            'status'        => $open ? 'open' : 'closed',
            'mode'          => $w->mode ?? 'qr',
            'kind'          => $w->kind ?? 'regular',
            'makeup_reason' => $w->makeup_reason ?? null,
            'session_date'  => $w->session_date ? substr((string) $w->session_date, 0, 10) : null,
            'slot_start'    => $w->slot_start ?? null,
            'slot_end'      => $w->slot_end ?? null,
            'group_id'      => $w->group_id ? (int) $w->group_id : null,
            'group_name'    => $w->group_id ? ($groups[(int) $w->group_id] ?? null) : null,
            'voided'        => !empty($w->voided_at),
            'void_reason'   => $w->void_reason ?? null,
            'opens_at'      => $w->opens_at,
            'closes_at'     => $w->closes_at,
            'closed_at'     => $w->closed_at,
            'opens_local'   => $this->loc($w->opens_at),
            'closes_local'  => $this->loc($w->closes_at),
            'closed_local'  => $this->loc($w->closed_at),
            'closes_in_s'   => $open ? max(0, strtotime((string) $w->closes_at) - time()) : 0,
            'extended_count' => (int) ($w->extended_count ?? 0),
            'has_location'  => $w->lat !== null,
            'radius_m'      => $w->radius_m ? (int) $w->radius_m : null,
        ], $extra);
    }

    public function detail(array $scope, $wid, string $l, string $msg = 'OK'): array
    {
        $m = $this->managedWindow($scope, $wid, $l);
        if ($this->isFail($m)) {
            return $m;
        }
        [$w, $c] = $m;
        $this->sweep((int) $c->id);
        $w = DB::table('attendance_windows')->where('id', $w->id)->first();

        $recs = DB::table('attendance_records')->where('window_id', $w->id)->get()->keyBy('student_id');
        $groups = $this->groupNames((int) $c->id);
        $rows = [];
        foreach ($this->enrolledStudents((int) $c->id, $w->group_id ? (int) $w->group_id : null) as $s) {
            $r = $recs->get($s->id);
            $rows[] = [
                'student_id'     => (int) $s->id,
                'student_number' => $s->student_number,
                'full_name'      => $s->full_name,
                'email'          => $s->email,
                'phone'          => $s->phone,
                'academic_year'  => $s->academic_year !== null ? (int) $s->academic_year : null,
                'department'     => $s->department,
                'group_id'       => $s->group_id ? (int) $s->group_id : null,
                'group_name'     => $s->group_id ? ($groups[(int) $s->group_id] ?? null) : null,
                'status'         => $r->status ?? null,           // null = لم يسجّل حضوره بعد (الجلسة مفتوحة)
                'method'         => $r->method ?? null,
                'checked_at'     => $r->checked_at ?? null,
                'checked_local'  => $r ? $this->loc($r->checked_at) : null,
                'distance_m'     => $r && $r->distance_campus_m !== null ? (int) $r->distance_campus_m : ($r && $r->distance_doctor_m !== null ? (int) $r->distance_doctor_m : null),
                'reason'         => $r->reason ?? null,
                'note'           => $r->note ?? null,
                'excuse_status'  => $r->excuse_status ?? null,
                'excuse_text'    => $r->excuse_text ?? null,
            ];
        }
        $summary = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0, 'pending' => 0, 'total' => count($rows)];
        foreach ($rows as $r) {
            $summary[$r['status'] ?? 'pending']++;
        }
        return $this->ok($this->presentWindow($w, $c, [
            'summary'        => $summary,
            'students'       => $rows,
            'can_edit'       => $this->canEditWindow($scope, $w),
            'editable_until' => $this->editableUntil($scope, $w),
            'server_now'     => time(),
        ]), $msg);
    }

    /** سجل جلسات الحضور + الحصص التي لم تنعقد (لم تُعقد / ملغاة / إجازة). */
    public function listWindows(array $scope, $courseId, string $l): array
    {
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        $cid = (int) $c->id;
        $this->sweep($cid);
        $this->recordMissed($cid, true);
        $counts = DB::table('attendance_records')->where('course_id', $cid)
            ->select('window_id', 'status', DB::raw('COUNT(*) as n'))->groupBy('window_id', 'status')->get();
        $by = [];
        foreach ($counts as $r) {
            $by[(int) $r->window_id][$r->status] = (int) $r->n;
        }
        $windows = [];
        foreach (DB::table('attendance_windows')->where('course_id', $cid)->orderByDesc('id')->limit(200)->get() as $w) {
            $windows[] = $this->presentWindow($w, $c, ['summary' => $by[(int) $w->id] ?? []]);
        }
        $groups = $this->groupNames($cid);
        $outcomes = [];
        $q = DB::table('attendance_session_outcomes as o')->leftJoin('course_sessions as s', 's.id', '=', 'o.course_session_id')
            ->where('o.course_id', $cid)->orderByDesc('o.session_date')->orderByDesc('o.slot_start')->limit(200)
            ->get(['o.id', 'o.course_session_id', 'o.session_date', 'o.slot_start', 'o.slot_end', 'o.status', 'o.reason', 'o.auto', 's.room', 's.group_id', 's.day_of_week']);
        foreach ($q as $o) {
            $outcomes[] = [
                'id' => (int) $o->id, 'session_id' => (int) $o->course_session_id, 'date' => substr((string) $o->session_date, 0, 10),
                'day_of_week' => $o->day_of_week ? (int) $o->day_of_week : null, 'start' => $o->slot_start, 'end' => $o->slot_end,
                'status' => $o->status, 'reason' => $o->reason, 'auto' => (bool) $o->auto, 'room' => $o->room,
                'group_name' => $o->group_id ? ($groups[(int) $o->group_id] ?? null) : null,
            ];
        }
        return $this->ok(['windows' => $windows, 'outcomes' => $outcomes]);
    }

    /** @return array<string,mixed> بيانات حصة في يوم محدد مع حالتها (لأستاذ المادة وللطالب). */
    private function occurrenceRow(object $s, string $date, array $wmap, array $omap, array $groups, array $counts, Carbon $now, int $early, int $grace): array
    {
        $start = $this->localAt($date, $this->hm($s->start_time));
        $end = $this->localAt($date, $this->hm($s->end_time));
        $key = $s->id . '|' . $date;
        $w = $wmap[$key] ?? null;
        $o = $omap[$key] ?? null;
        $openFrom = $start->copy()->subMinutes($early);
        $openUntil = $end->copy()->addMinutes($grace);

        $state = 'upcoming';
        $canOpen = false;
        $canReopen = false;
        $opensIn = null;
        if ($o && in_array($o->status, ['cancelled', 'holiday'], true) && !$w) {
            $state = $o->status;
        } elseif ($w) {
            if ($w->status === 'open' && strtotime((string) $w->closes_at) > time()) {
                $state = 'live';
            } elseif (!empty($w->voided_at)) {
                $state = 'voided';
            } else {
                $state = 'closed';
            }
            if ($state !== 'live' && $now->gte($openFrom) && $now->lte($openUntil)) {
                $canReopen = true;
            }
        } elseif ($now->lt($openFrom)) {
            $state = 'upcoming';
            $opensIn = max(0, $openFrom->timestamp - $now->timestamp);
        } elseif ($now->lte($openUntil)) {
            $state = 'ready';
            $canOpen = true;
        } else {
            $state = 'not_held';
        }

        $gid = $s->group_id ? (int) $s->group_id : null;
        return [
            'session_id'    => (int) $s->id,
            'date'          => $date,
            'day_of_week'   => (int) $s->day_of_week,
            'slot_kind'     => $s->kind,
            'start'         => $this->hm($s->start_time),
            'end'           => $this->hm($s->end_time),
            'room'          => $s->room,
            'group_id'      => $gid,
            'group_name'    => $gid ? ($groups[$gid] ?? $s->group_label) : null,
            'students'      => $gid ? ($counts['g' . $gid] ?? 0) : ($counts['all'] ?? 0),
            'state'         => $state,
            'window_id'     => $w ? (int) $w->id : null,
            'window_mode'   => $w ? ($w->mode ?? 'qr') : null,
            'can_open'      => $canOpen,
            'can_reopen'    => $canReopen,
            'opens_in_s'    => $opensIn,
            'opens_from'    => $openFrom->format('H:i'),
            'outcome'       => $o ? ['status' => $o->status, 'reason' => $o->reason, 'auto' => (bool) $o->auto] : null,
        ];
    }

    /** @return array{0:array,1:array} [wmap, omap] مفهرسين بـ session_id|date */
    private function slotMaps(int $courseId, string $fromDate): array
    {
        $wmap = [];
        foreach (DB::table('attendance_windows')->where('course_id', $courseId)->whereNotNull('course_session_id')->where('session_date', '>=', $fromDate)->orderBy('id')->get() as $w) {
            $wmap[$w->course_session_id . '|' . substr((string) $w->session_date, 0, 10)] = $w;
        }
        $omap = [];
        foreach (DB::table('attendance_session_outcomes')->where('course_id', $courseId)->where('session_date', '>=', $fromDate)->get() as $o) {
            $omap[$o->course_session_id . '|' . substr((string) $o->session_date, 0, 10)] = $o;
        }
        return [$wmap, $omap];
    }

    /** جدول اليوم + القادم + السابق لمدير المادة (الحالة، إمكانية الفتح، وقت الفتح…). */
    public function schedule(array $scope, $courseId, string $l): array
    {
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        $cid = (int) $c->id;
        $this->sweep($cid);
        $this->recordMissed($cid, true);

        $now = $this->localNow();
        $early = (int) $this->cfg('early_open_minutes');
        $grace = (int) $this->cfg('grace_after_end_minutes');
        $sessions = DB::table('course_sessions')->where('course_id', $cid)->orderBy('day_of_week')->orderBy('start_time')->get();
        $groups = $this->groupNames($cid);

        $counts = ['all' => (int) DB::table('course_enrollments')->where('course_id', $cid)->count()];
        foreach (DB::table('course_enrollments')->where('course_id', $cid)->whereNotNull('group_id')->select('group_id', DB::raw('COUNT(*) as n'))->groupBy('group_id')->get() as $g) {
            $counts['g' . (int) $g->group_id] = (int) $g->n;
        }
        [$wmap, $omap] = $this->slotMaps($cid, $now->copy()->subDays(22)->toDateString());

        $today = [];
        $upcoming = [];
        $recent = [];
        for ($i = -21; $i <= 7; $i++) {
            $day = $now->copy()->startOfDay()->addDays($i);
            $date = $day->toDateString();
            foreach ($sessions as $s) {
                if (!$this->slotRunsOn($s, $day)) {
                    continue;
                }
                if ($i < 0) {
                    $created = $this->slotCreatedLocal($s);
                    if ($created && $this->localAt($date, $this->hm($s->end_time))->lte($created)) {
                        continue;
                    }
                }
                $row = $this->occurrenceRow($s, $date, $wmap, $omap, $groups, $counts, $now, $early, $grace);
                if ($i === 0) {
                    $today[] = $row;
                } elseif ($i > 0) {
                    $upcoming[] = $row;
                } else {
                    $recent[] = $row;
                }
            }
        }
        usort($today, fn ($a, $b) => strcmp($a['start'], $b['start']));
        usort($recent, fn ($a, $b) => strcmp($b['date'] . $b['start'], $a['date'] . $a['start']));

        $open = DB::table('attendance_windows')->where('course_id', $cid)->where('status', 'open')->where('closes_at', '>', now())->orderByDesc('id')->first();
        $openIds = DB::table('attendance_windows')->where('course_id', $cid)->where('status', 'open')->where('closes_at', '>', now())->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
        return $this->ok([
            'course'          => $this->courseBrief($c),
            'timezone'        => $this->tz(),
            'server_now'      => time(),
            'local_now'       => $now->format('Y-m-d H:i'),
            'has_schedule'    => $sessions->isNotEmpty(),
            'require_schedule' => (bool) $this->cfg('require_schedule'),
            'early_open_minutes' => $early,
            'open_window_id'  => $open ? (int) $open->id : null,
            'open_window_ids' => $openIds,
            'today'           => $today,
            'upcoming'        => $upcoming,
            'recent'          => $recent,
            'groups'          => collect($groups)->map(fn ($n, $id) => ['id' => (int) $id, 'name' => $n])->values()->all(),
            'defaults'        => ['minutes' => (int) $this->cfg('default_minutes'), 'max_minutes' => (int) $this->cfg('max_minutes')],
            'pending_excuses' => (int) DB::table('attendance_records')->where('course_id', $cid)->where('excuse_status', 'pending')->count(),
        ]);
    }

    /** رمز الـ QR الحالي (تجلبه شاشة أستاذ المادة كل بضع ثوانٍ وتعرضه). */
    public function qr(array $scope, $wid, string $l): array
    {
        $m = $this->managedWindow($scope, $wid, $l);
        if ($this->isFail($m)) {
            return $m;
        }
        [$w] = $m;
        if ($w->status !== 'open' || strtotime((string) $w->closes_at) <= time()) {
            $this->sweep((int) $w->course_id);
            return $this->fail($l, 'جلسة الحضور مغلقة.', 'Attendance is closed.', 410);
        }
        if (($w->mode ?? 'qr') === 'manual') {
            return $this->fail($l, 'هذه جلسة حضور يدوي — لا يوجد رمز QR.', 'This is a manual session — there is no QR.', 422);
        }
        $step = $this->step();
        return $this->ok([
            'token'      => $this->tokenFor($w),
            'expires_in' => $step - (time() % $step),
            'step'       => $step,
            'closes_at'  => $w->closes_at,
            'closes_in_s' => max(0, strtotime((string) $w->closes_at) - time()),
            'checked_in' => (int) DB::table('attendance_records')->where('window_id', $w->id)->whereIn('status', ['present', 'late'])->count(),
        ]);
    }

    /** إغلاق الجلسة. $d: confirm_absent? (عند عدم وجود أي حضور مع الرغبة في تسجيل الغياب للجميع فعلًا). */
    public function close(array $scope, $wid, string $l, array $d = []): array
    {
        $m = $this->managedWindow($scope, $wid, $l);
        if ($this->isFail($m)) {
            return $m;
        }
        [$w] = $m;
        $res = 'noop';
        if ($w->status === 'open') {
            $res = $this->closeNow($w, (int) $scope['userId'], !empty($d['confirm_absent']), 'manual', $scope['role'] ?? null);
        }
        $msg = $res === 'voided'
            ? 'تم إغلاق جلسة الحضور. لم يُسجَّل فيها أي طالب، فاعتُبرت الحصة "لم تُعقد" ولم يُحتسب غياب على أي طالب.'
            : 'تم إغلاق جلسة الحضور وتسجيل الغياب.';
        return $this->detail($scope, $wid, $l, $msg);
    }

    /** @return string closed | voided | noop */
    private function closeNow(object $w, ?int $by = null, bool $confirmAbsent = false, string $trigger = 'auto', ?string $role = null): string
    {
        $affected = DB::table('attendance_windows')->where('id', $w->id)->where('status', 'open')
            ->update(['status' => 'closed', 'closed_at' => now(), 'updated_at' => now()]);
        if (!$affected) {
            return 'noop';
        }
        $attended = (int) DB::table('attendance_records')->where('window_id', $w->id)->whereIn('status', ['present', 'late', 'excused'])->count();
        if ($attended === 0 && !$confirmAbsent && $this->cfg('void_if_empty')) {
            DB::table('attendance_windows')->where('id', $w->id)->update([
                'voided_at' => now(),
                'void_reason' => 'أُغلقت دون أي حضور مسجّل — اعتُبرت الحصة غير منعقدة ولم يُحتسب غياب على أحد.',
                'updated_at' => now(),
            ]);
            $this->audit('window_void', ['course_id' => $w->course_id, 'window_id' => $w->id, 'actor_user_id' => $by, 'actor_role' => $role, 'meta' => ['trigger' => $trigger]]);
            return 'voided';
        }
        $absent = $this->fillAbsences($w);
        $this->audit('window_close', ['course_id' => $w->course_id, 'window_id' => $w->id, 'actor_user_id' => $by, 'actor_role' => $role, 'meta' => ['trigger' => $trigger, 'attended' => $attended, 'auto_absent' => $absent, 'confirmed_absent' => $confirmAbsent]]);
        return 'closed';
    }

    /** غياب تلقائي لكل مسجّل في المادة (ومجموعة الجلسة إن وُجدت) ليس له سجل. @return int عدد من سُجّلوا غائبين */
    private function fillAbsences(object $w): int
    {
        $enrolled = $this->enrolledIds((int) $w->course_id, !empty($w->group_id) ? (int) $w->group_id : null);
        $have = DB::table('attendance_records')->where('window_id', $w->id)->pluck('student_id')->map(fn ($v) => (int) $v)->all();
        $missing = array_values(array_diff($enrolled, $have));
        $now = now();
        foreach (array_chunk($missing, 500) as $chunk) {
            DB::table('attendance_records')->insertOrIgnore(array_map(fn ($sid) => [
                'window_id' => $w->id, 'course_id' => $w->course_id, 'student_id' => $sid,
                'status' => 'absent', 'method' => 'auto', 'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }
        if ($missing) {
            $this->warnStudents((int) $w->course_id, $missing);
        }
        return count($missing);
    }

    private function warnStudents(int $courseId, array $studentIds): void
    {
        try {
            $course = Course::find($courseId);
            if (!$course) {
                return;
            }
            $counts = $this->counts($courseId, $studentIds);
            $users = DB::table('students')->whereIn('id', $studentIds)->pluck('user_id', 'id');
            foreach ($studentIds as $sid) {
                $st = $this->standing($counts[$sid] ?? null);
                $uid = $users[$sid] ?? null;
                if (!$uid || $st['state'] === 'ok') {
                    continue;
                }
                $deprived = $st['state'] === 'deprived';
                $this->notifications->notify(
                    (int) $uid,
                    'course_attendance',
                    ($deprived ? 'إنذار حرمان: ' : 'تنبيه غياب: ') . $this->courseLabel($course),
                    'نسبة غيابك ' . $st['percent_absent'] . '% (الحد المسموح ' . $this->cfg('max_absence_percent') . '%).',
                    '/student/attendance',
                    $deprived ? 'high' : 'normal'
                );
            }
        } catch (\Throwable $e) {
            // ignore
        }
    }

    /** تمديد الجلسة المفتوحة (بحد أقصى نهاية الحصة + grace إذا كانت مرتبطة بحصة). */
    public function extend(array $scope, $wid, int $minutes, string $l): array
    {
        $m = $this->managedWindow($scope, $wid, $l);
        if ($this->isFail($m)) {
            return $m;
        }
        [$w] = $m;
        if ($w->status !== 'open' || strtotime((string) $w->closes_at) <= time()) {
            return $this->fail($l, 'جلسة الحضور مغلقة — استخدم إعادة الفتح.', 'Attendance is closed — use reopen.', 409);
        }
        $minutes = max(1, min($minutes, (int) $this->cfg('max_minutes')));
        $new = Carbon::parse((string) $w->closes_at, (string) config('app.timezone', 'UTC'))->addMinutes($minutes);
        $capped = false;
        if ($w->slot_end && $w->session_date && ($w->kind ?? 'regular') === 'regular') {
            $cap = $this->dbTime($this->localAt(substr((string) $w->session_date, 0, 10), (string) $w->slot_end)->addMinutes((int) $this->cfg('grace_after_end_minutes')));
            if ($new->gt($cap)) {
                $new = $cap;
                $capped = true;
            }
        }
        if ($new->lte(Carbon::parse((string) $w->closes_at, (string) config('app.timezone', 'UTC')))) {
            return $this->fail($l, 'لا يمكن التمديد أكثر — انتهت الحصة.', 'Cannot extend further — the session time is over.', 422);
        }
        DB::table('attendance_windows')->where('id', $w->id)->update([
            'closes_at' => $new, 'extended_count' => (int) ($w->extended_count ?? 0) + 1, 'updated_at' => now(),
        ]);
        $this->actorAudit($scope, 'window_extend', ['course_id' => $w->course_id, 'window_id' => $w->id, 'meta' => ['minutes' => $minutes, 'capped' => $capped, 'new_closes_at' => (string) $new]]);
        return $this->detail($scope, $wid, $l, $capped ? 'تم التمديد حتى نهاية الحصة.' : 'تم التمديد.');
    }

    /** إعادة فتح جلسة مغلقة (خلال وقت الحصة فقط، وبشرط عدم وجود جلسة أخرى مفتوحة). */
    public function reopen(array $scope, $wid, int $minutes, string $l): array
    {
        $m = $this->managedWindow($scope, $wid, $l);
        if ($this->isFail($m)) {
            return $m;
        }
        [$w, $c] = $m;
        if ($w->status === 'open' && strtotime((string) $w->closes_at) > time()) {
            return $this->fail($l, 'جلسة الحضور مفتوحة بالفعل.', 'Attendance is already open.', 409);
        }
        if ($this->conflictingOpenWindow((int) $c->id, $w->group_id ? (int) $w->group_id : null, (int) $w->id)) {
            return $this->fail($l, 'توجد جلسة حضور أخرى مفتوحة للمادة. أغلقها أولًا.', 'Another attendance session is open for this course.', 409);
        }
        $now = $this->localNow();
        $cap = null;
        if ($w->slot_end && $w->session_date && ($w->kind ?? 'regular') === 'regular') {
            $date = substr((string) $w->session_date, 0, 10);
            $early = (int) $this->cfg('early_open_minutes');
            $capLocal = $this->localAt($date, (string) $w->slot_end)->addMinutes((int) $this->cfg('grace_after_end_minutes'));
            $from = $this->localAt($date, (string) $w->slot_start)->subMinutes($early);
            if ($now->lt($from) || $now->gt($capLocal)) {
                return $this->fail($l, 'لا يمكن إعادة الفتح — انتهى وقت الحصة. عدّل الحضور يدويًا من السجل.', 'Cannot reopen — the session time is over. Edit attendance manually from the log.', 403);
            }
            $cap = $this->dbTime($capLocal);
        } elseif (strtotime((string) ($w->closed_at ?: $w->closes_at)) + 1800 < time()) {
            return $this->fail($l, 'لا يمكن إعادة فتح الحصة التعويضية بعد مرور أكثر من ٣٠ دقيقة على إغلاقها.', 'A make-up session can only be reopened within 30 minutes of closing.', 403);
        }
        $minutes = max(1, min($minutes ?: (int) $this->cfg('default_minutes'), (int) $this->cfg('max_minutes')));
        $nowDb = now();
        $closes = $nowDb->copy()->addMinutes($minutes);
        if ($cap && $closes->gt($cap)) {
            $closes = $cap;
        }
        DB::transaction(function () use ($w, $closes, $nowDb) {
            // الغياب المسجّل تلقائيًا عند الإغلاق ← يُحذف ويُعاد احتسابه عند الإغلاق الجديد (وما عُدّل يدويًا يبقى).
            DB::table('attendance_records')->where('window_id', $w->id)->where('method', 'auto')->where('status', 'absent')->delete();
            DB::table('attendance_windows')->where('id', $w->id)->update([
                'status' => 'open', 'closes_at' => $closes, 'closed_at' => null, 'voided_at' => null, 'void_reason' => null,
                'extended_count' => (int) ($w->extended_count ?? 0) + 1, 'updated_at' => $nowDb,
            ]);
        });
        $this->actorAudit($scope, 'window_reopen', ['course_id' => $w->course_id, 'window_id' => $w->id, 'meta' => ['minutes' => $minutes]]);
        return $this->detail($scope, $wid, $l, 'تمت إعادة فتح جلسة الحضور.');
    }

    // ------------------------------------------------------------------ manual marking (الحضور اليدوي)

    private function upsertRecord(object $w, int $sid, string $status, string $reason, string $note, int $by, ?object $existing): void
    {
        $now = now();
        $fill = [
            'status' => $status, 'method' => 'manual', 'marked_by_user_id' => $by, 'updated_at' => $now, 'edited_at' => $now,
            'reason' => $reason !== '' ? mb_substr($reason, 0, 300) : (($existing && $existing->status === $status) ? $existing->reason : null),
            'note'   => $note !== '' ? mb_substr($note, 0, 500) : (($existing && $existing->status === $status) ? $existing->note : null),
            'checked_at' => in_array($status, ['present', 'late'], true) ? ($existing->checked_at ?? $now) : null,
        ];
        if ($existing && $existing->excuse_status === 'pending' && $status === 'excused') {
            $fill['excuse_status'] = 'approved';
            $fill['excuse_reviewed_by'] = $by;
            $fill['excuse_reviewed_at'] = $now;
        }
        if ($existing) {
            DB::table('attendance_records')->where('id', $existing->id)->update($fill);
        } else {
            DB::table('attendance_records')->insert($fill + ['window_id' => $w->id, 'course_id' => $w->course_id, 'student_id' => $sid, 'created_at' => $now]);
        }
    }

    /** إذا كانت الجلسة "لم تُعقد" ثم سُجّل فيها حضور يدوي ← تعود جلسة عادية ويُسجَّل الغياب لبقية المسجّلين. */
    private function afterManualChange(object $w): void
    {
        $fresh = DB::table('attendance_windows')->where('id', $w->id)->first();
        if (!$fresh || $fresh->status === 'open' || empty($fresh->voided_at)) {
            return;
        }
        $attended = (int) DB::table('attendance_records')->where('window_id', $w->id)->whereIn('status', ['present', 'late', 'excused'])->count();
        if ($attended > 0) {
            DB::table('attendance_windows')->where('id', $w->id)->update(['voided_at' => null, 'void_reason' => null, 'updated_at' => now()]);
            $this->fillAbsences($fresh);
        }
    }

    /** تعديل يدوي لحالة طالب. $x: reason?, note? */
    public function mark(array $scope, $wid, $studentId, string $status, string $l, array $x = []): array
    {
        if (!in_array($status, self::MARKABLE, true)) {
            return $this->fail($l, 'حالة غير صالحة.', 'Invalid status.');
        }
        $m = $this->managedWindow($scope, $wid, $l);
        if ($this->isFail($m)) {
            return $m;
        }
        [$w, $c] = $m;
        if (!$this->canEditWindow($scope, $w)) {
            return $this->fail($l, 'انتهت مهلة التعديل اليدوي على هذه الجلسة (' . (int) $this->cfg('edit_window_hours') . ' ساعة). اطلب ذلك من الكلية أو الجامعة.', 'The manual-edit period for this session has ended. Ask the faculty or university.', 403);
        }
        $sid = (int) $studentId;
        if (!$this->isEnrolledFor($w, $sid)) {
            return $this->fail($l, 'الطالب غير مسجّل في المادة (أو ليس ضمن مجموعة هذه الحصة).', 'The student is not enrolled in this course (or not in this session\'s group).', 404);
        }
        $reason = trim((string) ($x['reason'] ?? ''));
        $note = trim((string) ($x['note'] ?? ''));
        $existing = DB::table('attendance_records')->where('window_id', $w->id)->where('student_id', $sid)->first();
        $old = $existing->status ?? null;
        $isOpen = $w->status === 'open' && strtotime((string) $w->closes_at) > time();

        if ($status === 'pending') {
            if (!$isOpen) {
                return $this->fail($l, 'لا يمكن إزالة التسجيل بعد إغلاق الجلسة. غيّره إلى حضور أو غياب.', 'Cannot clear a record after closing. Set it to present or absent instead.');
            }
            if ($existing) {
                DB::table('attendance_records')->where('id', $existing->id)->delete();
                $this->actorAudit($scope, 'mark', ['course_id' => $c->id, 'window_id' => $w->id, 'student_id' => $sid, 'old_status' => $old, 'new_status' => 'pending', 'reason' => $reason ?: null]);
            }
            return $this->ok(['student_id' => $sid, 'status' => null], 'تم الإلغاء.');
        }
        if ($status === 'excused' && mb_strlen($reason) < 3) {
            return $this->fail($l, 'سبب العذر مطلوب.', 'A reason is required for an excused absence.');
        }
        if ($status === 'absent' && in_array($old, ['present', 'late'], true) && mb_strlen($reason) < 3) {
            return $this->fail($l, 'يجب كتابة سبب تغيير الحضور إلى غياب.', 'A reason is required to change attendance to absent.');
        }

        $this->upsertRecord($w, $sid, $status, $reason, $note, (int) $scope['userId'], $existing);
        $this->afterManualChange($w);
        $this->actorAudit($scope, 'mark', ['course_id' => $c->id, 'window_id' => $w->id, 'student_id' => $sid, 'old_status' => $old, 'new_status' => $status, 'reason' => $reason ?: null, 'meta' => $note !== '' ? ['note' => $note] : null]);
        if ($status === 'absent' && !$isOpen) {
            $this->warnStudents((int) $c->id, [$sid]);
        }
        return $this->ok(['student_id' => $sid, 'status' => $status], 'تم التعديل.');
    }

    /**
     * الحضور الجماعي. $d: status, student_ids? (array), all? (bool), only_pending? (bool), reason?, note?
     *  - all=true ← جميع المسجّلين في الحصة (ومعه only_pending افتراضيًا: من لم يُسجَّلوا بعد فقط).
     *  - student_ids ← المحدَّدون فقط.
     */
    public function bulkMark(array $scope, $wid, array $d, string $l): array
    {
        $status = (string) ($d['status'] ?? '');
        if (!in_array($status, self::MARKABLE, true)) {
            return $this->fail($l, 'حالة غير صالحة.', 'Invalid status.');
        }
        $m = $this->managedWindow($scope, $wid, $l);
        if ($this->isFail($m)) {
            return $m;
        }
        [$w, $c] = $m;
        if (!$this->canEditWindow($scope, $w)) {
            return $this->fail($l, 'انتهت مهلة التعديل اليدوي على هذه الجلسة.', 'The manual-edit period for this session has ended.', 403);
        }
        $isOpen = $w->status === 'open' && strtotime((string) $w->closes_at) > time();
        $reason = trim((string) ($d['reason'] ?? ''));
        $note = trim((string) ($d['note'] ?? ''));

        $enrolled = $this->enrolledIds((int) $c->id, $w->group_id ? (int) $w->group_id : null);
        $targets = !empty($d['all'])
            ? $enrolled
            : array_values(array_intersect($enrolled, array_values(array_unique(array_map('intval', (array) ($d['student_ids'] ?? []))))));
        if (!$targets) {
            return $this->fail($l, 'لم يتم تحديد أي طلاب.', 'No students selected.');
        }
        if (count($targets) > 2000) {
            return $this->fail($l, 'العدد كبير — اختر أقل من ٢٠٠٠ طالب.', 'Too many students — select fewer than 2000.');
        }
        $onlyPending = array_key_exists('only_pending', $d) ? (bool) $d['only_pending'] : !empty($d['all']);
        $recs = DB::table('attendance_records')->where('window_id', $w->id)->whereIn('student_id', $targets)->get()->keyBy('student_id');

        if ($status === 'pending') {
            if (!$isOpen) {
                return $this->fail($l, 'لا يمكن إزالة التسجيل بعد إغلاق الجلسة.', 'Cannot clear records after closing.');
            }
            $ids = [];
            foreach ($targets as $sid) {
                if ($recs->has($sid)) {
                    $ids[] = $sid;
                }
            }
            if ($ids) {
                DB::table('attendance_records')->where('window_id', $w->id)->whereIn('student_id', $ids)->delete();
                $this->actorAudit($scope, 'bulk_mark', ['course_id' => $c->id, 'window_id' => $w->id, 'new_status' => 'pending', 'meta' => ['count' => count($ids), 'student_ids' => array_slice($ids, 0, 200)]]);
            }
            return $this->ok(['changed' => count($ids), 'skipped' => count($targets) - count($ids), 'status' => null], 'تم الإلغاء.');
        }
        if ($status === 'excused' && mb_strlen($reason) < 3) {
            return $this->fail($l, 'سبب العذر مطلوب.', 'A reason is required for an excused absence.');
        }

        $todo = [];
        $overridesAttendance = false;
        foreach ($targets as $sid) {
            $ex = $recs->get($sid);
            if ($ex && ($onlyPending || $ex->status === $status)) {
                continue;
            }
            if ($status === 'absent' && $ex && in_array($ex->status, ['present', 'late'], true)) {
                $overridesAttendance = true;
            }
            $todo[] = $sid;
        }
        if ($overridesAttendance && mb_strlen($reason) < 3) {
            return $this->fail($l, 'يجب كتابة سبب تغيير حضور الطلاب إلى غياب.', 'A reason is required to change attended students to absent.');
        }
        if ($todo) {
            DB::transaction(function () use ($todo, $recs, $w, $status, $reason, $note, $scope) {
                foreach ($todo as $sid) {
                    $this->upsertRecord($w, (int) $sid, $status, $reason, $note, (int) $scope['userId'], $recs->get($sid));
                }
            });
            $this->afterManualChange($w);
            $this->actorAudit($scope, 'bulk_mark', [
                'course_id' => $c->id, 'window_id' => $w->id, 'new_status' => $status, 'reason' => $reason ?: null,
                'meta' => ['count' => count($todo), 'all' => !empty($d['all']), 'only_pending' => $onlyPending, 'student_ids' => array_slice($todo, 0, 200)],
            ]);
            if ($status === 'absent' && !$isOpen) {
                $this->warnStudents((int) $c->id, $todo);
            }
        }
        return $this->ok(['changed' => count($todo), 'skipped' => count($targets) - count($todo), 'status' => $status], 'تم تسجيل ' . count($todo) . ' طالب.');
    }

    // ------------------------------------------------------------------ excuses (الأعذار)

    /** يقدّم الطالب عذرًا عن غياب مسجَّل. */
    public function submitExcuse(array $scope, $wid, string $text, string $l): array
    {
        if (($scope['role'] ?? '') !== 'student') {
            return $this->fail($l, 'تقديم العذر متاح للطلاب فقط.', 'Only students can submit an excuse.', 403);
        }
        $text = trim($text);
        if (mb_strlen($text) < 10 || mb_strlen($text) > 1000) {
            return $this->fail($l, 'اكتب العذر بوضوح (١٠ أحرف على الأقل).', 'Describe the excuse clearly (at least 10 characters).');
        }
        $w = DB::table('attendance_windows')->where('id', (int) $wid)->first();
        $sid = (int) $scope['studentId'];
        if (!$w || !$this->isEnrolledFor($w, $sid)) {
            return $this->fail($l, 'جلسة الحضور غير موجودة.', 'Attendance session not found.', 404);
        }
        $c = Course::where('university_id', $scope['universityId'])->find((int) $w->course_id);
        if (!$c) {
            return $this->fail($l, 'المادة غير موجودة.', 'Course not found.', 404);
        }
        $r = DB::table('attendance_records')->where('window_id', $w->id)->where('student_id', $sid)->first();
        if (!$r || $r->status !== 'absent') {
            return $this->fail($l, 'لا يُقدَّم العذر إلا عن غياب مسجّل.', 'An excuse can only be submitted for a recorded absence.', 422);
        }
        if ($r->excuse_status) {
            return $this->fail($l, 'سبق تقديم عذر عن هذا الغياب.', 'An excuse was already submitted for this absence.', 409);
        }
        $days = (int) $this->cfg('excuse_window_days');
        if ($days > 0) {
            $ref = $w->session_date ? substr((string) $w->session_date, 0, 10) : ($this->loc($w->opens_at) ? substr((string) $this->loc($w->opens_at), 0, 10) : null);
            if ($ref && $this->localNow()->gt(Carbon::parse($ref, $this->tz())->addDays($days)->endOfDay())) {
                return $this->fail($l, 'انتهت مهلة تقديم العذر (' . $days . ' يوم من تاريخ الحصة).', 'The excuse period has ended (' . $days . ' days after the session).', 403);
            }
        }
        DB::table('attendance_records')->where('id', $r->id)->update([
            'excuse_status' => 'pending', 'excuse_text' => mb_substr($text, 0, 1000), 'excuse_submitted_at' => now(), 'updated_at' => now(),
        ]);
        $this->actorAudit($scope, 'excuse_submit', ['course_id' => $c->id, 'window_id' => $w->id, 'student_id' => $sid, 'old_status' => 'absent', 'reason' => mb_substr($text, 0, 300)]);
        try {
            $this->notifications->notify((int) $w->opened_by_user_id, 'course_attendance', 'طلب عذر غياب: ' . $this->courseLabel($c), 'قدّم أحد الطلاب عذرًا عن غياب — راجعه من تبويب الأعذار.', '/university/attendance', 'normal');
        } catch (\Throwable $e) {
            // ignore
        }
        return $this->ok(['window_id' => (int) $w->id, 'excuse_status' => 'pending'], 'تم إرسال العذر للمراجعة.');
    }

    /** يقبل أستاذ المادة العذر أو يرفضه. $decision: approve | reject */
    public function reviewExcuse(array $scope, $wid, $studentId, string $decision, string $note, string $l): array
    {
        if (!in_array($decision, ['approve', 'reject'], true)) {
            return $this->fail($l, 'قرار غير صالح.', 'Invalid decision.');
        }
        $m = $this->managedWindow($scope, $wid, $l);
        if ($this->isFail($m)) {
            return $m;
        }
        [$w, $c] = $m;
        $sid = (int) $studentId;
        $r = DB::table('attendance_records')->where('window_id', $w->id)->where('student_id', $sid)->first();
        if (!$r || $r->excuse_status !== 'pending') {
            return $this->fail($l, 'لا يوجد عذر معلّق لهذا الطالب.', 'No pending excuse for this student.', 404);
        }
        $note = trim($note);
        if ($decision === 'reject' && mb_strlen($note) < 3) {
            return $this->fail($l, 'اكتب سبب الرفض.', 'Write the reason for rejecting.');
        }
        $now = now();
        if ($decision === 'approve') {
            DB::table('attendance_records')->where('id', $r->id)->update([
                'status' => 'excused', 'reason' => mb_substr((string) $r->excuse_text, 0, 300), 'excuse_status' => 'approved',
                'excuse_reviewed_by' => $scope['userId'], 'excuse_reviewed_at' => $now, 'excuse_review_note' => $note !== '' ? mb_substr($note, 0, 500) : null,
                'marked_by_user_id' => $scope['userId'], 'edited_at' => $now, 'updated_at' => $now,
            ]);
        } else {
            DB::table('attendance_records')->where('id', $r->id)->update([
                'excuse_status' => 'rejected', 'excuse_reviewed_by' => $scope['userId'], 'excuse_reviewed_at' => $now,
                'excuse_review_note' => mb_substr($note, 0, 500), 'updated_at' => $now,
            ]);
        }
        $this->actorAudit($scope, 'excuse_review', ['course_id' => $c->id, 'window_id' => $w->id, 'student_id' => $sid, 'old_status' => 'absent', 'new_status' => $decision === 'approve' ? 'excused' : 'absent', 'reason' => $note ?: null, 'meta' => ['decision' => $decision]]);
        try {
            $uid = DB::table('students')->where('id', $sid)->value('user_id');
            $this->notifications->notify(
                $uid ? (int) $uid : null,
                'course_attendance',
                ($decision === 'approve' ? 'تم قبول عذرك: ' : 'تم رفض عذرك: ') . $this->courseLabel($c),
                $decision === 'approve' ? 'سُجّل الغياب "بعذر" ولن يدخل في نسبة غيابك.' : ('السبب: ' . $note),
                '/student/attendance',
                'normal'
            );
        } catch (\Throwable $e) {
            // ignore
        }
        return $this->ok(['student_id' => $sid, 'excuse_status' => $decision === 'approve' ? 'approved' : 'rejected', 'status' => $decision === 'approve' ? 'excused' : 'absent'], $decision === 'approve' ? 'تم قبول العذر.' : 'تم رفض العذر.');
    }

    /** أعذار المادة. $status: pending (default) | all */
    public function excuses(array $scope, $courseId, string $status, string $l): array
    {
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        $q = DB::table('attendance_records as r')->join('attendance_windows as w', 'w.id', '=', 'r.window_id')
            ->join('students as s', 's.id', '=', 'r.student_id')->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->where('r.course_id', $c->id)->whereNotNull('r.excuse_status');
        if ($status !== 'all') {
            $q->where('r.excuse_status', 'pending');
        }
        $rows = $q->orderByRaw("CASE WHEN r.excuse_status = 'pending' THEN 0 ELSE 1 END")->orderByDesc('r.excuse_submitted_at')->limit(300)
            ->get(['r.window_id', 'r.student_id', 'r.status', 'r.excuse_status', 'r.excuse_text', 'r.excuse_submitted_at', 'r.excuse_reviewed_at', 'r.excuse_review_note', 'w.session_date', 'w.slot_start', 'w.slot_end', 'w.opens_at', 's.student_number', 'u.full_name'])
            ->map(fn ($r) => [
                'window_id' => (int) $r->window_id, 'student_id' => (int) $r->student_id, 'student_number' => $r->student_number, 'full_name' => $r->full_name,
                'date' => $r->session_date ? substr((string) $r->session_date, 0, 10) : substr((string) $this->loc($r->opens_at), 0, 10),
                'start' => $r->slot_start, 'end' => $r->slot_end, 'status' => $r->status, 'excuse_status' => $r->excuse_status, 'excuse_text' => $r->excuse_text,
                'submitted_local' => $this->loc($r->excuse_submitted_at), 'reviewed_local' => $this->loc($r->excuse_reviewed_at), 'review_note' => $r->excuse_review_note,
            ])->all();
        return $this->ok($rows);
    }

    // ------------------------------------------------------------------ outcomes (لم تُعقد / ملغاة / إجازة)

    /** تسجيل سبب عدم انعقاد حصة (أو إلغاؤها مسبقًا). $d: session_id, date, status (not_held|cancelled|holiday|clear), reason */
    public function setOutcome(array $scope, $courseId, array $d, string $l): array
    {
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        $cid = (int) $c->id;
        $s = DB::table('course_sessions')->where('course_id', $cid)->where('id', (int) ($d['session_id'] ?? 0))->first();
        if (!$s) {
            return $this->fail($l, 'هذه الحصة لا تتبع المادة.', 'That timetable session does not belong to this course.', 404);
        }
        try {
            $day = Carbon::parse((string) ($d['date'] ?? ''), $this->tz())->startOfDay();
        } catch (\Throwable $e) {
            return $this->fail($l, 'تاريخ غير صالح.', 'Invalid date.');
        }
        $date = $day->toDateString();
        if (!$this->slotRunsOn($s, $day)) {
            return $this->fail($l, 'لا توجد حصة في الجدول في هذا اليوم.', 'The timetable has no session on that day.');
        }
        $now = $this->localNow();
        if ($day->gt($now->copy()->addDays(60))) {
            return $this->fail($l, 'التاريخ بعيد جدًا (بحد أقصى ٦٠ يومًا من الآن).', 'Date too far ahead (max 60 days).');
        }
        if (DB::table('attendance_windows')->where('course_session_id', $s->id)->where('session_date', $date)->exists()) {
            return $this->fail($l, 'سبق فتح جلسة حضور لهذه الحصة.', 'Attendance was already opened for this session.', 409);
        }
        $status = (string) ($d['status'] ?? '');
        $reason = trim((string) ($d['reason'] ?? ''));
        $existing = DB::table('attendance_session_outcomes')->where('course_session_id', $s->id)->where('session_date', $date)->first();

        if ($status === 'clear') {
            if ($existing) {
                DB::table('attendance_session_outcomes')->where('id', $existing->id)->delete();
                $this->actorAudit($scope, 'outcome_set', ['course_id' => $cid, 'old_status' => $existing->status, 'new_status' => 'clear', 'meta' => ['session_id' => (int) $s->id, 'date' => $date]]);
            }
            return $this->ok(null, 'تم الإلغاء.');
        }
        if (!in_array($status, ['not_held', 'cancelled', 'holiday'], true)) {
            return $this->fail($l, 'حالة غير صالحة.', 'Invalid status.');
        }
        if ($status === 'not_held' && $this->localAt($date, $this->hm($s->start_time))->gt($now)) {
            return $this->fail($l, 'لا يمكن تسجيل حصة لم يحن موعدها على أنها "لم تُعقد" — استخدم "ملغاة" أو "إجازة".', 'Cannot mark a future session as not held — use cancelled or holiday.');
        }
        if (in_array($status, ['cancelled', 'holiday'], true) && mb_strlen($reason) < 3) {
            return $this->fail($l, 'اكتب السبب.', 'A reason is required.');
        }
        $fill = ['status' => $status, 'reason' => $reason !== '' ? mb_substr($reason, 0, 300) : null, 'auto' => 0, 'recorded_by_user_id' => $scope['userId'], 'updated_at' => now()];
        if ($existing) {
            DB::table('attendance_session_outcomes')->where('id', $existing->id)->update($fill);
        } else {
            DB::table('attendance_session_outcomes')->insert($fill + [
                'course_id' => $cid, 'course_session_id' => (int) $s->id, 'session_date' => $date,
                'slot_start' => $this->hm($s->start_time), 'slot_end' => $this->hm($s->end_time), 'created_at' => now(),
            ]);
        }
        $this->actorAudit($scope, 'outcome_set', ['course_id' => $cid, 'old_status' => $existing->status ?? null, 'new_status' => $status, 'reason' => $reason ?: null, 'meta' => ['session_id' => (int) $s->id, 'date' => $date]]);
        return $this->ok(['session_id' => (int) $s->id, 'date' => $date, 'status' => $status, 'reason' => $reason ?: null], 'تم التسجيل.');
    }

    // ------------------------------------------------------------------ reports / export / audit

    /** @return array{0:Course,1:array}|array fail  [course, data] */
    private function reportData(array $scope, $courseId, string $l, array $f)
    {
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        $cid = (int) $c->id;
        $this->sweep($cid);
        $from = !empty($f['from']) ? (string) $f['from'] : null;
        $to = !empty($f['to']) ? (string) $f['to'] : null;
        $counts = $this->counts($cid, null, $from, $to);
        $groups = $this->groupNames($cid);
        $pend = DB::table('attendance_records')->where('course_id', $cid)->where('excuse_status', 'pending')
            ->select('student_id', DB::raw('COUNT(*) as n'))->groupBy('student_id')->pluck('n', 'student_id');
        $rows = [];
        foreach ($this->enrolledStudents($cid) as $s) {
            $cn = $counts[(int) $s->id] ?? null;
            $rows[] = array_merge([
                'student_id'     => (int) $s->id,
                'student_number' => $s->student_number,
                'full_name'      => $s->full_name,
                'email'          => $s->email,
                'group_id'       => $s->group_id ? (int) $s->group_id : null,
                'group_name'     => $s->group_id ? ($groups[(int) $s->group_id] ?? null) : null,
                'present'        => $cn['present'] ?? 0,
                'late'           => $cn['late'] ?? 0,
                'absent'         => $cn['absent'] ?? 0,
                'excused'        => $cn['excused'] ?? 0,
                'pending_excuses' => (int) ($pend[(int) $s->id] ?? 0),
            ], $this->standing($cn));
        }
        usort($rows, fn ($a, $b) => $b['percent_absent'] <=> $a['percent_absent']);
        $held = DB::table('attendance_windows')->where('course_id', $cid)->where('status', 'closed')->whereNull('voided_at');
        if ($from) {
            $held->where('opens_at', '>=', $this->dbTime(Carbon::parse($from, $this->tz())->startOfDay()));
        }
        if ($to) {
            $held->where('opens_at', '<=', $this->dbTime(Carbon::parse($to, $this->tz())->endOfDay()));
        }
        return [$c, [
            'course'  => $this->courseBrief($c),
            'sessions_held' => (int) $held->count(),
            'not_held_count' => (int) DB::table('attendance_session_outcomes')->where('course_id', $cid)->where('status', 'not_held')->count() + (int) DB::table('attendance_windows')->where('course_id', $cid)->whereNotNull('voided_at')->count(),
            'limits'  => ['max_absence_percent' => (float) $this->cfg('max_absence_percent'), 'warn_absence_percent' => (float) $this->cfg('warn_absence_percent')],
            'students' => $rows,
            'groups'  => collect($groups)->map(fn ($n, $id) => ['id' => (int) $id, 'name' => $n])->values()->all(),
            'deprived_count' => count(array_filter($rows, fn ($r) => $r['state'] === 'deprived')),
            'warning_count'  => count(array_filter($rows, fn ($r) => $r['state'] === 'warning')),
        ]];
    }

    /** تقرير المادة: نسب كل طالب + حالة الحرمان. $f: from?, to? (Y-m-d) */
    public function report(array $scope, $courseId, string $l, array $f = []): array
    {
        $r = $this->reportData($scope, $courseId, $l, $f);
        if ($this->isFail($r)) {
            return $r;
        }
        return $this->ok($r[1]);
    }

    private function statusLabel(?string $s, string $l): string
    {
        $ar = ['present' => 'حاضر', 'late' => 'متأخر', 'absent' => 'غائب', 'excused' => 'بعذر'];
        $en = ['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'excused' => 'Excused'];
        if ($s === null || $s === '') {
            return $this->ar($l) ? 'لم يُسجَّل' : 'Not recorded';
        }
        return ($this->ar($l) ? $ar : $en)[$s] ?? $s;
    }

    private function stateLabel(string $s, string $l): string
    {
        $ar = ['ok' => 'منتظم', 'warning' => 'تحذير', 'deprived' => 'حرمان'];
        $en = ['ok' => 'OK', 'warning' => 'Warning', 'deprived' => 'Deprived'];
        return ($this->ar($l) ? $ar : $en)[$s] ?? $s;
    }

    private function csvCell($v): string
    {
        $s = (string) $v;
        // حماية من Excel formula injection
        return $s !== '' && in_array($s[0], ['=', '+', '-', '@'], true) && !is_numeric($s) ? "'" . $s : $s;
    }

    private function csvOut(array $header, array $rows): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $header);
        foreach ($rows as $r) {
            fputcsv($out, array_map(fn ($v) => $this->csvCell($v), $r));
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);
        return $csv;
    }

    /** تصدير CSV. $type: report | log | window | audit. $f: from, to, window_id, student_id, status, action */
    public function export(array $scope, $courseId, string $type, array $f, string $l): array
    {
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        $cid = (int) $c->id;
        $ar = $this->ar($l);
        $code = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $c->code);
        $stamp = $this->localNow()->format('Ymd_Hi');
        $groups = $this->groupNames($cid);
        $days = $ar ? self::DAYS_AR : self::DAYS_EN;

        if ($type === 'report') {
            $r = $this->reportData($scope, $courseId, $l, $f);
            if ($this->isFail($r)) {
                return $r;
            }
            $rows = array_map(fn ($s) => [
                $s['student_number'], $s['full_name'], $s['group_name'], $s['present'], $s['late'], $s['absent'], $s['excused'],
                $s['percent_absent'], $s['percent_attended'] ?? '', $this->stateLabel($s['state'], $l),
            ], $r[1]['students']);
            $csv = $this->csvOut($ar
                ? ['رقم الطالب', 'الاسم', 'المجموعة', 'حضور', 'تأخير', 'غياب', 'بعذر', 'نسبة الغياب %', 'نسبة الحضور %', 'الحالة']
                : ['Student No', 'Name', 'Group', 'Present', 'Late', 'Absent', 'Excused', 'Absence %', 'Attendance %', 'State'], $rows);
            return $this->ok(['filename' => 'attendance_report_' . $code . '_' . $stamp . '.csv', 'content' => $csv]);
        }

        if ($type === 'log' || $type === 'window') {
            $q = DB::table('attendance_records as r')->join('attendance_windows as w', 'w.id', '=', 'r.window_id')
                ->join('students as s', 's.id', '=', 'r.student_id')->leftJoin('users as u', 'u.id', '=', 's.user_id')
                ->where('r.course_id', $cid);
            if ($type === 'window') {
                $q->where('r.window_id', (int) ($f['window_id'] ?? 0));
            }
            if (!empty($f['student_id'])) {
                $q->where('r.student_id', (int) $f['student_id']);
            }
            if (!empty($f['status']) && in_array($f['status'], self::STATUSES, true)) {
                $q->where('r.status', $f['status']);
            }
            if (!empty($f['from'])) {
                $q->where('w.opens_at', '>=', $this->dbTime(Carbon::parse((string) $f['from'], $this->tz())->startOfDay()));
            }
            if (!empty($f['to'])) {
                $q->where('w.opens_at', '<=', $this->dbTime(Carbon::parse((string) $f['to'], $this->tz())->endOfDay()));
            }
            $rows = [];
            foreach ($q->orderBy('w.id')->orderBy('u.full_name')->limit(100000)->get([
                'r.status', 'r.method', 'r.checked_at', 'r.distance_campus_m', 'r.distance_doctor_m', 'r.reason', 'r.note', 'r.excuse_status',
                'w.id as wid', 'w.session_date', 'w.slot_start', 'w.slot_end', 'w.kind', 'w.group_id', 'w.opens_at', 'w.voided_at',
                's.student_number', 'u.full_name',
            ]) as $r) {
                $date = $r->session_date ? substr((string) $r->session_date, 0, 10) : substr((string) $this->loc($r->opens_at), 0, 10);
                $dow = $date ? (int) Carbon::parse($date)->dayOfWeekIso : 0;
                $rows[] = [
                    $date, $days[$dow] ?? '', $r->slot_start ?: '', $r->slot_end ?: '',
                    ($r->kind ?? 'regular') === 'makeup' ? ($ar ? 'تعويضية' : 'Make-up') : ($ar ? 'عادية' : 'Regular'),
                    $r->group_id ? ($groups[(int) $r->group_id] ?? '') : '',
                    $r->student_number, $r->full_name, $this->statusLabel($r->status, $l),
                    $r->method === 'qr' ? 'QR' : ($r->method === 'manual' ? ($ar ? 'يدوي' : 'Manual') : ($ar ? 'تلقائي' : 'Auto')),
                    $this->loc($r->checked_at) ?: '',
                    $r->distance_campus_m ?? ($r->distance_doctor_m ?? ''),
                    $r->reason, $r->note, $r->excuse_status ?: '',
                ];
            }
            $csv = $this->csvOut($ar
                ? ['التاريخ', 'اليوم', 'من', 'إلى', 'النوع', 'المجموعة', 'رقم الطالب', 'الاسم', 'الحالة', 'الطريقة', 'وقت التسجيل', 'المسافة (م)', 'السبب', 'ملاحظة', 'حالة العذر']
                : ['Date', 'Day', 'From', 'To', 'Kind', 'Group', 'Student No', 'Name', 'Status', 'Method', 'Checked at', 'Distance (m)', 'Reason', 'Note', 'Excuse'], $rows);
            return $this->ok(['filename' => 'attendance_' . ($type === 'window' ? 'session_' . (int) ($f['window_id'] ?? 0) : 'log') . '_' . $code . '_' . $stamp . '.csv', 'content' => $csv]);
        }

        if ($type === 'audit') {
            $rows = [];
            foreach ($this->auditQuery($cid, $f)->orderByDesc('a.id')->limit(50000)->get() as $a) {
                $rows[] = [
                    $this->loc($a->created_at), $a->action, $a->actor_name, $a->actor_role, $a->student_number, $a->student_name, $a->window_id,
                    $a->old_status, $a->new_status, $a->reason, $a->ip, $a->meta,
                ];
            }
            $csv = $this->csvOut($ar
                ? ['الوقت', 'الحدث', 'المنفّذ', 'دوره', 'رقم الطالب', 'الطالب', 'رقم الجلسة', 'من حالة', 'إلى حالة', 'السبب', 'IP', 'تفاصيل']
                : ['Time', 'Action', 'Actor', 'Role', 'Student No', 'Student', 'Session', 'From', 'To', 'Reason', 'IP', 'Details'], $rows);
            return $this->ok(['filename' => 'attendance_audit_' . $code . '_' . $stamp . '.csv', 'content' => $csv]);
        }

        return $this->fail($l, 'نوع التصدير غير صالح.', 'Invalid export type.');
    }

    private function auditQuery(int $cid, array $f)
    {
        $q = DB::table('attendance_audit_logs as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.actor_user_id')
            ->leftJoin('students as s', 's.id', '=', 'a.student_id')
            ->leftJoin('users as su', 'su.id', '=', 's.user_id')
            ->where('a.course_id', $cid)
            ->select('a.id', 'a.action', 'a.window_id', 'a.student_id', 'a.actor_role', 'a.old_status', 'a.new_status', 'a.reason', 'a.meta', 'a.ip', 'a.created_at',
                'u.full_name as actor_name', 's.student_number', 'su.full_name as student_name');
        if (!empty($f['action'])) {
            $q->whereIn('a.action', array_filter(array_map('trim', explode(',', (string) $f['action']))));
        }
        if (!empty($f['student_id'])) {
            $q->where('a.student_id', (int) $f['student_id']);
        }
        if (!empty($f['window_id'])) {
            $q->where('a.window_id', (int) $f['window_id']);
        }
        if (!empty($f['from'])) {
            $q->where('a.created_at', '>=', $this->dbTime(Carbon::parse((string) $f['from'], $this->tz())->startOfDay()));
        }
        if (!empty($f['to'])) {
            $q->where('a.created_at', '<=', $this->dbTime(Carbon::parse((string) $f['to'], $this->tz())->endOfDay()));
        }
        return $q;
    }

    /** السجل الدائم للمادة (صفحات). $f: action, student_id, window_id, from, to, page, per_page */
    public function auditList(array $scope, $courseId, array $f, string $l): array
    {
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        $per = max(10, min((int) ($f['per_page'] ?? 40), 100));
        $page = max(1, (int) ($f['page'] ?? 1));
        $total = (int) $this->auditQuery((int) $c->id, $f)->count();
        $items = $this->auditQuery((int) $c->id, $f)->orderByDesc('a.id')->forPage($page, $per)->get()->map(fn ($a) => [
            'id' => (int) $a->id, 'action' => $a->action, 'window_id' => $a->window_id ? (int) $a->window_id : null,
            'actor_name' => $a->actor_name, 'actor_role' => $a->actor_role,
            'student_id' => $a->student_id ? (int) $a->student_id : null, 'student_name' => $a->student_name, 'student_number' => $a->student_number,
            'old_status' => $a->old_status, 'new_status' => $a->new_status, 'reason' => $a->reason,
            'meta' => $a->meta ? json_decode((string) $a->meta, true) : null, 'ip' => $a->ip, 'at' => $this->loc($a->created_at),
        ])->all();
        return $this->ok(['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    // ------------------------------------------------------------------ student

    /** رفض تسجيل الحضور مع تدوينه في السجل الدائم (يُحتسب ضمن الحظر المؤقت). */
    private function reject(array $scope, ?object $w, string $code, string $ar, string $en, int $http, string $l, array $meta = []): array
    {
        $this->audit('checkin_rejected', [
            'course_id' => $w->course_id ?? null, 'window_id' => $w->id ?? null, 'student_id' => $scope['studentId'] ?? null,
            'actor_user_id' => $scope['userId'] ?? null, 'actor_role' => $scope['role'] ?? null, 'reason' => $code,
            'meta' => $meta + ['http' => $http],
        ]);
        return $this->fail($l, $ar, $en, $http);
    }

    /** $d: token, lat, lng, accuracy, device_id */
    public function checkIn(array $scope, array $d, string $l): array
    {
        if (($scope['role'] ?? '') !== 'student') {
            return $this->fail($l, 'تسجيل الحضور متاح للطلاب فقط.', 'Only students can check in.', 403);
        }
        $this->sweep();
        $wid = $this->windowIdFromToken((string) ($d['token'] ?? ''), $w);
        if (!$wid) {
            return $this->reject($scope, null, 'invalid_token', 'رمز QR غير صالح أو منتهي الصلاحية. امسح الرمز الحالي من شاشة أستاذ المادة.', 'This QR code is invalid or expired. Scan the current code.', 422, $l);
        }

        // حظر مؤقت بعد تكرار المحاولات المرفوضة
        $failed = (int) DB::table('attendance_audit_logs')->where('action', 'checkin_rejected')->where('window_id', $w->id)
            ->where('student_id', $scope['studentId'])->where('created_at', '>=', now()->subMinutes(10))->count();
        if ($failed >= (int) $this->cfg('max_failed_attempts')) {
            return $this->fail($l, 'محاولات مرفوضة كثيرة. انتظر ١٠ دقائق أو اطلب من أستاذ المادة تسجيل حضورك يدويًا.', 'Too many rejected attempts. Wait 10 minutes or ask your instructor to mark you manually.', 429);
        }

        if (($w->mode ?? 'qr') === 'manual') {
            return $this->reject($scope, $w, 'manual_mode', 'هذه جلسة حضور يدوي — أستاذ المادة هو من يسجّل الحضور.', 'This session is manual — the instructor records attendance.', 403, $l);
        }
        if ($w->status !== 'open' || strtotime((string) $w->closes_at) <= time()) {
            return $this->reject($scope, $w, 'closed', 'أُغلقت جلسة الحضور.', 'Attendance is closed.', 410, $l);
        }
        $c = Course::where('university_id', $scope['universityId'])->find((int) $w->course_id);
        if (!$c || $c->status !== 'active') {
            return $this->reject($scope, $w, 'no_course', 'المادة غير موجودة.', 'Course not found.', 404, $l);
        }
        if (!$this->isEnrolledFor($w, (int) $scope['studentId'])) {
            return $this->reject($scope, $w, 'not_enrolled', 'أنت غير مسجّل في هذه المادة (أو لست ضمن مجموعة هذه الحصة).', 'You are not enrolled in this course (or not in this session\'s group).', 403, $l);
        }

        // ---- وقت الحصة
        if ($w->slot_start && $w->slot_end && $w->session_date && ($w->kind ?? 'regular') === 'regular') {
            $date = substr((string) $w->session_date, 0, 10);
            $now = $this->localNow();
            $from = $this->localAt($date, (string) $w->slot_start)->subMinutes((int) $this->cfg('early_open_minutes'));
            $until = $this->localAt($date, (string) $w->slot_end)->addMinutes((int) $this->cfg('grace_after_end_minutes'));
            if ($now->lt($from) || $now->gt($until)) {
                return $this->reject($scope, $w, 'out_of_time', 'خارج وقت الحصة (' . $w->slot_start . '–' . $w->slot_end . ').', 'Outside the session time (' . $w->slot_start . '–' . $w->slot_end . ').', 403, $l);
            }
        }

        // ---- الموقع (إجباري)
        if (!isset($d['lat'], $d['lng']) || !is_numeric($d['lat']) || !is_numeric($d['lng'])) {
            return $this->reject($scope, $w, 'no_location', 'يجب تفعيل خدمة الموقع (GPS) لتسجيل حضورك.', 'Location access is required to check in.', 422, $l);
        }
        $lat = (float) $d['lat'];
        $lng = (float) $d['lng'];
        $acc = isset($d['accuracy']) && is_numeric($d['accuracy']) ? (int) round((float) $d['accuracy']) : null;
        if ($acc === null || $acc > (int) $this->cfg('max_accuracy_m')) {
            return $this->reject($scope, $w, 'low_accuracy', 'دقة الموقع ضعيفة. فعّل وضع الدقة العالية في GPS وحاول مرة أخرى.', 'Location accuracy is too low. Turn on precise GPS and retry.', 422, $l, ['accuracy' => $acc]);
        }

        $geo = (bool) $this->cfg('geofence_enabled');
        $campus = $this->campusFor($c, $scope);
        $distCampus = null;
        $distDoctor = null;
        if ($campus) {
            $distCampus = (int) round(self::distanceM($lat, $lng, $campus->lat, $campus->lng));
            if ($geo && $distCampus - min($acc, 50) > $campus->radius) {
                return $this->reject($scope, $w, 'far_campus', 'أنت بعيد عن الكلية (' . $distCampus . 'م). يجب أن تكون داخل نطاق الكلية.', 'You are too far from the campus (' . $distCampus . ' m).', 403, $l, ['distance_campus_m' => $distCampus, 'accuracy' => $acc]);
            }
        }
        if ($w->lat !== null) {
            $distDoctor = (int) round(self::distanceM($lat, $lng, (float) $w->lat, (float) $w->lng));
            if ($geo && $distDoctor - min($acc, 50) > (int) ($w->radius_m ?: $this->cfg('doctor_radius_m'))) {
                return $this->reject($scope, $w, 'far_lecture', 'أنت بعيد عن مكان المحاضرة (' . $distDoctor . 'م).', 'You are too far from the lecture location (' . $distDoctor . ' m).', 403, $l, ['distance_doctor_m' => $distDoctor, 'accuracy' => $acc]);
            }
        }
        if ($geo && !$campus && $w->lat === null) {
            return $this->reject($scope, $w, 'no_reference', 'لا يوجد موقع مرجعي لهذه الجلسة.', 'This session has no reference location.', 422, $l);
        }

        // ---- جهاز واحد لكل طالب
        $deviceId = trim((string) ($d['device_id'] ?? ''));
        $deviceHash = $deviceId !== '' ? hash('sha256', $deviceId . '|' . config('app.key')) : null;
        if ($deviceHash && $this->cfg('one_device_per_student') && DB::table('attendance_records')->where('window_id', $w->id)->where('device_hash', $deviceHash)->where('student_id', '!=', $scope['studentId'])->exists()) {
            return $this->reject($scope, $w, 'device_reused', 'استُخدم هذا الجهاز لتسجيل حضور طالب آخر في المحاضرة نفسها.', 'This device has already checked in another student for this session.', 403, $l, ['device' => substr($deviceHash, 0, 12)]);
        }

        $existing = DB::table('attendance_records')->where('window_id', $w->id)->where('student_id', $scope['studentId'])->first();
        if ($existing && in_array($existing->status, ['present', 'late'], true)) {
            return $this->fail($l, 'تم تسجيل حضورك من قبل.', 'You are already checked in.', 409);
        }
        if ($existing && $existing->status === 'excused') {
            return $this->fail($l, 'سجّلك أستاذ المادة غائبًا بعذر في هذه الحصة.', 'You were recorded as excused for this session.', 409);
        }

        // متأخر = بعد بداية الحصة (أو وقت فتح الجلسة إن لم تكن مرتبطة بحصة) بمقدار late_after_minutes
        $anchor = ($w->slot_start && $w->session_date && ($w->kind ?? 'regular') === 'regular')
            ? $this->localAt(substr((string) $w->session_date, 0, 10), (string) $w->slot_start)->timestamp
            : strtotime((string) $w->opens_at);
        $late = time() > $anchor + 60 * (int) $this->cfg('late_after_minutes');
        $status = $late ? 'late' : 'present';
        $now = now();
        $row = [
            'status' => $status, 'method' => 'qr', 'lat' => round($lat, 7), 'lng' => round($lng, 7), 'accuracy_m' => $acc,
            'distance_campus_m' => $distCampus, 'distance_doctor_m' => $distDoctor, 'device_hash' => $deviceHash,
            'checked_at' => $now, 'updated_at' => $now,
        ];
        if ($existing) {
            DB::table('attendance_records')->where('id', $existing->id)->update($row);
        } else {
            DB::table('attendance_records')->insert($row + ['window_id' => $w->id, 'course_id' => $c->id, 'student_id' => $scope['studentId'], 'created_at' => $now]);
        }
        $this->audit('check_in', [
            'course_id' => $c->id, 'window_id' => $w->id, 'student_id' => $scope['studentId'], 'actor_user_id' => $scope['userId'], 'actor_role' => 'student',
            'old_status' => $existing->status ?? null, 'new_status' => $status,
            'meta' => ['distance_campus_m' => $distCampus, 'distance_doctor_m' => $distDoctor, 'accuracy' => $acc, 'device' => $deviceHash ? substr($deviceHash, 0, 12) : null],
        ]);
        return $this->ok(['status' => $status, 'course' => $this->courseBrief($c), 'checked_at' => $now->toDateTimeString()],
            $late ? 'تم تسجيل حضورك (متأخر).' : 'تم تسجيل حضورك.');
    }

    /** حضور الطالب في جميع مواده + حصص اليوم والقادمة (وهل الجلسة مفتوحة). */
    public function mine(array $scope, string $l): array
    {
        if (($scope['role'] ?? '') !== 'student') {
            return $this->fail($l, 'للطلاب فقط.', 'Students only.', 403);
        }
        $this->sweep();
        $sid = (int) $scope['studentId'];
        $enr = DB::table('course_enrollments as e')->join('courses as c', 'c.id', '=', 'e.course_id')
            ->where('e.student_id', $sid)->where('c.status', 'active')
            ->select('c.id', 'c.code', 'c.name_ar', 'c.name_en', 'e.group_id')->orderBy('c.code')->get();

        $now = $this->localNow();
        $early = (int) $this->cfg('early_open_minutes');
        $grace = (int) $this->cfg('grace_after_end_minutes');
        $today = $now->toDateString();
        $data = [];
        foreach ($enr as $c) {
            $cid = (int) $c->id;
            $gid = $c->group_id ? (int) $c->group_id : null;
            $this->recordMissed($cid);
            $cn = $this->counts($cid, [$sid])[$sid] ?? null;

            $sessions = DB::table('course_sessions')->where('course_id', $cid)
                ->where(function ($q) use ($gid) {
                    $q->whereNull('group_id');
                    if ($gid) {
                        $q->orWhere('group_id', $gid);
                    }
                })->orderBy('day_of_week')->orderBy('start_time')->get();
            [$wmap, $omap] = $this->slotMaps($cid, $today);
            $myRecs = [];
            $wids = array_values(array_filter(array_map(fn ($w) => (int) $w->id, $wmap)));
            if ($wids) {
                foreach (DB::table('attendance_records')->where('student_id', $sid)->whereIn('window_id', $wids)->get() as $r) {
                    $myRecs[(int) $r->window_id] = $r;
                }
            }
            $todayRows = [];
            $upcoming = [];
            for ($i = 0; $i <= 7; $i++) {
                $day = $now->copy()->startOfDay()->addDays($i);
                foreach ($sessions as $s) {
                    if (!$this->slotRunsOn($s, $day)) {
                        continue;
                    }
                    $row = $this->occurrenceRow($s, $day->toDateString(), $wmap, $omap, [], [], $now, $early, $grace);
                    $rec = $row['window_id'] ? ($myRecs[$row['window_id']] ?? null) : null;
                    $row['my_status'] = $rec->status ?? null;
                    $row['my_reason'] = $rec->reason ?? null;
                    $row['can_check_in'] = $row['state'] === 'live' && ($row['window_mode'] ?? 'qr') === 'qr' && !in_array($row['my_status'], ['present', 'late', 'excused'], true);
                    unset($row['can_open'], $row['can_reopen'], $row['students']);
                    if ($i === 0) {
                        $todayRows[] = $row;
                    } elseif (count($upcoming) < 4) {
                        $upcoming[] = $row;
                    }
                }
            }
            usort($todayRows, fn ($a, $b) => strcmp($a['start'], $b['start']));

            $openQ = DB::table('attendance_windows')->where('course_id', $cid)->where('status', 'open')->where('closes_at', '>', now())->where('mode', 'qr')
                ->where(function ($q) use ($gid) {
                    $q->whereNull('group_id');
                    if ($gid) {
                        $q->orWhere('group_id', $gid);
                    }
                });
            $recent = DB::table('attendance_records as r')->join('attendance_windows as w', 'w.id', '=', 'r.window_id')
                ->where('r.course_id', $cid)->where('r.student_id', $sid)->whereNull('w.voided_at')
                ->orderByDesc('w.id')->limit(10)->get(['w.id as window_id', 'w.opens_at', 'w.session_date', 'w.slot_start', 'w.slot_end', 'w.title', 'r.status', 'r.checked_at', 'r.reason', 'r.excuse_status'])
                ->map(fn ($r) => [
                    'window_id' => (int) $r->window_id, 'opens_at' => $r->opens_at, 'date' => $r->session_date ? substr((string) $r->session_date, 0, 10) : substr((string) $this->loc($r->opens_at), 0, 10),
                    'start' => $r->slot_start, 'end' => $r->slot_end, 'title' => $r->title, 'status' => $r->status, 'checked_at' => $r->checked_at, 'reason' => $r->reason, 'excuse_status' => $r->excuse_status,
                ])->all();

            $data[] = array_merge([
                'course'   => $this->courseBrief($c),
                'present'  => $cn['present'] ?? 0,
                'late'     => $cn['late'] ?? 0,
                'absent'   => $cn['absent'] ?? 0,
                'excused'  => $cn['excused'] ?? 0,
                'open_now' => $openQ->exists(),
                'today'    => $todayRows,
                'upcoming' => $upcoming,
                'recent'   => $recent,
            ], $this->standing($cn));
        }
        return $this->ok([
            'limits'     => ['max_absence_percent' => (float) $this->cfg('max_absence_percent'), 'warn_absence_percent' => (float) $this->cfg('warn_absence_percent')],
            'server_now' => time(),
            'local_now'  => $now->format('Y-m-d H:i'),
            'courses'    => $data,
        ]);
    }

    /** سجل الطالب الكامل في مادة: كل حصة بحالتها وسببها + الحصص التي لم تنعقد + إمكانية تقديم عذر. */
    public function history(array $scope, $courseId, string $l): array
    {
        if (($scope['role'] ?? '') !== 'student') {
            return $this->fail($l, 'للطلاب فقط.', 'Students only.', 403);
        }
        $sid = (int) $scope['studentId'];
        $cid = (int) $courseId;
        $enr = DB::table('course_enrollments')->where('course_id', $cid)->where('student_id', $sid)->first();
        $c = $enr ? Course::where('university_id', $scope['universityId'])->find($cid) : null;
        if (!$c) {
            return $this->fail($l, 'أنت غير مسجّل في هذه المادة.', 'You are not enrolled in this course.', 404);
        }
        $this->sweep($cid);
        $this->recordMissed($cid);
        $days = (int) $this->cfg('excuse_window_days');
        $limitOk = function (?string $date) use ($days) {
            if ($days <= 0 || !$date) {
                return true;
            }
            return !$this->localNow()->gt(Carbon::parse($date, $this->tz())->addDays($days)->endOfDay());
        };
        $weekDays = self::DAYS_AR;
        $records = DB::table('attendance_records as r')->join('attendance_windows as w', 'w.id', '=', 'r.window_id')
            ->where('r.course_id', $cid)->where('r.student_id', $sid)->orderByDesc('w.id')->limit(300)
            ->get(['r.window_id', 'r.status', 'r.method', 'r.checked_at', 'r.reason', 'r.excuse_status', 'r.excuse_text', 'r.excuse_review_note',
                'w.opens_at', 'w.session_date', 'w.slot_start', 'w.slot_end', 'w.title', 'w.kind', 'w.voided_at'])
            ->map(function ($r) use ($limitOk) {
                $date = $r->session_date ? substr((string) $r->session_date, 0, 10) : substr((string) $this->loc($r->opens_at), 0, 10);
                return [
                    'window_id' => (int) $r->window_id, 'date' => $date, 'day_of_week' => (int) Carbon::parse($date)->dayOfWeekIso,
                    'start' => $r->slot_start, 'end' => $r->slot_end, 'title' => $r->title, 'kind' => $r->kind ?? 'regular',
                    'status' => $r->status, 'method' => $r->method, 'checked_local' => $this->loc($r->checked_at),
                    'reason' => $r->reason, 'excuse_status' => $r->excuse_status, 'excuse_text' => $r->excuse_text, 'excuse_review_note' => $r->excuse_review_note,
                    'can_excuse' => $r->status === 'absent' && !$r->excuse_status && empty($r->voided_at) && $limitOk($date),
                ];
            })->all();

        $gid = $enr->group_id ? (int) $enr->group_id : null;
        $notHeld = DB::table('attendance_session_outcomes as o')->join('course_sessions as s', 's.id', '=', 'o.course_session_id')
            ->where('o.course_id', $cid)->where('o.session_date', '>=', $this->localNow()->subDays(60)->toDateString())
            ->where(function ($q) use ($gid) {
                $q->whereNull('s.group_id');
                if ($gid) {
                    $q->orWhere('s.group_id', $gid);
                }
            })->orderByDesc('o.session_date')->limit(100)
            ->get(['o.session_date', 'o.slot_start', 'o.slot_end', 'o.status', 'o.reason', 's.room'])
            ->map(fn ($o) => ['date' => substr((string) $o->session_date, 0, 10), 'start' => $o->slot_start, 'end' => $o->slot_end, 'status' => $o->status, 'reason' => $o->reason, 'room' => $o->room])->all();

        $cn = $this->counts($cid, [$sid])[$sid] ?? null;
        return $this->ok(array_merge([
            'course'  => $this->courseBrief($c),
            'present' => $cn['present'] ?? 0, 'late' => $cn['late'] ?? 0, 'absent' => $cn['absent'] ?? 0, 'excused' => $cn['excused'] ?? 0,
            'limits'  => ['max_absence_percent' => (float) $this->cfg('max_absence_percent'), 'warn_absence_percent' => (float) $this->cfg('warn_absence_percent')],
            'excuse_window_days' => $days,
            'records' => $records,
            'not_held' => $notHeld,
        ], $this->standing($cn)));
    }

    // ------------------------------------------------------------------ campus locations

    public function locations(array $scope): array
    {
        $q = DB::table('faculties')->where('university_id', $scope['universityId']);
        if ($scope['role'] !== 'university') {
            $q->where('id', (int) ($scope['facultyId'] ?? 0));
        }
        $data = $q->orderBy('name_ar')->get()->map(fn ($f) => [
            'faculty_id' => (int) $f->id,
            'name'       => $f->name_ar ?: $f->name_en,
            'lat'        => $f->campus_lat !== null ? (float) $f->campus_lat : null,
            'lng'        => $f->campus_lng !== null ? (float) $f->campus_lng : null,
            'radius_m'   => (int) ($f->campus_radius_m ?: $this->cfg('default_campus_radius_m')),
            'is_set'     => $f->campus_lat !== null,
            'can_edit'   => in_array($scope['role'], ['university', 'faculty'], true),
        ])->all();
        return $this->ok($data);
    }

    public function setLocation(array $scope, $facultyId, array $d, string $l): array
    {
        if (!in_array($scope['role'], ['university', 'faculty'], true)) {
            return $this->fail($l, 'تحديد موقع الكلية متاح للكلية أو الجامعة فقط.', 'Only the faculty or university can set the campus location.', 403);
        }
        $f = DB::table('faculties')->where('university_id', $scope['universityId'])->where('id', (int) $facultyId)->first();
        if (!$f) {
            return $this->fail($l, 'الكلية غير موجودة.', 'Faculty not found.', 404);
        }
        if ($scope['role'] === 'faculty' && (int) $scope['facultyId'] !== (int) $f->id) {
            return $this->fail($l, 'هذه ليست كليتك.', 'Not your faculty.', 403);
        }
        DB::table('faculties')->where('id', $f->id)->update([
            'campus_lat'      => round((float) $d['lat'], 7),
            'campus_lng'      => round((float) $d['lng'], 7),
            'campus_radius_m' => (int) ($d['radius_m'] ?? $this->cfg('default_campus_radius_m')),
            'updated_at'      => now(),
        ]);
        $this->actorAudit($scope, 'campus_location', ['meta' => ['faculty_id' => (int) $f->id, 'lat' => round((float) $d['lat'], 7), 'lng' => round((float) $d['lng'], 7), 'radius_m' => (int) ($d['radius_m'] ?? $this->cfg('default_campus_radius_m'))]]);
        return array_merge($this->locations($scope), ['message' => $this->ar($l) ? 'تم حفظ موقع الكلية.' : 'Campus location saved.']);
    }
}
