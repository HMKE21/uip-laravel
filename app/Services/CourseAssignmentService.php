<?php

namespace App\Services;

use App\Models\Course;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * التكليفات والتسليمات (course_assignments / assignment_submissions) — المنطق الاحترافي الكامل.
 *
 *  الصلاحيات
 *   - الإنشاء/التعديل/الحذف/التصحيح/التمديد/الإغلاق/إعلان الدرجات/التصدير/السجل: لمديري المادة فقط (CourseService::manageableCourse).
 *   - الطالب المسجّل في المادة: يرى التكليفات المنشورة (ولا يرى تكليف المجموعة إلا أعضاؤها)، ويسلّم، ويطّلع على سجل نسخه.
 *
 *  الوقت
 *   - أي موعد يكتبه أستاذ المادة يُفسَّر بتوقيت المؤسسة (config assignments.timezone) ويُخزَّن بتوقيت التطبيق،
 *     وتُعاد جميع الأوقات إلى الواجهة بتوقيت المؤسسة (Y-m-d H:i) + *_ts (unix) للعدّادات.
 *   - مهلة سماح لدقائق قليلة بعد الموعد (grace_minutes) قبل اعتبار التسليم متأخرًا.
 *
 *  القواعد
 *   - نشر مجدول (publish_at) + إشعار تلقائي؛ إغلاق يدوي (closed_at) يمنع التسليم ويُبقي التصحيح متاحًا.
 *   - التسليم المتأخر: مسموح/ممنوع (allow_late)، حد أقصى للتأخير (late_until)، خصم % عن كل يوم (late_penalty_per_day/max).
 *   - محاولات محدودة (max_attempts)، نوع التسليم (نص/ملف/كلاهما)، امتدادات وحجم لكل تكليف.
 *   - تمديد فردي لطالب بعينه بسبب مكتوب. الإرجاع للتعديل لا يُحتسب محاولةً ولا يعيد حساب الخصم.
 *   - كل نسخة سلّمها الطالب تُحفظ (assignment_submission_versions) ولا تُحذف عند إعادة التسليم.
 *   - درجة الطالب: raw_score (التي منحها المصحّح) ← score = بعد خصم التأخير (دفتر الدرجات يقرأ score).
 *   - إخفاء الدرجات إلى أن يعلنها أستاذ المادة (grades_released).
 *   - كشف تطابق التسليمات (content_hash) + سجل دائم لكل حدث (assignment_audit_logs) + تصدير CSV.
 *   - تذكيرات الموعد + إشعار النشر المجدول: assignments:notify (publishDue / sendReminders).
 *
 * جميع الدوال تُرجع array: ['success' => bool, 'message' => ..., 'code' => ..., 'data' => ...].
 */
class CourseAssignmentService
{
    /** امتدادات ملف أستاذ المادة. */
    public const ATTACH_ALLOWED = ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx', 'csv', 'txt', 'zip', 'jpg', 'jpeg', 'png'];
    /** امتدادات تسليم الطالب (تشمل ملفات الشيفرة البرمجية). */
    public const SUBMIT_ALLOWED = ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx', 'csv', 'txt', 'md', 'zip', 'jpg', 'jpeg', 'png', 'py', 'java', 'c', 'cpp', 'js', 'ipynb', 'sql'];
    public const SUBMISSION_TYPES = ['text', 'file', 'both'];

    private const PREVIEW = [
        'pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'txt' => 'text/plain; charset=UTF-8',
    ];

    private const BLOCK_MESSAGES = [
        'graded'             => ['تم تصحيح تسليمك بالفعل ولا يمكن تعديله.', 'Your submission has been graded and can no longer be changed.', 409],
        'closed'             => ['التسليم مغلق لهذا التكليف.', 'Submissions are closed for this assignment.', 403],
        'attempts_exhausted' => ['استنفدت عدد المحاولات المسموح بها.', 'You have used all allowed attempts.', 403],
        'deadline_passed'    => ['انتهى موعد التسليم.', 'The deadline has passed.', 403],
        'late_cutoff'        => ['انتهت مهلة التسليم المتأخر.', 'The late-submission window has ended.', 403],
    ];

    public function __construct(
        private CourseService $courses,
        private FileUploadService $uploader,
        private NotificationService $notifications
    ) {
    }

    // ------------------------------------------------------------------ helpers

    private function ar(string $l): bool
    {
        return $l === 'ar';
    }

    private function fail(string $l, string $ar, string $en, int $code = 422, $data = null): array
    {
        return ['success' => false, 'message' => $this->ar($l) ? $ar : $en, 'code' => $code, 'data' => $data];
    }

    private function ok($data = null, string $msg = 'OK'): array
    {
        return ['success' => true, 'message' => $msg, 'data' => $data];
    }

    private static function ext(?string $name): string
    {
        return strtolower((string) pathinfo((string) $name, PATHINFO_EXTENSION));
    }

    private function courseLabel(Course $c): string
    {
        return $c->code . ' — ' . ($c->name_ar ?: $c->name_en);
    }

    private function tz(): string
    {
        return (string) (config('assignments.timezone') ?: 'Africa/Cairo');
    }

    private function appTz(): string
    {
        return (string) config('app.timezone', 'UTC');
    }

    /** مُدخل من الواجهة (بتوقيت المؤسسة أو ISO مع offset) ← قيمة للتخزين بتوقيت التطبيق. تُرجع null إذا كان فارغًا أو غير صالح. */
    private function toDb($v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return Carbon::parse((string) $v, $this->tz())->setTimezone($this->appTz())->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function validDate($v): bool
    {
        if ($v === null || $v === '') {
            return true;
        }
        try {
            Carbon::parse((string) $v, $this->tz());
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** قيمة مخزَّنة (توقيت التطبيق) ← توقيت المؤسسة Y-m-d H:i. */
    private function loc($v): ?string
    {
        if (!$v) {
            return null;
        }
        try {
            return Carbon::parse((string) $v, $this->appTz())->setTimezone($this->tz())->format('Y-m-d H:i');
        } catch (\Throwable $e) {
            return (string) $v;
        }
    }

    private function ts($v): ?int
    {
        if (!$v) {
            return null;
        }
        try {
            return Carbon::parse((string) $v, $this->appTz())->timestamp;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function num($v): ?float
    {
        return $v === null ? null : round((float) $v, 2);
    }

    private function graceSeconds(): int
    {
        return max(0, (int) config('assignments.grace_minutes', 2)) * 60;
    }

    private function bool($v): bool
    {
        return filter_var($v, FILTER_VALIDATE_BOOLEAN);
    }

    /** CSV injection: أي خلية تبدأ برمز معادلة تُحوَّل إلى نص. */
    private function csvCell($v): string
    {
        $s = (string) ($v ?? '');
        return $s !== '' && strpbrk($s[0], "=+-@\t\r") !== false ? "'" . $s : $s;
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
        return (string) $csv;
    }

    /** @return array{0: Course, 1: bool}|array [course, canManage] أو array تحتوي على success=false */
    private function access(array $scope, $courseId, string $l)
    {
        if ($scope['role'] === 'student') {
            $c = Course::where('university_id', $scope['universityId'])->find((int) $courseId);
            if (!$c || $c->status !== 'active') {
                return $this->fail($l, 'المادة غير موجودة.', 'Course not found.', 404);
            }
            if (!DB::table('course_enrollments')->where('course_id', $c->id)->where('student_id', $scope['studentId'])->exists()) {
                return $this->fail($l, 'يجب أن تكون مسجّلًا في المادة.', 'You must be enrolled in this course.', 403);
            }
            return [$c, false];
        }
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        return is_array($c) ? $c : [$c, true];
    }

    private function studentGroup(int $courseId, int $studentId): ?int
    {
        $g = DB::table('course_enrollments')->where('course_id', $courseId)->where('student_id', $studentId)->value('group_id');
        return $g ? (int) $g : null;
    }

    /** يظهر التكليف للطالب إذا كان: منشورًا + حلّ وقت نشره + (للجميع أو لمجموعته). */
    private function visibleToStudent(object $a, ?int $studentGroup): bool
    {
        if ($a->status !== 'published') {
            return false;
        }
        if ($a->publish_at && $this->ts($a->publish_at) > time()) {
            return false;
        }
        return !$a->group_id || (int) $a->group_id === (int) $studentGroup;
    }

    private function findAssignment(Course $course, $aid, bool $canManage, ?array $scope = null)
    {
        $a = DB::table('course_assignments')->where('course_id', $course->id)->where('id', (int) $aid)->first();
        if (!$a) {
            return null;
        }
        if (!$canManage) {
            $g = $scope && !empty($scope['studentId']) ? $this->studentGroup((int) $course->id, (int) $scope['studentId']) : null;
            if (!$this->visibleToStudent($a, $g)) {
                return null;
            }
        }
        return $a;
    }

    private function deleteStored(?string $path, string $category): void
    {
        if (!$path) {
            return;
        }
        $full = public_path(ltrim($path, '/'));
        $root = realpath(public_path((string) config("upload.paths.{$category}", 'uploads/' . $category)));
        $real = is_file($full) ? realpath($full) : false;
        if ($real && $root && str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            \App\Support\SafePath::delete($real);
        }
    }

    /** هل ما زال الملف مستخدمًا في نسخة أخرى أو في التسليم الحالي؟ (يُفحص قبل الحذف). */
    private function fileStillReferenced(string $path, ?int $exceptVersionId = null): bool
    {
        if (DB::table('assignment_submissions')->where('file_path', $path)->exists()) {
            return true;
        }
        $q = DB::table('assignment_submission_versions')->where('file_path', $path);
        if ($exceptVersionId) {
            $q->where('id', '!=', $exceptVersionId);
        }
        return $q->exists();
    }

    /** @return array|array{success:false} بيانات الملف المخزَّن أو خطأ */
    private function storeFile($file, Course $course, string $category, array $allowed, string $l, ?int $maxKb = null)
    {
        try {
            $cap = (int) config('upload.course_assignments_max_kb', 20480);
            return $this->uploader->store($file, $category, 'c' . $course->id, $maxKb ? min($maxKb, $cap) : null, $allowed, $cap);
        } catch (\RuntimeException $e) {
            return $this->fail($l, 'تعذّر رفع الملف: ' . $e->getMessage(), $e->getMessage());
        }
    }

    private function fileResponse(?string $path, ?string $name, string $category, bool $wantInline, string $l): array
    {
        $full = $path ? public_path(ltrim($path, '/')) : null;
        $root = realpath(public_path((string) config("upload.paths.{$category}", 'uploads/' . $category)));
        $real = $full && is_file($full) ? realpath($full) : false;
        if (!$real || !$root || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            return $this->fail($l, 'الملف غير موجود.', 'File not found.', 404);
        }
        $ext = self::ext($name);
        return [
            'success' => true,
            'path'    => $real,
            'name'    => $name ?: ('file.' . $ext),
            'mime'    => self::PREVIEW[$ext] ?? 'application/octet-stream',
            'inline'  => $wantInline && isset(self::PREVIEW[$ext]),
        ];
    }

    /**
     * بصمة المحتوى (نص مُطبَّع + ملف) لكشف تطابق التسليمات.
     * النص القصير جدًا ("تم"، "." …) من دون ملف لا تُحسب له بصمة تجنبًا للتطابقات الكاذبة.
     */
    private function contentHash(?string $body, ?string $filePath): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', mb_strtolower((string) $body)));
        $fh = '';
        if ($filePath) {
            $full = public_path(ltrim($filePath, '/'));
            if (is_file($full)) {
                $fh = (string) @sha1_file($full);
            }
        }
        if ($fh === '' && mb_strlen($text) < 20) {
            return null;
        }
        return sha1($text . '|' . $fh);
    }

    private function groupNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        return $ids ? DB::table('course_groups')->whereIn('id', $ids)->pluck('name', 'id')->all() : [];
    }

    // ------------------------------------------------------------------ audit

    /** سجل دائم append-only. فشل التسجيل لا يُفشل العملية. */
    private function audit(?array $scope, int $courseId, ?int $assignmentId, ?int $studentId, string $action, array $meta = []): void
    {
        try {
            DB::table('assignment_audit_logs')->insert([
                'course_id'     => $courseId,
                'assignment_id' => $assignmentId,
                'student_id'    => $studentId,
                'actor_user_id' => $scope['userId'] ?? null,
                'actor_role'    => $scope['role'] ?? 'system',
                'action'        => $action,
                'meta'          => $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
                'ip'            => function_exists('request') && request() ? request()->ip() : null,
                'created_at'    => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('assignment audit failed: ' . $e->getMessage());
        }
    }

    // ------------------------------------------------------------------ status logic

    /** خصم التأخير (%) بحسب دقائق التأخير: late_penalty_per_day عن كل يوم (أو جزء منه) بحد أقصى late_penalty_max. */
    private function penaltyPercent(object $a, int $lateMinutes): float
    {
        $per = (float) ($a->late_penalty_per_day ?? 0);
        if ($per <= 0 || $lateMinutes <= 0) {
            return 0.0;
        }
        $days = (int) ceil($lateMinutes / 1440);
        $max = min(100.0, max(0.0, (float) ($a->late_penalty_max ?? 100)));
        return round(min($max, $per * $days), 2);
    }

    /** دقائق التأخير إذا تم التسليم الآن (0 إذا كان في الموعد أو ضمن مهلة السماح). */
    private function lateMinutesNow(?int $effDue): int
    {
        if ($effDue === null) {
            return 0;
        }
        $now = time();
        return $now > $effDue + $this->graceSeconds() ? (int) ceil(($now - $effDue) / 60) : 0;
    }

    /** الموعد الفعلي للطالب: موعد تمديده إذا كان أبعد من موعد التكليف. */
    private function effectiveDue(object $a, ?object $ext): ?int
    {
        $due = $a->due_at ? $this->ts($a->due_at) : null;
        $e = $ext ? $this->ts($ext->due_at) : null;
        return ($e !== null && ($due === null || $e > $due)) ? $e : $due;
    }

    /**
     * حالة التكليف لدى الطالب + هل يمكنه التسليم، وإن لم يمكنه فلماذا.
     * الترتيب مقصود: المصحَّح مغلق دائمًا، والمُرجَع للتعديل مفتوح حتى لو أُغلق التسليم (لأن أستاذ المادة هو من طلب التعديل).
     * @return array{state:string,can_submit:bool,block_reason:?string,eff_due:?int,past:bool,grade_hidden:bool}
     */
    private function studentView(object $a, ?object $sub, ?object $ext): array
    {
        $now = time();
        $grace = $this->graceSeconds();
        $eff = $this->effectiveDue($a, $ext);
        $past = $eff !== null && $now > $eff + $grace;
        $lateUntil = $a->late_until ? $this->ts($a->late_until) : null;
        if ($lateUntil !== null && $eff !== null && $lateUntil < $eff) {
            $lateUntil = $eff;
        }
        $closed = !empty($a->closed_at);
        $max = $a->max_attempts ? (int) $a->max_attempts : null;
        $attempts = $sub ? (int) $sub->attempts : 0;
        $released = (bool) ($a->grades_released ?? true);

        $can = false;
        $reason = null;
        if ($sub && $sub->status === 'graded') {
            $reason = 'graded';
        } elseif ($sub && $sub->status === 'returned') {
            $can = true;
        } elseif ($closed) {
            $reason = 'closed';
        } elseif ($sub && $max !== null && $attempts >= $max) {
            $reason = 'attempts_exhausted';
        } elseif ($past && !$a->allow_late) {
            $reason = 'deadline_passed';
        } elseif ($past && $lateUntil !== null && $now > $lateUntil + $grace) {
            $reason = 'late_cutoff';
        } else {
            $can = true;
        }

        if ($sub) {
            $state = $sub->status === 'graded' ? ($released ? 'graded' : 'submitted') : ($sub->status === 'returned' ? 'returned' : 'submitted');
        } else {
            $state = $can ? ($past ? 'late_open' : 'open') : 'missed';
        }
        return [
            'state' => $state, 'can_submit' => $can, 'block_reason' => $reason, 'eff_due' => $eff, 'past' => $past,
            'grade_hidden' => (bool) ($sub && $sub->status === 'graded' && !$released),
        ];
    }

    /** حالة التكليف لدى أستاذ المادة: draft | scheduled | closed | past_due | open. */
    private function scheduleState(object $a): string
    {
        if ($a->status === 'draft') {
            return 'draft';
        }
        if ($a->publish_at && $this->ts($a->publish_at) > time()) {
            return 'scheduled';
        }
        if (!empty($a->closed_at)) {
            return 'closed';
        }
        $due = $a->due_at ? $this->ts($a->due_at) : null;
        return $due !== null && time() > $due + $this->graceSeconds() ? 'past_due' : 'open';
    }

    // ------------------------------------------------------------------ presenting

    private function allowedExts(object $a): array
    {
        $list = array_values(array_filter(array_map('trim', explode(',', strtolower((string) ($a->allowed_extensions ?? ''))))));
        $list = array_values(array_intersect($list, self::SUBMIT_ALLOWED));
        return $list ?: self::SUBMIT_ALLOWED;
    }

    private function presentAssignment(object $a, bool $canManage, ?object $sub, ?object $ext = null, array $extra = [], array $groups = []): array
    {
        $view = $canManage ? null : $this->studentView($a, $sub, $ext);
        $eff = $view['eff_due'] ?? null;
        $max = $a->max_attempts ? (int) $a->max_attempts : null;
        $attempts = $sub ? (int) $sub->attempts : 0;
        $row = [
            'id'                   => (int) $a->id,
            'course_id'            => (int) $a->course_id,
            'title'                => $a->title,
            'body'                 => $a->body,
            'due_at'               => $this->loc($a->due_at),
            'due_ts'               => $a->due_at ? $this->ts($a->due_at) : null,
            'publish_at'           => $this->loc($a->publish_at),
            'late_until'           => $this->loc($a->late_until),
            'is_past_due'          => $a->due_at ? time() > $this->ts($a->due_at) + $this->graceSeconds() : false,
            'max_score'            => $this->num($a->max_score),
            'weight'               => $this->num($a->weight),
            'allow_late'           => (bool) $a->allow_late,
            'late_penalty_per_day' => $this->num($a->late_penalty_per_day ?? 0),
            'late_penalty_max'     => $this->num($a->late_penalty_max ?? 100),
            'max_attempts'         => $max,
            'submission_type'      => $a->submission_type ?: 'both',
            'allowed_extensions'   => $this->allowedExts($a),
            'max_file_mb'          => $a->max_file_mb ? (int) $a->max_file_mb : (int) config('assignments.max_file_mb', 20),
            'group_id'             => $a->group_id ? (int) $a->group_id : null,
            'group_name'           => $a->group_id ? ($groups[(int) $a->group_id] ?? null) : null,
            'closed'               => !empty($a->closed_at),
            'closed_at'            => $this->loc($a->closed_at),
            'grades_released'      => (bool) ($a->grades_released ?? true),
            'status'               => $a->status,
            'has_file'             => !empty($a->file_path),
            'file_name'            => $a->file_name,
            'file_size'            => $a->file_size !== null ? (int) $a->file_size : null,
            'created_at'           => $this->loc($a->created_at),
            'can_manage'           => $canManage,
            'schedule_state'       => $canManage ? $this->scheduleState($a) : null,
            'state'                => $view['state'] ?? null,
            'can_submit'           => $view['can_submit'] ?? null,
            'block_reason'         => $view['block_reason'] ?? null,
            'grade_hidden'         => $view['grade_hidden'] ?? false,
            'effective_due_at'     => $eff !== null ? Carbon::createFromTimestamp($eff, $this->tz())->format('Y-m-d H:i') : null,
            'effective_due_ts'     => $eff,
            'extension'            => $ext ? ['due_at' => $this->loc($ext->due_at), 'reason' => $ext->reason] : null,
            'attempts_used'        => $canManage ? null : $attempts,
            'attempts_left'        => (!$canManage && $max !== null) ? max(0, $max - $attempts) : null,
            'submission'           => $sub ? $this->presentSubmission($sub, !$canManage, !$canManage && ($view['grade_hidden'] ?? false)) : null,
        ];
        return array_merge($row, $extra);
    }

    private function presentSubmission(object $s, bool $mine = false, bool $hideGrade = false): array
    {
        return [
            'id'              => (int) $s->id,
            'assignment_id'   => (int) $s->assignment_id,
            'student_id'      => (int) $s->student_id,
            'body'            => $s->body,
            'has_file'        => !empty($s->file_path),
            'file_name'       => $s->file_name,
            'file_size'       => $s->file_size !== null ? (int) $s->file_size : null,
            'submitted_at'    => $this->loc($s->submitted_at),
            'is_late'         => (bool) $s->is_late,
            'late_minutes'    => (int) ($s->late_minutes ?? 0),
            'attempts'        => (int) $s->attempts,
            'status'          => ($hideGrade && $s->status === 'graded') ? 'submitted' : $s->status,
            'score'           => $hideGrade ? null : $this->num($s->score),
            'raw_score'       => $hideGrade ? null : $this->num($s->raw_score ?? $s->score),
            'penalty_percent' => $hideGrade ? 0.0 : $this->num($s->penalty_percent ?? 0),
            'feedback'        => ($hideGrade && $s->status === 'graded') ? null : $s->feedback,
            'graded_at'       => $hideGrade ? null : $this->loc($s->graded_at),
        ];
    }

    // ------------------------------------------------------------------ reads

    public function list(array $scope, $courseId, string $l): array
    {
        $acc = $this->access($scope, $courseId, $l);
        if (isset($acc['success'])) {
            return $acc;
        }
        [$course, $canManage] = $acc;

        $q = DB::table('course_assignments')->where('course_id', $course->id)->orderByRaw('due_at IS NULL')->orderBy('due_at')->orderByDesc('id');
        if (!$canManage) {
            $myGroup = $this->studentGroup((int) $course->id, (int) $scope['studentId']);
            $q->where('status', 'published')
                ->where(function ($w) {
                    $w->whereNull('publish_at')->orWhere('publish_at', '<=', now());
                })
                ->where(function ($w) use ($myGroup) {
                    $w->whereNull('group_id');
                    if ($myGroup) {
                        $w->orWhere('group_id', $myGroup);
                    }
                });
        }
        $rows = $q->get();
        $groups = $this->groupNames($rows->pluck('group_id')->all());

        $subs = collect();
        $exts = collect();
        $stats = [];
        $extCounts = [];
        if ($canManage) {
            $enrolledAll = (int) DB::table('course_enrollments')->where('course_id', $course->id)->count();
            $enrolledBy = DB::table('course_enrollments')->where('course_id', $course->id)->whereNotNull('group_id')
                ->select('group_id', DB::raw('COUNT(*) n'))->groupBy('group_id')->pluck('n', 'group_id')->all();
            $agg = [];
            foreach (DB::table('assignment_submissions')->where('course_id', $course->id)
                ->select('assignment_id', 'status', DB::raw('COUNT(*) n'), DB::raw('SUM(is_late) late'), DB::raw('AVG(score) avg_score'))
                ->groupBy('assignment_id', 'status')->get() as $r) {
                $agg[(int) $r->assignment_id][$r->status] = ['n' => (int) $r->n, 'late' => (int) $r->late, 'avg' => $r->avg_score];
            }
            foreach ($rows as $a) {
                $c = $agg[(int) $a->id] ?? [];
                $submitted = array_sum(array_column($c, 'n'));
                $enrolled = $a->group_id ? (int) ($enrolledBy[(int) $a->group_id] ?? 0) : $enrolledAll;
                $stats[(int) $a->id] = [
                    'enrolled'  => $enrolled,
                    'submitted' => $submitted,
                    'graded'    => $c['graded']['n'] ?? 0,
                    'to_grade'  => $c['submitted']['n'] ?? 0,
                    'returned'  => $c['returned']['n'] ?? 0,
                    'missing'   => max(0, $enrolled - $submitted),
                    'late'      => (int) array_sum(array_column($c, 'late')),
                    'avg_score' => isset($c['graded']['avg']) ? round((float) $c['graded']['avg'], 2) : null,
                ];
            }
            $extCounts = DB::table('assignment_extensions')->whereIn('assignment_id', $rows->pluck('id')->all())
                ->select('assignment_id', DB::raw('COUNT(*) n'))->groupBy('assignment_id')->pluck('n', 'assignment_id')->all();
        } else {
            $subs = DB::table('assignment_submissions')->where('course_id', $course->id)->where('student_id', $scope['studentId'])->get()->keyBy('assignment_id');
            $exts = DB::table('assignment_extensions')->where('student_id', $scope['studentId'])->whereIn('assignment_id', $rows->pluck('id')->all())->get()->keyBy('assignment_id');
        }

        $data = [];
        foreach ($rows as $a) {
            $extra = $canManage ? ['stats' => $stats[(int) $a->id], 'extensions_count' => (int) ($extCounts[(int) $a->id] ?? 0)] : [];
            $data[] = $this->presentAssignment($a, $canManage, $subs->get($a->id), $exts->get($a->id), $extra, $groups);
        }
        return $this->ok($data);
    }

    /** مهام الطالب في جميع مواده + server_now (للعدّادات دون الاعتماد على ساعة الجهاز). */
    public function mine(array $scope, string $l): array
    {
        if ($scope['role'] !== 'student') {
            return $this->fail($l, 'للطلاب فقط.', 'Students only.', 403);
        }
        $rows = DB::table('course_assignments as a')
            ->join('course_enrollments as e', function ($j) use ($scope) {
                $j->on('e.course_id', '=', 'a.course_id')->where('e.student_id', '=', $scope['studentId']);
            })
            ->join('courses as c', 'c.id', '=', 'a.course_id')
            ->where('a.status', 'published')->where('c.status', 'active')
            ->where(function ($w) {
                $w->whereNull('a.publish_at')->orWhere('a.publish_at', '<=', now());
            })
            ->where(function ($w) {
                $w->whereNull('a.group_id')->orWhereColumn('a.group_id', 'e.group_id');
            })
            ->select('a.*', 'c.code as course_code', 'c.name_ar as course_name_ar', 'c.name_en as course_name_en')
            ->orderByRaw('a.due_at IS NULL')->orderBy('a.due_at')->get();
        $subs = DB::table('assignment_submissions')->where('student_id', $scope['studentId'])->get()->keyBy('assignment_id');
        $exts = DB::table('assignment_extensions')->where('student_id', $scope['studentId'])->get()->keyBy('assignment_id');
        $groups = $this->groupNames($rows->pluck('group_id')->all());

        $data = [];
        foreach ($rows as $a) {
            $data[] = $this->presentAssignment($a, false, $subs->get($a->id), $exts->get($a->id), [
                'course' => ['id' => (int) $a->course_id, 'code' => $a->course_code, 'name' => $a->course_name_ar ?: $a->course_name_en],
            ], $groups);
        }
        return $this->ok(['server_now' => time(), 'items' => $data]);
    }

    // ------------------------------------------------------------------ files & history

    public function attachment(array $scope, $courseId, $aid, bool $wantInline, string $l): array
    {
        $acc = $this->access($scope, $courseId, $l);
        if (isset($acc['success'])) {
            return $acc;
        }
        [$course, $canManage] = $acc;
        $a = $this->findAssignment($course, $aid, $canManage, $scope);
        if (!$a || !$a->file_path) {
            return $this->fail($l, 'الملف غير موجود.', 'File not found.', 404);
        }
        return $this->fileResponse($a->file_path, $a->file_name, 'course_assignments', $wantInline, $l);
    }

    public function submissionFile(array $scope, $courseId, $aid, $studentId, bool $wantInline, string $l): array
    {
        $acc = $this->access($scope, $courseId, $l);
        if (isset($acc['success'])) {
            return $acc;
        }
        [$course, $canManage] = $acc;
        // الطالب يفتح ملفه فقط؛ والمدير يفتح أي ملف في مادته.
        if (!$canManage && (int) $studentId !== (int) $scope['studentId']) {
            return $this->fail($l, 'غير مسموح لك.', 'Not allowed.', 403);
        }
        $a = $this->findAssignment($course, $aid, $canManage, $scope);
        if (!$a) {
            return $this->fail($l, 'التكليف غير موجود.', 'Assignment not found.', 404);
        }
        $s = DB::table('assignment_submissions')->where('assignment_id', $a->id)->where('student_id', (int) $studentId)->first();
        if (!$s || !$s->file_path) {
            return $this->fail($l, 'الملف غير موجود.', 'File not found.', 404);
        }
        if ($canManage) {
            $this->audit($scope, (int) $course->id, (int) $a->id, (int) $studentId, 'file_view', ['file' => $s->file_name]);
        }
        return $this->fileResponse($s->file_path, $s->file_name, 'assignment_submissions', $wantInline, $l);
    }

    /** سجل نسخ تسليم طالب (المدير: أي طالب — الطالب: نسخه فقط). */
    public function history(array $scope, $courseId, $aid, $studentId, string $l): array
    {
        $acc = $this->access($scope, $courseId, $l);
        if (isset($acc['success'])) {
            return $acc;
        }
        [$course, $canManage] = $acc;
        if (!$canManage && (int) $studentId !== (int) $scope['studentId']) {
            return $this->fail($l, 'غير مسموح لك.', 'Not allowed.', 403);
        }
        $a = $this->findAssignment($course, $aid, $canManage, $scope);
        if (!$a) {
            return $this->fail($l, 'التكليف غير موجود.', 'Assignment not found.', 404);
        }
        $rows = DB::table('assignment_submission_versions')->where('assignment_id', $a->id)->where('student_id', (int) $studentId)->orderByDesc('id')->get()
            ->map(fn ($v) => [
                'id' => (int) $v->id, 'attempt' => (int) $v->attempt, 'body' => $v->body,
                'has_file' => !empty($v->file_path), 'file_name' => $v->file_name, 'file_size' => $v->file_size !== null ? (int) $v->file_size : null,
                'submitted_at' => $this->loc($v->submitted_at), 'is_late' => (bool) $v->is_late, 'late_minutes' => (int) $v->late_minutes,
            ])->all();
        return $this->ok($rows);
    }

    public function versionFile(array $scope, $courseId, $aid, $studentId, $versionId, bool $wantInline, string $l): array
    {
        $acc = $this->access($scope, $courseId, $l);
        if (isset($acc['success'])) {
            return $acc;
        }
        [$course, $canManage] = $acc;
        if (!$canManage && (int) $studentId !== (int) $scope['studentId']) {
            return $this->fail($l, 'غير مسموح لك.', 'Not allowed.', 403);
        }
        $a = $this->findAssignment($course, $aid, $canManage, $scope);
        $v = $a ? DB::table('assignment_submission_versions')->where('id', (int) $versionId)->where('assignment_id', $a->id)->where('student_id', (int) $studentId)->first() : null;
        if (!$v || !$v->file_path) {
            return $this->fail($l, 'الملف غير موجود.', 'File not found.', 404);
        }
        return $this->fileResponse($v->file_path, $v->file_name, 'assignment_submissions', $wantInline, $l);
    }

    // ------------------------------------------------------------------ manage assignments

    private function isVisibleNow(array $set, ?object $cur = null): bool
    {
        $status = $set['status'] ?? ($cur->status ?? 'published');
        $publish = array_key_exists('publish_at', $set) ? $set['publish_at'] : ($cur->publish_at ?? null);
        return $status === 'published' && (!$publish || $this->ts($publish) <= time());
    }

    /**
     * يحوّل مُدخلات النموذج إلى أعمدة مع تطبيق جميع قواعد التحقق. $cur = التكليف الحالي (null عند الإنشاء).
     * @return array{error?:array,set?:array,warnings?:array}
     */
    private function buildFields(array $d, string $l, ?object $cur, Course $course): array
    {
        $has = fn ($k) => array_key_exists($k, $d);
        $e = fn (string $ar, string $en) => ['error' => $this->fail($l, $ar, $en)];
        $set = [];
        $warn = [];

        if (!$cur || $has('title')) {
            $t = trim((string) ($d['title'] ?? ''));
            if ($t === '') {
                return $e('اكتب عنوان التكليف.', 'Enter a title.');
            }
            $set['title'] = mb_substr($t, 0, 200);
        }
        if ($has('body')) {
            $b = trim((string) $d['body']);
            $set['body'] = $b !== '' ? $b : null;
        } elseif (!$cur) {
            $set['body'] = null;
        }

        if ($has('max_score') && $d['max_score'] !== '' && $d['max_score'] !== null) {
            if (!is_numeric($d['max_score']) || (float) $d['max_score'] <= 0 || (float) $d['max_score'] > 9999) {
                return $e('الدرجة العظمى غير صالحة.', 'Invalid maximum score.');
            }
            $set['max_score'] = round((float) $d['max_score'], 2);
        } elseif (!$cur) {
            $set['max_score'] = 100;
        }
        if ($has('weight')) {
            if ($d['weight'] === '' || $d['weight'] === null) {
                $set['weight'] = null;
            } elseif (!is_numeric($d['weight']) || (float) $d['weight'] < 0 || (float) $d['weight'] > 100) {
                return $e('يجب أن يكون الوزن بين 0 و 100.', 'Weight must be between 0 and 100.');
            } else {
                $set['weight'] = round((float) $d['weight'], 2);
            }
        } elseif (!$cur) {
            $set['weight'] = null;
        }

        foreach (['due_at', 'publish_at', 'late_until'] as $k) {
            if ($has($k)) {
                if (!$this->validDate($d[$k])) {
                    return $e('تاريخ غير صالح.', 'Invalid date.');
                }
                $set[$k] = $this->toDb($d[$k]);
            } elseif (!$cur) {
                $set[$k] = null;
            }
        }
        $due = array_key_exists('due_at', $set) ? $set['due_at'] : ($cur->due_at ?? null);
        $publish = array_key_exists('publish_at', $set) ? $set['publish_at'] : ($cur->publish_at ?? null);
        $lateUntil = array_key_exists('late_until', $set) ? $set['late_until'] : ($cur->late_until ?? null);
        if ($publish && $due && $this->ts($publish) >= $this->ts($due)) {
            return $e('يجب أن يكون وقت النشر قبل آخر موعد للتسليم.', 'The publish time must be before the deadline.');
        }
        if ($lateUntil && !$due) {
            return $e('حدّد آخر موعد للتسليم قبل تحديد حد التأخير.', 'Set a deadline before the late cut-off.');
        }
        if ($lateUntil && $due && $this->ts($lateUntil) < $this->ts($due)) {
            return $e('يجب أن يكون حد التسليم المتأخر بعد آخر موعد.', 'The late cut-off must be after the deadline.');
        }

        if ($has('allow_late')) {
            $set['allow_late'] = $this->bool($d['allow_late']) ? 1 : 0;
        } elseif (!$cur) {
            $set['allow_late'] = 1;
        }
        foreach (['late_penalty_per_day' => 0, 'late_penalty_max' => 100] as $k => $def) {
            if ($has($k) && $d[$k] !== '' && $d[$k] !== null) {
                if (!is_numeric($d[$k]) || (float) $d[$k] < 0 || (float) $d[$k] > 100) {
                    return $e('يجب أن تكون نسبة خصم التأخير بين 0 و 100.', 'The late penalty must be between 0 and 100.');
                }
                $set[$k] = round((float) $d[$k], 2);
            } elseif (!$cur || $has($k)) {
                $set[$k] = $def;
            }
        }
        $allowLate = array_key_exists('allow_late', $set) ? (int) $set['allow_late'] : (int) ($cur->allow_late ?? 1);
        $per = array_key_exists('late_penalty_per_day', $set) ? (float) $set['late_penalty_per_day'] : (float) ($cur->late_penalty_per_day ?? 0);
        if ($per > 0 && !$allowLate) {
            $warn[] = $this->ar($l) ? 'لن يُطبَّق خصم التأخير لأن التسليم المتأخر غير مسموح.' : 'The late penalty has no effect because late submissions are disabled.';
        }

        if ($has('max_attempts')) {
            if ($d['max_attempts'] === '' || $d['max_attempts'] === null || (int) $d['max_attempts'] === 0) {
                $set['max_attempts'] = null;
            } else {
                $cap = (int) config('assignments.max_attempts_cap', 20);
                if (!is_numeric($d['max_attempts']) || (int) $d['max_attempts'] < 1 || (int) $d['max_attempts'] > $cap) {
                    return $e("يجب أن يكون عدد المحاولات بين 1 و {$cap}.", "Attempts must be between 1 and {$cap}.");
                }
                $set['max_attempts'] = (int) $d['max_attempts'];
            }
        } elseif (!$cur) {
            $set['max_attempts'] = null;
        }

        if ($has('submission_type')) {
            if (!in_array($d['submission_type'], self::SUBMISSION_TYPES, true)) {
                return $e('نوع التسليم غير صالح.', 'Invalid submission type.');
            }
            $set['submission_type'] = $d['submission_type'];
        } elseif (!$cur) {
            $set['submission_type'] = 'both';
        }

        if ($has('allowed_extensions')) {
            $raw = is_array($d['allowed_extensions']) ? $d['allowed_extensions'] : explode(',', (string) $d['allowed_extensions']);
            $list = array_values(array_unique(array_intersect(array_map(fn ($x) => strtolower(trim(ltrim((string) $x, '.'))), $raw), self::SUBMIT_ALLOWED)));
            $set['allowed_extensions'] = ($list && count($list) < count(self::SUBMIT_ALLOWED)) ? implode(',', $list) : null;
        } elseif (!$cur) {
            $set['allowed_extensions'] = null;
        }

        if ($has('max_file_mb')) {
            $cap = (int) config('assignments.max_file_mb', 20);
            if ($d['max_file_mb'] === '' || $d['max_file_mb'] === null) {
                $set['max_file_mb'] = null;
            } elseif (!is_numeric($d['max_file_mb']) || (int) $d['max_file_mb'] < 1 || (int) $d['max_file_mb'] > $cap) {
                return $e("يجب أن يكون حجم الملف بين 1 و {$cap} ميجابايت.", "File size must be between 1 and {$cap} MB.");
            } else {
                $set['max_file_mb'] = (int) $d['max_file_mb'];
            }
        } elseif (!$cur) {
            $set['max_file_mb'] = null;
        }

        if ($has('group_id')) {
            if ($d['group_id'] === '' || $d['group_id'] === null) {
                $set['group_id'] = null;
            } else {
                if (!DB::table('course_groups')->where('id', (int) $d['group_id'])->where('course_id', $course->id)->exists()) {
                    return $e('المجموعة غير موجودة في المادة.', 'The group does not belong to this course.');
                }
                $set['group_id'] = (int) $d['group_id'];
            }
        } elseif (!$cur) {
            $set['group_id'] = null;
        }

        if ($has('grades_released')) {
            $set['grades_released'] = $this->bool($d['grades_released']) ? 1 : 0;
        } elseif (!$cur) {
            $set['grades_released'] = 1;
        }
        if ($has('status')) {
            $set['status'] = $d['status'] === 'draft' ? 'draft' : 'published';
        } elseif (!$cur) {
            $set['status'] = 'published';
        }

        // تحذيرات (غير مانعة)
        $status = $set['status'] ?? ($cur->status ?? 'published');
        if ($status === 'published' && $due && $this->ts($due) < time() && (!$cur || array_key_exists('due_at', $set))) {
            $warn[] = $this->ar($l) ? 'آخر موعد في الماضي — ستُعتبر التسليمات متأخرة فورًا.' : 'The deadline is in the past — submissions will be late immediately.';
        }
        $w = array_key_exists('weight', $set) ? $set['weight'] : ($cur->weight ?? null);
        if ($status === 'published' && $w !== null) {
            $others = (float) DB::table('course_assignments')->where('course_id', $course->id)->where('status', 'published')
                ->when($cur, fn ($q) => $q->where('id', '!=', $cur->id))->sum('weight');
            if ($others + (float) $w > 100.0001) {
                $total = round($others + (float) $w, 2);
                $warn[] = $this->ar($l) ? "أصبح مجموع أوزان التكليفات المنشورة {$total}% (أكبر من 100%)." : "Total weight of published assignments is now {$total}% (over 100%).";
            }
        }
        return ['set' => $set, 'warnings' => $warn];
    }

    public function create(array $scope, $courseId, array $d, $file, string $l): array
    {
        $acc = $this->access($scope, $courseId, $l);
        if (isset($acc['success'])) {
            return $acc;
        }
        [$course, $canManage] = $acc;
        if (!$canManage) {
            return $this->fail($l, 'غير مسموح لك بإضافة تكليف.', 'You cannot add assignments here.', 403);
        }
        if ($course->status !== 'active') {
            return $this->fail($l, 'المادة غير نشطة.', 'The course is not active.', 409);
        }
        $b = $this->buildFields($d, $l, null, $course);
        if (isset($b['error'])) {
            return $b['error'];
        }
        $set = $b['set'];

        $stored = null;
        if ($file) {
            $stored = $this->storeFile($file, $course, 'course_assignments', self::ATTACH_ALLOWED, $l);
            if (isset($stored['success'])) {
                return $stored;
            }
        }
        $visible = $this->isVisibleNow($set);
        $id = DB::table('course_assignments')->insertGetId($set + [
            'course_id' => $course->id,
            'file_path' => $stored['stored_path'] ?? null,
            'file_name' => $stored['original_name'] ?? null,
            'file_mime' => $stored['mime_type'] ?? null,
            'file_size' => $stored['size_bytes'] ?? null,
            'notified_publish_at' => $visible ? now() : null,
            'created_by_user_id' => $scope['userId'],
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($visible) {
            $dueTxt = $set['due_at'] ? ($this->ar($l) ? 'آخر موعد: ' : 'Deadline: ') . $this->loc($set['due_at']) : null;
            $this->notifyStudents($course, 'تكليف جديد: ' . $set['title'], $dueTxt, '/student/assignments', $set['group_id']);
        }
        $this->audit($scope, (int) $course->id, $id, null, 'create', ['title' => $set['title'], 'status' => $set['status'], 'visible' => $visible, 'due_at' => $this->loc($set['due_at']), 'publish_at' => $this->loc($set['publish_at'])]);
        $msg = $visible ? ($this->ar($l) ? 'تم نشر التكليف.' : 'Assignment published.')
            : ($set['status'] === 'draft' ? ($this->ar($l) ? 'تم حفظ التكليف كمسودة.' : 'Saved as a draft.') : ($this->ar($l) ? 'تمت جدولة التكليف للنشر.' : 'Assignment scheduled.'));
        return $this->ok(['id' => $id, 'warnings' => $b['warnings']], $msg);
    }

    public function update(array $scope, $courseId, $aid, array $d, $file, string $l): array
    {
        $acc = $this->access($scope, $courseId, $l);
        if (isset($acc['success'])) {
            return $acc;
        }
        [$course, $canManage] = $acc;
        if (!$canManage) {
            return $this->fail($l, 'غير مسموح لك بالتعديل.', 'You cannot edit this.', 403);
        }
        $a = $this->findAssignment($course, $aid, true);
        if (!$a) {
            return $this->fail($l, 'التكليف غير موجود.', 'Assignment not found.', 404);
        }
        $b = $this->buildFields($d, $l, $a, $course);
        if (isset($b['error'])) {
            return $b['error'];
        }
        $set = $b['set'];
        $warnings = $b['warnings'];
        $subsCount = (int) DB::table('assignment_submissions')->where('assignment_id', $a->id)->count();

        if (array_key_exists('group_id', $set) && (int) ($set['group_id'] ?? 0) !== (int) ($a->group_id ?? 0) && $subsCount > 0) {
            return $this->fail($l, 'لا يمكن تغيير المجموعة بعد وجود تسليمات.', 'Cannot change the target group once submissions exist.', 409);
        }
        if (isset($set['max_score'])) {
            $top = (float) max(
                (float) DB::table('assignment_submissions')->where('assignment_id', $a->id)->max('score'),
                (float) DB::table('assignment_submissions')->where('assignment_id', $a->id)->max('raw_score')
            );
            if ($top > $set['max_score']) {
                return $this->fail($l, 'توجد درجات أعلى من الدرجة العظمى الجديدة.', 'Some graded scores exceed the new maximum.');
            }
        }
        if ($subsCount > 0 && (array_key_exists('late_penalty_per_day', $set) || array_key_exists('late_penalty_max', $set))) {
            $warnings[] = $this->ar($l) ? 'لا يُطبَّق تغيير خصم التأخير بأثر رجعي على الدرجات التي تم تصحيحها.' : 'Late-penalty changes do not apply retroactively to graded work.';
        }

        $set['updated_at'] = now();
        $oldPath = null;
        if ($file) {
            $stored = $this->storeFile($file, $course, 'course_assignments', self::ATTACH_ALLOWED, $l);
            if (isset($stored['success'])) {
                return $stored;
            }
            $oldPath = $a->file_path;
            $set += ['file_path' => $stored['stored_path'], 'file_name' => $stored['original_name'], 'file_mime' => $stored['mime_type'], 'file_size' => $stored['size_bytes']];
        } elseif (!empty($d['remove_file']) && $a->file_path) {
            $oldPath = $a->file_path;
            $set += ['file_path' => null, 'file_name' => null, 'file_mime' => null, 'file_size' => null];
        }

        $before = [];
        $after = [];
        foreach ($set as $k => $v) {
            if (in_array($k, ['updated_at', 'file_path', 'file_mime'], true)) {
                continue;
            }
            $old = $a->{$k} ?? null;
            if ((string) $old !== (string) $v) {
                $isDate = in_array($k, ['due_at', 'publish_at', 'late_until'], true);
                $before[$k] = $isDate ? $this->loc($old) : $old;
                $after[$k] = $isDate ? $this->loc($v) : $v;
            }
        }
        // موعد جديد = تذكيرات جديدة.
        if (isset($after['due_at'])) {
            $set['reminded_hours'] = null;
        }

        $wasVisible = $this->isVisibleNow([], $a);
        $visible = $this->isVisibleNow($set, $a);
        $notifyNew = $visible && empty($a->notified_publish_at);
        if ($notifyNew) {
            $set['notified_publish_at'] = now();
        }
        DB::table('course_assignments')->where('id', $a->id)->update($set);
        $this->deleteStored($oldPath, 'course_assignments');

        $title = $set['title'] ?? $a->title;
        $gid = array_key_exists('group_id', $set) ? $set['group_id'] : $a->group_id;
        if ($notifyNew) {
            $dueRaw = array_key_exists('due_at', $set) ? $set['due_at'] : $a->due_at;
            $this->notifyStudents($course, 'تكليف جديد: ' . $title, $dueRaw ? 'آخر موعد: ' . $this->loc($dueRaw) : null, '/student/assignments', $gid ? (int) $gid : null);
        } elseif ($visible && $wasVisible && isset($after['due_at'])) {
            $this->notifyStudents($course, 'تعديل موعد تكليف: ' . $title, 'الموعد الجديد: ' . ($after['due_at'] ?: 'غير محدد'), '/student/assignments', $gid ? (int) $gid : null);
        }
        if ($after || $file || $oldPath) {
            $this->audit($scope, (int) $course->id, (int) $a->id, null, 'update', ['before' => $before, 'after' => $after, 'file' => $file ? 'replaced' : ($oldPath ? 'removed' : null)]);
        }
        return $this->ok(['id' => (int) $a->id, 'warnings' => $warnings], $this->ar($l) ? 'تم الحفظ.' : 'Saved.');
    }

    /** نسخة مسودة من تكليف (من دون مرفق أو تسليمات أو مواعيد). */
    public function duplicate(array $scope, $courseId, $aid, string $l): array
    {
        $acc = $this->access($scope, $courseId, $l);
        if (isset($acc['success'])) {
            return $acc;
        }
        [$course, $canManage] = $acc;
        if (!$canManage) {
            return $this->fail($l, 'غير مسموح لك.', 'Not allowed.', 403);
        }
        $a = $this->findAssignment($course, $aid, true);
        if (!$a) {
            return $this->fail($l, 'التكليف غير موجود.', 'Assignment not found.', 404);
        }
        $copy = (array) $a;
        unset($copy['id'], $copy['file_path'], $copy['file_name'], $copy['file_mime'], $copy['file_size']);
        $copy = array_merge($copy, [
            'title' => mb_substr($a->title . ($this->ar($l) ? ' (نسخة)' : ' (copy)'), 0, 200),
            'status' => 'draft', 'publish_at' => null, 'closed_at' => null, 'due_at' => null, 'late_until' => null,
            'notified_publish_at' => null, 'reminded_hours' => null, 'grades_released' => 1,
            'created_by_user_id' => $scope['userId'], 'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = DB::table('course_assignments')->insertGetId($copy);
        $this->audit($scope, (int) $course->id, $id, null, 'duplicate', ['from' => (int) $a->id]);
        return $this->ok(['id' => $id], $this->ar($l) ? 'تم إنشاء نسخة مسودة — حدّد الموعد وانشرها.' : 'Draft copy created — set a deadline and publish it.');
    }

    public function delete(array $scope, $courseId, $aid, bool $force, string $l): array
    {
        $acc = $this->access($scope, $courseId, $l);
        if (isset($acc['success'])) {
            return $acc;
        }
        [$course, $canManage] = $acc;
        if (!$canManage) {
            return $this->fail($l, 'غير مسموح لك بالحذف.', 'You cannot delete this.', 403);
        }
        $a = $this->findAssignment($course, $aid, true);
        if (!$a) {
            return $this->fail($l, 'التكليف غير موجود.', 'Assignment not found.', 404);
        }
        if (DB::table('course_grade_components')->where('course_id', $course->id)->where('kind', 'assignment')->where('ref_id', $a->id)->exists()) {
            return $this->fail($l, 'التكليف مرتبط بدفتر درجات المادة — أزل الربط أولًا (أو حوّله إلى مسودة بدلًا من حذفه).', 'This assignment is linked to the course gradebook — unlink it first (or turn it into a draft instead of deleting).', 409, ['linked' => true]);
        }
        $n = (int) DB::table('assignment_submissions')->where('assignment_id', $a->id)->count();
        if ($n > 0 && !$force) {
            return $this->fail($l, "يوجد {$n} من التسليمات على هذا التكليف. سيؤدي التأكيد إلى حذفها جميعًا نهائيًا.", "{$n} submission(s) exist. Confirming will permanently delete them all.", 409, ['submissions' => $n, 'needs_force' => true]);
        }
        $paths = array_merge(
            DB::table('assignment_submissions')->where('assignment_id', $a->id)->pluck('file_path')->all(),
            DB::table('assignment_submission_versions')->where('assignment_id', $a->id)->pluck('file_path')->all()
        );
        DB::transaction(function () use ($a) {
            DB::table('assignment_submission_versions')->where('assignment_id', $a->id)->delete();
            DB::table('assignment_submissions')->where('assignment_id', $a->id)->delete();
            DB::table('assignment_extensions')->where('assignment_id', $a->id)->delete();
            DB::table('course_assignments')->where('id', $a->id)->delete();
        });
        $this->deleteStored($a->file_path, 'course_assignments');
        foreach (array_unique(array_filter($paths)) as $f) {
            $this->deleteStored($f, 'assignment_submissions');
        }
        $this->audit($scope, (int) $course->id, (int) $a->id, null, 'delete', ['title' => $a->title, 'submissions' => $n]);
        return $this->ok(null, $this->ar($l) ? 'تم حذف التكليف.' : 'Assignment deleted.');
    }

    /** إغلاق التسليم أو إعادة فتحه يدويًا (التصحيح يستمر). */
    public function setClosed(array $scope, $courseId, $aid, bool $closed, string $l): array
    {
        $acc = $this->access($scope, $courseId, $l);
        if (isset($acc['success'])) {
            return $acc;
        }
        [$course, $canManage] = $acc;
        if (!$canManage) {
            return $this->fail($l, 'غير مسموح لك.', 'Not allowed.', 403);
        }
        $a = $this->findAssignment($course, $aid, true);
        if (!$a) {
            return $this->fail($l, 'التكليف غير موجود.', 'Assignment not found.', 404);
        }
        DB::table('course_assignments')->where('id', $a->id)->update(['closed_at' => $closed ? now() : null, 'updated_at' => now()]);
        $this->audit($scope, (int) $course->id, (int) $a->id, null, $closed ? 'close' : 'reopen');
        if (!$closed && $this->isVisibleNow([], $a)) {
            $this->notifyStudents($course, 'تم إعادة فتح التسليم: ' . $a->title, null, '/student/assignments', $a->group_id ? (int) $a->group_id : null);
        }
        return $this->ok(['closed' => $closed], $closed ? ($this->ar($l) ? 'تم قفل التسليم.' : 'Submissions closed.') : ($this->ar($l) ? 'تم إعادة فتح التسليم.' : 'Submissions reopened.'));
    }

    // ------------------------------------------------------------------ student: submit

    public function submit(array $scope, $courseId, $aid, array $d, $file, string $l): array
    {
        if ($scope['role'] !== 'student') {
            return $this->fail($l, 'التسليم للطلاب فقط.', 'Only students can submit.', 403);
        }
        $acc = $this->access($scope, $courseId, $l);
        if (isset($acc['success'])) {
            return $acc;
        }
        [$course] = $acc;
        $a = $this->findAssignment($course, $aid, false, $scope);
        if (!$a) {
            return $this->fail($l, 'التكليف غير موجود.', 'Assignment not found.', 404);
        }
        $sid = (int) $scope['studentId'];
        $existing = DB::table('assignment_submissions')->where('assignment_id', $a->id)->where('student_id', $sid)->first();
        $ext = DB::table('assignment_extensions')->where('assignment_id', $a->id)->where('student_id', $sid)->first();

        $view = $this->studentView($a, $existing, $ext);
        if (!$view['can_submit']) {
            [$ar, $en, $code] = self::BLOCK_MESSAGES[$view['block_reason']] ?? ['لا يمكن التسليم الآن.', 'You cannot submit right now.', 403];
            return $this->fail($l, $ar, $en, $code, ['reason' => $view['block_reason']]);
        }

        $type = $a->submission_type ?: 'both';
        $body = $type === 'file' ? '' : trim((string) ($d['body'] ?? ''));
        $removeFile = $this->bool($d['remove_file'] ?? false);
        if ($type === 'text' && $file) {
            return $this->fail($l, 'هذا التكليف يقبل إجابة نصية فقط.', 'This assignment accepts a text answer only.');
        }
        $keepsFile = $existing && $existing->file_path && !$removeFile && $type !== 'text';
        $hasFile = $file || $keepsFile;
        if ($type === 'file' && !$hasFile) {
            return $this->fail($l, 'ارفع ملف الإجابة.', 'Upload your answer file.');
        }
        if ($type === 'text' && $body === '') {
            return $this->fail($l, 'اكتب إجابتك.', 'Write your answer.');
        }
        if ($body === '' && !$hasFile) {
            return $this->fail($l, 'اكتب إجابتك أو ارفع ملفًا.', 'Write your answer or upload a file.');
        }

        $stored = null;
        if ($file) {
            $allowed = $this->allowedExts($a);
            $extension = self::ext($file->getClientOriginalName());
            if (!in_array($extension, $allowed, true)) {
                return $this->fail($l, 'نوع الملف غير مسموح. المسموح: ' . implode(', ', $allowed), 'File type not allowed. Allowed: ' . implode(', ', $allowed));
            }
            $mb = $a->max_file_mb ? (int) $a->max_file_mb : (int) config('assignments.max_file_mb', 20);
            if ($file->getSize() > $mb * 1048576) {
                return $this->fail($l, "حجم الملف أكبر من المسموح ({$mb} ميجابايت).", "The file is larger than the allowed {$mb} MB.");
            }
            $stored = $this->storeFile($file, $course, 'assignment_submissions', $allowed, $l, $mb * 1024);
            if (isset($stored['success'])) {
                return $stored;
            }
        }

        $prune = [];
        $out = DB::transaction(function () use ($a, $sid, $ext, $stored, $body, $removeFile, $type, $course, &$prune) {
            $cur = DB::table('assignment_submissions')->where('assignment_id', $a->id)->where('student_id', $sid)->lockForUpdate()->first();
            $v = $this->studentView($a, $cur, $ext);
            if (!$v['can_submit']) {
                return ['blocked' => $v['block_reason']];
            }
            $now = now();
            $returned = $cur && $cur->status === 'returned';
            // الإرجاع للتعديل لا يعيد حساب التأخير (يبقى كما في أول تسليم) ولا يُحتسب محاولةً.
            $lateMin = $returned ? (int) ($cur->late_minutes ?? 0) : $this->lateMinutesNow($v['eff_due']);
            $isLate = $returned ? (bool) $cur->is_late : $lateMin > 0;

            $row = [
                'body' => $body !== '' ? $body : null,
                'submitted_at' => $now, 'is_late' => $isLate ? 1 : 0, 'late_minutes' => $lateMin,
                'status' => 'submitted', 'updated_at' => $now,
                'score' => null, 'raw_score' => null, 'penalty_percent' => 0,
            ];
            if ($stored) {
                $row += ['file_path' => $stored['stored_path'], 'file_name' => $stored['original_name'], 'file_mime' => $stored['mime_type'], 'file_size' => $stored['size_bytes']];
            } elseif ($cur && ($removeFile || $type === 'text')) {
                $row += ['file_path' => null, 'file_name' => null, 'file_mime' => null, 'file_size' => null];
            }

            if ($cur) {
                DB::table('assignment_submissions')->where('id', $cur->id)->update($row + [
                    'attempts' => $returned ? (int) $cur->attempts : (int) $cur->attempts + 1,
                    'feedback' => $returned ? $cur->feedback : null,
                ]);
                $id = (int) $cur->id;
            } else {
                $id = (int) DB::table('assignment_submissions')->insertGetId($row + [
                    'assignment_id' => $a->id, 'course_id' => $course->id, 'student_id' => $sid, 'attempts' => 1, 'created_at' => $now,
                ]);
            }
            $fresh = DB::table('assignment_submissions')->where('id', $id)->first();
            $hash = $this->contentHash($fresh->body, $fresh->file_path);
            DB::table('assignment_submissions')->where('id', $id)->update(['content_hash' => $hash]);

            // رقم النسخة = عدد النسخ المحفوظة + 1 (يبقى متسلسلًا حتى مع الإرجاع للتعديل).
            $versionNo = (int) DB::table('assignment_submission_versions')->where('submission_id', $id)->max('attempt') + 1;
            DB::table('assignment_submission_versions')->insert([
                'submission_id' => $id, 'assignment_id' => $a->id, 'student_id' => $sid, 'attempt' => $versionNo,
                'body' => $fresh->body, 'file_path' => $fresh->file_path, 'file_name' => $fresh->file_name, 'file_mime' => $fresh->file_mime, 'file_size' => $fresh->file_size,
                'submitted_at' => $now, 'is_late' => $isLate ? 1 : 0, 'late_minutes' => $lateMin, 'content_hash' => $hash, 'created_at' => $now,
            ]);

            // نحتفظ بآخر N نسخة فقط.
            $keep = max(5, (int) config('assignments.max_versions_kept', 30));
            $old = DB::table('assignment_submission_versions')->where('submission_id', $id)->orderByDesc('id')->skip($keep)->take(500)->get(['id', 'file_path']);
            foreach ($old as $o) {
                DB::table('assignment_submission_versions')->where('id', $o->id)->delete();
                if ($o->file_path) {
                    $prune[] = [$o->file_path, (int) $o->id];
                }
            }
            return ['sub' => DB::table('assignment_submissions')->where('id', $id)->first(), 'late' => $isLate, 'returned' => $returned, 'version' => $versionNo];
        });

        if (isset($out['blocked'])) {
            if ($stored) {
                $this->deleteStored($stored['stored_path'] ?? null, 'assignment_submissions');
            }
            [$ar, $en, $code] = self::BLOCK_MESSAGES[$out['blocked']] ?? ['لا يمكن التسليم الآن.', 'You cannot submit right now.', 403];
            return $this->fail($l, $ar, $en, $code, ['reason' => $out['blocked']]);
        }
        foreach ($prune as [$path, $vid]) {
            if (!$this->fileStillReferenced($path, $vid)) {
                $this->deleteStored($path, 'assignment_submissions');
            }
        }
        $sub = $out['sub'];
        $this->audit($scope, (int) $course->id, (int) $a->id, $sid, $out['returned'] ? 'resubmit_returned' : 'submit', [
            'attempt' => (int) $sub->attempts, 'version' => $out['version'], 'late' => $out['late'], 'late_minutes' => (int) $sub->late_minutes,
            'file' => $sub->file_name, 'has_text' => !empty($sub->body),
        ]);
        $msg = $out['late']
            ? ($this->ar($l) ? 'تم التسليم (متأخر).' : 'Submitted (late).')
            : ($this->ar($l) ? 'تم التسليم.' : 'Submitted.');
        return $this->ok($this->presentSubmission($sub, true), $msg);
    }

    // ------------------------------------------------------------------ managers: submissions & grading

    /** الطلاب المستهدفون بالتكليف (جميع المسجّلين أو مجموعة بعينها). */
    private function targetStudents(Course $course, object $a)
    {
        return DB::table('course_enrollments as e')->join('students as s', 's.id', '=', 'e.student_id')
            ->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->where('e.course_id', $course->id)
            ->when($a->group_id, fn ($q) => $q->where('e.group_id', (int) $a->group_id))
            ->select('s.id', 's.student_number', 'u.full_name', 'e.group_id')
            ->orderBy('u.full_name')->get();
    }

    public function submissions(array $scope, $courseId, $aid, string $l): array
    {
        $acc = $this->access($scope, $courseId, $l);
        if (isset($acc['success'])) {
            return $acc;
        }
        [$course, $canManage] = $acc;
        if (!$canManage) {
            return $this->fail($l, 'غير مسموح لك.', 'Not allowed.', 403);
        }
        $a = $this->findAssignment($course, $aid, true);
        if (!$a) {
            return $this->fail($l, 'التكليف غير موجود.', 'Assignment not found.', 404);
        }
        $students = $this->targetStudents($course, $a);
        $subs = DB::table('assignment_submissions')->where('assignment_id', $a->id)->get()->keyBy('student_id');
        $exts = DB::table('assignment_extensions')->where('assignment_id', $a->id)->get()->keyBy('student_id');
        $groups = $this->groupNames(array_merge([$a->group_id], $students->pluck('group_id')->all()));
        $names = $students->pluck('full_name', 'id')->all();

        $byHash = [];
        foreach ($subs as $sid => $s) {
            if ($s->content_hash) {
                $byHash[$s->content_hash][] = (int) $sid;
            }
        }

        $max = (float) $a->max_score;
        $stats = [
            'enrolled' => count($students), 'submitted' => 0, 'graded' => 0, 'returned' => 0, 'to_grade' => 0,
            'missing' => 0, 'late' => 0, 'duplicates' => 0,
            'avg_score' => null, 'min_score' => null, 'max_score_got' => null, 'distribution' => [0, 0, 0, 0, 0],
        ];
        $scores = [];
        $rows = [];
        foreach ($students as $s) {
            $sub = $subs->get($s->id);
            $ext = $exts->get($s->id);
            $dups = [];
            if ($sub && $sub->content_hash && count($byHash[$sub->content_hash] ?? []) > 1) {
                foreach ($byHash[$sub->content_hash] as $other) {
                    if ($other !== (int) $s->id) {
                        $dups[] = $names[$other] ?? ('#' . $other);
                    }
                }
            }
            if (!$sub) {
                $stats['missing']++;
            } else {
                $stats['submitted']++;
                $stats['late'] += $sub->is_late ? 1 : 0;
                $stats['duplicates'] += $dups ? 1 : 0;
                if ($sub->status === 'graded') {
                    $stats['graded']++;
                    if ($sub->score !== null) {
                        $scores[] = (float) $sub->score;
                        if ($max > 0) {
                            $bin = (int) min(4, floor(((float) $sub->score / $max * 100) / 20));
                            $stats['distribution'][max(0, $bin)]++;
                        }
                    }
                } elseif ($sub->status === 'returned') {
                    $stats['returned']++;
                } else {
                    $stats['to_grade']++;
                }
            }
            $rows[] = [
                'student_id' => (int) $s->id, 'student_number' => $s->student_number, 'full_name' => $s->full_name,
                'group_id' => $s->group_id ? (int) $s->group_id : null, 'group_name' => $s->group_id ? ($groups[(int) $s->group_id] ?? null) : null,
                'submission' => $sub ? $this->presentSubmission($sub) : null,
                'extension' => $ext ? ['due_at' => $this->loc($ext->due_at), 'reason' => $ext->reason] : null,
                'duplicate_with' => array_slice($dups, 0, 5),
            ];
        }
        if ($scores) {
            $stats['avg_score'] = round(array_sum($scores) / count($scores), 2);
            $stats['min_score'] = min($scores);
            $stats['max_score_got'] = max($scores);
        }
        return $this->ok([
            'assignment' => $this->presentAssignment($a, true, null, null, [], $groups),
            'stats' => $stats,
            'students' => $rows,
        ]);
    }

    /**
     * التصحيح. $d: score (مطلوب إلا عند return)، feedback، return (يُرجع التسليم للطالب لتعديله — ويتطلب feedback)،
     * penalty_percent (اختياري: يتجاوز الخصم التلقائي؛ 0 = إعفاء من الخصم).
     */
    public function grade(array $scope, $courseId, $aid, $studentId, array $d, string $l): array
    {
        $acc = $this->access($scope, $courseId, $l);
        if (isset($acc['success'])) {
            return $acc;
        }
        [$course, $canManage] = $acc;
        if (!$canManage) {
            return $this->fail($l, 'غير مسموح لك بالتصحيح.', 'You cannot grade here.', 403);
        }
        $a = $this->findAssignment($course, $aid, true);
        if (!$a) {
            return $this->fail($l, 'التكليف غير موجود.', 'Assignment not found.', 404);
        }
        $feedback = isset($d['feedback']) ? trim((string) $d['feedback']) : '';
        if (mb_strlen($feedback) > 5000) {
            return $this->fail($l, 'التعليق طويل جدًا.', 'The feedback is too long.');
        }
        $return = $this->bool($d['return'] ?? false);
        $raw = null;
        $override = null;
        if ($return) {
            if ($feedback === '') {
                return $this->fail($l, 'اكتب سبب الإرجاع للطالب.', 'Write the reason for returning it.');
            }
        } else {
            if (!isset($d['score']) || $d['score'] === '' || !is_numeric($d['score'])) {
                return $this->fail($l, 'أدخل الدرجة.', 'Enter a score.');
            }
            $raw = round((float) $d['score'], 2);
            if ($raw < 0 || $raw > (float) $a->max_score) {
                return $this->fail($l, 'يجب أن تكون الدرجة بين 0 و ' . (float) $a->max_score . '.', 'The score must be between 0 and ' . (float) $a->max_score . '.');
            }
            if (array_key_exists('penalty_percent', $d) && $d['penalty_percent'] !== '' && $d['penalty_percent'] !== null) {
                if (!is_numeric($d['penalty_percent']) || (float) $d['penalty_percent'] < 0 || (float) $d['penalty_percent'] > 100) {
                    return $this->fail($l, 'يجب أن تكون نسبة الخصم بين 0 و 100.', 'The penalty must be between 0 and 100.');
                }
                $override = round((float) $d['penalty_percent'], 2);
            }
        }

        $res = DB::transaction(function () use ($a, $studentId, $scope, $feedback, $return, $raw, $override) {
            $s = DB::table('assignment_submissions')->where('assignment_id', $a->id)->where('student_id', (int) $studentId)->lockForUpdate()->first();
            if (!$s) {
                return null;
            }
            $set = ['feedback' => $feedback !== '' ? $feedback : null, 'graded_by_user_id' => $scope['userId'], 'graded_at' => now(), 'updated_at' => now()];
            if ($return) {
                $set += ['status' => 'returned', 'score' => null, 'raw_score' => null, 'penalty_percent' => 0];
                $penalty = 0.0;
                $final = null;
            } else {
                $auto = $s->is_late ? $this->penaltyPercent($a, (int) $s->late_minutes) : 0.0;
                $penalty = $override ?? $auto;
                $final = round($raw * (1 - $penalty / 100), 2);
                $set += ['status' => 'graded', 'raw_score' => $raw, 'penalty_percent' => $penalty, 'score' => $final];
            }
            DB::table('assignment_submissions')->where('id', $s->id)->update($set);
            return ['prev' => $s, 'penalty' => $penalty, 'final' => $final, 'auto' => $return ? null : $auto];
        });
        if ($res === null) {
            return $this->fail($l, 'الطالب لم يسلّم بعد.', 'The student has not submitted yet.', 404);
        }
        $prev = $res['prev'];
        $this->audit($scope, (int) $course->id, (int) $a->id, (int) $studentId, $return ? 'return' : ($prev->status === 'graded' ? 'regrade' : 'grade'), [
            'prev_status' => $prev->status, 'prev_score' => $prev->score !== null ? (float) $prev->score : null,
            'raw' => $raw, 'penalty' => $res['penalty'], 'auto_penalty' => $res['auto'], 'final' => $res['final'], 'released' => (bool) $a->grades_released,
        ]);

        // إشعار الطالب: عند الإرجاع دائمًا (لأن عليه التصرف)، وعند الدرجة فقط إذا كانت الدرجات معلنة.
        if ($return || $a->grades_released) {
            try {
                $uid = DB::table('students')->where('id', (int) $studentId)->value('user_id');
                if ($uid) {
                    if ($return) {
                        $this->notifications->notify((int) $uid, 'course_assignment', 'تم إرجاع تسليمك لتعديله: ' . $a->title, $feedback, '/student/assignments', 'normal');
                    } else {
                        $body = 'درجتك ' . $res['final'] . ' من ' . (float) $a->max_score . ($res['penalty'] > 0 ? ' (بعد خصم تأخير ' . $res['penalty'] . '%)' : '');
                        $this->notifications->notify((int) $uid, 'course_assignment', 'تم تصحيح تكليفك: ' . $a->title, $body, '/student/assignments', 'normal');
                    }
                }
            } catch (\Throwable $e) {
                // الإشعار ليس شرطًا لنجاح العملية.
            }
        }
        $fresh = DB::table('assignment_submissions')->where('assignment_id', $a->id)->where('student_id', (int) $studentId)->first();
        return $this->ok($this->presentSubmission($fresh), $return
            ? ($this->ar($l) ? 'تم إرجاع التسليم للطالب.' : 'Returned to the student.')
            : ($this->ar($l) ? 'تم حفظ الدرجة.' : 'Grade saved.'));
    }

    /** إعلان درجات التكليف للطلاب أو إخفاؤها. عند الإعلان يُرسل إشعار لكل من صُحِّح تسليمه. */
    public function setGradesReleased(array $scope, $courseId, $aid, bool $released, string $l): array
    {
        $acc = $this->access($scope, $courseId, $l);
        if (isset($acc['success'])) {
            return $acc;
        }
        [$course, $canManage] = $acc;
        if (!$canManage) {
            return $this->fail($l, 'غير مسموح لك.', 'Not allowed.', 403);
        }
        $a = $this->findAssignment($course, $aid, true);
        if (!$a) {
            return $this->fail($l, 'التكليف غير موجود.', 'Assignment not found.', 404);
        }
        $was = (bool) $a->grades_released;
        DB::table('course_assignments')->where('id', $a->id)->update(['grades_released' => $released ? 1 : 0, 'updated_at' => now()]);
        $notified = 0;
        if ($released && !$was) {
            try {
                $rows = DB::table('assignment_submissions as sub')->join('students as s', 's.id', '=', 'sub.student_id')
                    ->where('sub.assignment_id', $a->id)->where('sub.status', 'graded')->whereNotNull('s.user_id')
                    ->get(['s.user_id', 'sub.score']);
                foreach ($rows as $r) {
                    $this->notifications->notify((int) $r->user_id, 'course_assignment', 'تم إعلان درجة تكليف: ' . $a->title, 'درجتك ' . $this->num($r->score) . ' من ' . (float) $a->max_score, '/student/assignments', 'normal');
                    $notified++;
                }
            } catch (\Throwable $e) {
                // الإشعار ليس شرطًا.
            }
        }
        $this->audit($scope, (int) $course->id, (int) $a->id, null, $released ? 'release_grades' : 'hide_grades', ['notified' => $notified]);
        return $this->ok(['grades_released' => $released, 'notified' => $notified], $released ? ($this->ar($l) ? 'تم إعلان الدرجات للطلاب.' : 'Grades released to students.') : ($this->ar($l) ? 'تم إخفاء الدرجات عن الطلاب.' : 'Grades hidden from students.'));
    }

    // ------------------------------------------------------------------ extensions

    /** تمديد الموعد لطالب بعينه (بسبب مكتوب). $d: due_at (بتوقيت المؤسسة)، reason. */
    public function grantExtension(array $scope, $courseId, $aid, $studentId, array $d, string $l): array
    {
        $acc = $this->access($scope, $courseId, $l);
        if (isset($acc['success'])) {
            return $acc;
        }
        [$course, $canManage] = $acc;
        if (!$canManage) {
            return $this->fail($l, 'غير مسموح لك.', 'Not allowed.', 403);
        }
        $a = $this->findAssignment($course, $aid, true);
        if (!$a) {
            return $this->fail($l, 'التكليف غير موجود.', 'Assignment not found.', 404);
        }
        if (!$a->due_at) {
            return $this->fail($l, 'ليس لهذا التكليف موعد حتى يتم تمديده.', 'This assignment has no deadline to extend.');
        }
        $reason = trim((string) ($d['reason'] ?? ''));
        if (mb_strlen($reason) < 3) {
            return $this->fail($l, 'اكتب سبب التمديد.', 'Enter the reason for the extension.');
        }
        if (mb_strlen($reason) > 500) {
            return $this->fail($l, 'السبب طويل جدًا.', 'The reason is too long.');
        }
        if (empty($d['due_at']) || !$this->validDate($d['due_at'])) {
            return $this->fail($l, 'اكتب موعد التمديد.', 'Enter the extended deadline.');
        }
        $due = $this->toDb($d['due_at']);
        if (!$due || $this->ts($due) <= time()) {
            return $this->fail($l, 'يجب أن يكون موعد التمديد في المستقبل.', 'The extended deadline must be in the future.');
        }
        if ($this->ts($due) <= $this->ts($a->due_at)) {
            return $this->fail($l, 'يجب أن يكون موعد التمديد بعد موعد التكليف الأصلي.', 'The extended deadline must be after the original deadline.');
        }
        if (!$this->targetStudents($course, $a)->contains('id', (int) $studentId)) {
            return $this->fail($l, 'الطالب ليس من المستهدفين بهذا التكليف.', 'The student is not targeted by this assignment.', 404);
        }
        $prev = DB::table('assignment_extensions')->where('assignment_id', $a->id)->where('student_id', (int) $studentId)->first();
        DB::table('assignment_extensions')->updateOrInsert(
            ['assignment_id' => $a->id, 'student_id' => (int) $studentId],
            ['due_at' => $due, 'reason' => $reason, 'granted_by_user_id' => $scope['userId'], 'updated_at' => now()] + ($prev ? [] : ['created_at' => now()])
        );
        $this->audit($scope, (int) $course->id, (int) $a->id, (int) $studentId, $prev ? 'extension_update' : 'extension_grant', ['due_at' => $this->loc($due), 'prev' => $prev ? $this->loc($prev->due_at) : null, 'reason' => $reason]);
        try {
            $uid = DB::table('students')->where('id', (int) $studentId)->value('user_id');
            if ($uid) {
                $this->notifications->notify((int) $uid, 'course_assignment', 'تم تمديد موعد تكليف: ' . $a->title, 'موعدك الجديد: ' . $this->loc($due), '/student/assignments', 'normal');
            }
        } catch (\Throwable $e) {
            // الإشعار ليس شرطًا.
        }
        return $this->ok(['due_at' => $this->loc($due)], $this->ar($l) ? 'تم تمديد الموعد للطالب.' : 'Extension granted.');
    }

    public function revokeExtension(array $scope, $courseId, $aid, $studentId, string $l): array
    {
        $acc = $this->access($scope, $courseId, $l);
        if (isset($acc['success'])) {
            return $acc;
        }
        [$course, $canManage] = $acc;
        if (!$canManage) {
            return $this->fail($l, 'غير مسموح لك.', 'Not allowed.', 403);
        }
        $a = $this->findAssignment($course, $aid, true);
        if (!$a) {
            return $this->fail($l, 'التكليف غير موجود.', 'Assignment not found.', 404);
        }
        $prev = DB::table('assignment_extensions')->where('assignment_id', $a->id)->where('student_id', (int) $studentId)->first();
        if (!$prev) {
            return $this->fail($l, 'لا يوجد تمديد لهذا الطالب.', 'No extension for this student.', 404);
        }
        DB::table('assignment_extensions')->where('id', $prev->id)->delete();
        $this->audit($scope, (int) $course->id, (int) $a->id, (int) $studentId, 'extension_revoke', ['was' => $this->loc($prev->due_at)]);
        return $this->ok(null, $this->ar($l) ? 'تم إلغاء التمديد.' : 'Extension removed.');
    }

    // ------------------------------------------------------------------ export & audit log

    /** CSV بتسليمات تكليف واحد (UTF-8 BOM + حماية من CSV injection). */
    public function export(array $scope, $courseId, $aid, string $l): array
    {
        $acc = $this->access($scope, $courseId, $l);
        if (isset($acc['success'])) {
            return $acc;
        }
        [$course, $canManage] = $acc;
        if (!$canManage) {
            return $this->fail($l, 'غير مسموح لك.', 'Not allowed.', 403);
        }
        $a = $this->findAssignment($course, $aid, true);
        if (!$a) {
            return $this->fail($l, 'التكليف غير موجود.', 'Assignment not found.', 404);
        }
        $ar = $this->ar($l);
        $students = $this->targetStudents($course, $a);
        $subs = DB::table('assignment_submissions')->where('assignment_id', $a->id)->get()->keyBy('student_id');
        $exts = DB::table('assignment_extensions')->where('assignment_id', $a->id)->get()->keyBy('student_id');
        $groups = $this->groupNames($students->pluck('group_id')->all());
        $st = $ar
            ? ['submitted' => 'مسلّم', 'graded' => 'مصحّح', 'returned' => 'مُرجَع', 'none' => 'لم يسلّم']
            : ['submitted' => 'Submitted', 'graded' => 'Graded', 'returned' => 'Returned', 'none' => 'Missing'];
        $yes = $ar ? 'نعم' : 'Yes';
        $no = $ar ? 'لا' : 'No';
        $header = $ar
            ? ['رقم الطالب', 'الاسم', 'المجموعة', 'الحالة', 'وقت التسليم', 'متأخر', 'دقائق التأخير', 'المحاولات', 'الدرجة قبل الخصم', 'خصم التأخير %', 'الدرجة النهائية', 'من', 'تمديد حتى', 'تعليق']
            : ['Student No.', 'Name', 'Group', 'Status', 'Submitted at', 'Late', 'Late minutes', 'Attempts', 'Raw score', 'Penalty %', 'Final score', 'Out of', 'Extended to', 'Feedback'];
        $rows = [];
        foreach ($students as $s) {
            $sub = $subs->get($s->id);
            $ext = $exts->get($s->id);
            $rows[] = [
                $s->student_number, $s->full_name, $s->group_id ? ($groups[(int) $s->group_id] ?? '') : '',
                $sub ? ($st[$sub->status] ?? $sub->status) : $st['none'],
                $sub ? $this->loc($sub->submitted_at) : '',
                $sub ? ($sub->is_late ? $yes : $no) : '',
                $sub ? (int) $sub->late_minutes : '',
                $sub ? (int) $sub->attempts : '',
                $sub && $sub->status === 'graded' ? $this->num($sub->raw_score ?? $sub->score) : '',
                $sub && $sub->status === 'graded' ? $this->num($sub->penalty_percent ?? 0) : '',
                $sub && $sub->status === 'graded' ? $this->num($sub->score) : '',
                $this->num($a->max_score),
                $ext ? $this->loc($ext->due_at) : '',
                $sub ? ($sub->feedback ?? '') : '',
            ];
        }
        $this->audit($scope, (int) $course->id, (int) $a->id, null, 'export', ['rows' => count($rows)]);
        $code = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string) $course->code);
        return $this->ok([
            'filename' => 'assignment_' . $code . '_' . $a->id . '_' . date('Ymd_His') . '.csv',
            'content'  => $this->csvOut($header, $rows),
        ]);
    }

    /** السجل الدائم. $f: assignment_id، student_id، action، page، per_page (≤100). */
    public function auditLog(array $scope, $courseId, array $f, string $l): array
    {
        $acc = $this->access($scope, $courseId, $l);
        if (isset($acc['success'])) {
            return $acc;
        }
        [$course, $canManage] = $acc;
        if (!$canManage) {
            return $this->fail($l, 'غير مسموح لك.', 'Not allowed.', 403);
        }
        $per = max(1, min(100, (int) ($f['per_page'] ?? 30)));
        $page = max(1, (int) ($f['page'] ?? 1));
        $q = DB::table('assignment_audit_logs as g')->where('g.course_id', $course->id)
            ->when(!empty($f['assignment_id']), fn ($w) => $w->where('g.assignment_id', (int) $f['assignment_id']))
            ->when(!empty($f['student_id']), fn ($w) => $w->where('g.student_id', (int) $f['student_id']))
            ->when(!empty($f['action']), fn ($w) => $w->where('g.action', (string) $f['action']));
        $total = (int) (clone $q)->count();
        $rows = $q->leftJoin('users as au', 'au.id', '=', 'g.actor_user_id')
            ->leftJoin('students as st', 'st.id', '=', 'g.student_id')
            ->leftJoin('users as su', 'su.id', '=', 'st.user_id')
            ->leftJoin('course_assignments as ca', 'ca.id', '=', 'g.assignment_id')
            ->orderByDesc('g.id')->forPage($page, $per)
            ->get(['g.id', 'g.assignment_id', 'g.student_id', 'g.actor_role', 'g.action', 'g.meta', 'g.ip', 'g.created_at', 'au.full_name as actor_name', 'su.full_name as student_name', 'ca.title as assignment_title'])
            ->map(fn ($r) => [
                'id' => (int) $r->id, 'assignment_id' => $r->assignment_id ? (int) $r->assignment_id : null, 'assignment_title' => $r->assignment_title,
                'student_id' => $r->student_id ? (int) $r->student_id : null, 'student_name' => $r->student_name,
                'actor_name' => $r->actor_name, 'actor_role' => $r->actor_role, 'action' => $r->action,
                'meta' => $r->meta ? json_decode((string) $r->meta, true) : null, 'ip' => $r->ip, 'created_at' => $this->loc($r->created_at),
            ])->all();
        return $this->ok(['items' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    // ------------------------------------------------------------------ notifications & scheduled maintenance

    private function notifyStudents(Course $course, string $title, ?string $body, string $link, ?int $groupId = null): void
    {
        try {
            $userIds = DB::table('course_enrollments as e')->join('students as s', 's.id', '=', 'e.student_id')
                ->where('e.course_id', $course->id)->whereNotNull('s.user_id')
                ->when($groupId, fn ($q) => $q->where('e.group_id', $groupId))
                ->pluck('s.user_id');
            foreach ($userIds as $uid) {
                $this->notifications->notify((int) $uid, 'course_assignment', $title, trim($this->courseLabel($course) . ($body ? ' — ' . $body : '')), $link, 'normal');
            }
        } catch (\Throwable $e) {
            // الإشعار ليس شرطًا لنجاح العملية.
        }
    }

    /** يشغّل الصيانة الدورية (assignments:notify). */
    public function runMaintenance(): array
    {
        return ['published' => $this->publishDue(), 'reminders' => $this->sendReminders()];
    }

    /** التكليفات المجدولة التي حان وقت نشرها: إشعار نشر واحد فقط (يُحجز بتحديث ذرّي حتى لا يكرره التشغيل المتداخل). */
    public function publishDue(): int
    {
        $n = 0;
        $rows = DB::table('course_assignments as a')->join('courses as c', 'c.id', '=', 'a.course_id')
            ->where('a.status', 'published')->where('c.status', 'active')
            ->whereNotNull('a.publish_at')->where('a.publish_at', '<=', now())->whereNull('a.notified_publish_at')
            ->select('a.*')->limit(500)->get();
        foreach ($rows as $a) {
            $claimed = DB::table('course_assignments')->where('id', $a->id)->whereNull('notified_publish_at')->update(['notified_publish_at' => now()]);
            if (!$claimed) {
                continue;
            }
            $course = Course::find((int) $a->course_id);
            if (!$course) {
                continue;
            }
            $this->notifyStudents($course, 'تكليف جديد: ' . $a->title, $a->due_at ? 'آخر موعد: ' . $this->loc($a->due_at) : null, '/student/assignments', $a->group_id ? (int) $a->group_id : null);
            $this->audit(null, (int) $a->course_id, (int) $a->id, null, 'auto_publish', ['publish_at' => $this->loc($a->publish_at)]);
            $n++;
        }
        return $n;
    }

    /**
     * تذكيرات الموعد (config assignments.reminder_hours) للطلاب الذين لم يسلّموا بعد.
     * يُرسل تذكير كل مدة مرة واحدة لكل تكليف (reminded_hours)، وإذا نُشر التكليف قبل الموعد بمدة أقل من أكبر المدد
     * يُرسل تذكير واحد فقط وتُعلَّم كل المدد الأكبر على أنها مُرسلة. ويُستثنى الطالب الذي لديه تمديد.
     */
    public function sendReminders(): int
    {
        $hours = array_values(array_unique(array_filter(array_map('intval', (array) config('assignments.reminder_hours', [])), fn ($h) => $h > 0)));
        if (!$hours) {
            return 0;
        }
        rsort($hours);
        $n = 0;
        $rows = DB::table('course_assignments as a')->join('courses as c', 'c.id', '=', 'a.course_id')
            ->where('a.status', 'published')->where('c.status', 'active')->whereNull('a.closed_at')
            ->whereNotNull('a.due_at')->where('a.due_at', '>', now())->where('a.due_at', '<=', now()->addHours($hours[0]))
            ->where(function ($w) {
                $w->whereNull('a.publish_at')->orWhere('a.publish_at', '<=', now());
            })
            ->select('a.*')->limit(500)->get();
        foreach ($rows as $a) {
            $left = ($this->ts($a->due_at) - time()) / 3600;
            $sent = array_values(array_filter(array_map('intval', explode(',', (string) $a->reminded_hours))));
            $eligible = array_values(array_filter($hours, fn ($h) => $left <= $h && !in_array($h, $sent, true)));
            if (!$eligible) {
                continue;
            }
            $newSent = array_values(array_unique(array_merge($sent, $eligible)));
            sort($newSent);
            $claimed = DB::table('course_assignments')->where('id', $a->id)
                ->where(function ($w) use ($a) {
                    $a->reminded_hours === null ? $w->whereNull('reminded_hours') : $w->where('reminded_hours', $a->reminded_hours);
                })->update(['reminded_hours' => implode(',', $newSent)]);
            if (!$claimed) {
                continue;
            }
            $course = Course::find((int) $a->course_id);
            if (!$course) {
                continue;
            }
            $userIds = DB::table('course_enrollments as e')->join('students as s', 's.id', '=', 'e.student_id')
                ->leftJoin('assignment_submissions as sub', function ($j) use ($a) {
                    $j->on('sub.student_id', '=', 'e.student_id')->where('sub.assignment_id', '=', $a->id);
                })
                ->leftJoin('assignment_extensions as x', function ($j) use ($a) {
                    $j->on('x.student_id', '=', 'e.student_id')->where('x.assignment_id', '=', $a->id);
                })
                ->where('e.course_id', $a->course_id)->whereNotNull('s.user_id')
                ->when($a->group_id, fn ($q) => $q->where('e.group_id', (int) $a->group_id))
                ->whereNull('sub.id')
                ->where(function ($w) use ($a) {
                    $w->whereNull('x.id')->orWhere('x.due_at', '<=', $a->due_at);
                })
                ->pluck('s.user_id');
            $hl = (int) ceil($left);
            $span = $hl >= 24 ? (int) round($hl / 24) . ' يوم' : max(1, $hl) . ' ساعة';
            foreach ($userIds as $uid) {
                try {
                    $this->notifications->notify((int) $uid, 'course_assignment', 'تذكير: متبقٍ ' . $span . ' على موعد تسليم ' . $a->title, $this->courseLabel($course) . ' — آخر موعد: ' . $this->loc($a->due_at), '/student/assignments', 'high');
                    $n++;
                } catch (\Throwable $e) {
                    // فشل تذكير واحد لا يوقف البقية.
                }
            }
        }
        return $n;
    }
}
