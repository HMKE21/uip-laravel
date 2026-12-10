<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * توليد الرقم الجامعي (الطالب) ورقم عضو هيئة التدريس تلقائيًا.
 *
 * النمط بيتحدد لكل جامعة (universities.student_id_pattern / staff_id_pattern) وفيه التوكنز دي:
 *   {YYYY}  سنة من 4 أرقام      {YY}  سنة من رقمين (سنة بدء الدراسة للطالب، سنة اليوم للدكتور)
 *   {FAC}   كود الكلية          {DEP} كود القسم
 *   {SEQ:n} تسلسل من n خانات (من 2 لـ 9) — إلزامي ومرة واحدة بس
 * الحروف المسموحة برا التوكنز: A-Z a-z 0-9 - _ /
 * مثال: {YY}{FAC}{SEQ:4}  ->  2603 + 0001  =  26030001
 *
 * العدّاد (id_counters) لكل (جامعة، نوع، الجزء الثابت من الرقم)، بيتزوّد داخل transaction مع lockForUpdate،
 * وبعد كده بنتأكد إن الرقم مش مستخدم فعلًا (لو في أرقام اتكتبت يدوي أو اتستوردت) ونكمل للي بعده.
 * كود الكلية/القسم لو مش متحدد بيتحدد تلقائيًا (01، 02 ...) وبيتحفظ عشان يفضل ثابت.
 */
class IdNumberingService
{
    public const DEFAULT_STUDENT = '{YY}{FAC}{SEQ:4}';
    public const DEFAULT_STAFF = 'T{YY}{SEQ:4}';

    private static ?bool $ready = null;

    /** هل الـ migration اتنفذت (الأعمدة والجدول موجودين)؟ بنحفظ النتيجة عشان ما نسألش الداتابيز كل save. */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = Schema::hasTable('id_counters') && Schema::hasColumn('universities', 'student_id_pattern');
            } catch (\Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    // -- الإعدادات -----------------------------------------------------------

    /** @return array{auto:bool, student_pattern:string, staff_pattern:string} */
    public function settings(int $universityId): array
    {
        $row = self::ready() ? DB::table('universities')->where('id', $universityId)->first(['student_id_pattern', 'staff_id_pattern', 'id_auto_generate']) : null;
        return [
            'auto'            => $row ? (bool) $row->id_auto_generate : false,
            'student_pattern' => ($row && $row->student_id_pattern) ? (string) $row->student_id_pattern : self::DEFAULT_STUDENT,
            'staff_pattern'   => ($row && $row->staff_id_pattern) ? (string) $row->staff_id_pattern : self::DEFAULT_STAFF,
        ];
    }

    /** @return string|null رسالة الخطأ (بالعربي) أو null لو النمط سليم */
    public static function patternError(string $pattern): ?string
    {
        $pattern = trim($pattern);
        if ($pattern === '' || mb_strlen($pattern) > 80) {
            return 'النمط مطلوب ولا يزيد عن 80 حرفًا.';
        }
        if (preg_match_all('/\{SEQ:([0-9])\}/', $pattern, $m) !== 1) {
            return 'يجب أن يحتوي النمط على {SEQ:n} مرة واحدة تمامًا (مثال {SEQ:4}).';
        }
        if ((int) $m[1][0] < 2) {
            return 'يجب ألا يقل التسلسل عن خانتين.';
        }
        $rest = preg_replace('/\{(YYYY|YY|FAC|DEP|SEQ:[0-9])\}/', '', $pattern);
        if (preg_match('/[^A-Za-z0-9\-_\/]/', (string) $rest)) {
            return 'مسموح فقط بالحروف الإنجليزية والأرقام و - _ / خارج التوكنز.';
        }
        return null;
    }

    /**
     * @param array{auto?:mixed, student_pattern?:mixed, staff_pattern?:mixed, faculty_codes?:mixed, department_codes?:mixed} $data
     * @return array{success:bool, message:string}
     */
    public function saveSettings(int $universityId, array $data): array
    {
        if (!self::ready()) {
            return ['success' => false, 'message' => 'شغّل php artisan migrate الأول.'];
        }

        $update = [];
        if (array_key_exists('auto', $data)) {
            $update['id_auto_generate'] = filter_var($data['auto'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        }
        foreach (['student_pattern' => 'student_id_pattern', 'staff_pattern' => 'staff_id_pattern'] as $in => $col) {
            if (isset($data[$in])) {
                $p = trim((string) $data[$in]);
                if ($err = self::patternError($p)) {
                    return ['success' => false, 'message' => $err];
                }
                $update[$col] = $p;
            }
        }

        // أكواد الكليات/الأقسام (اختيارية).
        $facCodes = is_array($data['faculty_codes'] ?? null) ? $data['faculty_codes'] : [];
        $depCodes = is_array($data['department_codes'] ?? null) ? $data['department_codes'] : [];
        $seen = [];
        foreach ($facCodes as $id => $code) {
            $code = strtoupper(trim((string) $code));
            if ($code !== '' && !preg_match('/^[A-Z0-9]{1,12}$/', $code)) {
                return ['success' => false, 'message' => 'يجب أن يتكون رمز الكلية من حروف إنجليزية وأرقام فقط (حتى 12).'];
            }
            if ($code !== '' && isset($seen[$code])) {
                return ['success' => false, 'message' => "كود الكلية «{$code}» مكرر."];
            }
            $seen[$code] = true;
        }
        foreach ($depCodes as $id => $code) {
            $code = strtoupper(trim((string) $code));
            if ($code !== '' && !preg_match('/^[A-Z0-9]{1,12}$/', $code)) {
                return ['success' => false, 'message' => 'يجب أن يتكون رمز القسم من حروف إنجليزية وأرقام فقط (حتى 12).'];
            }
        }

        DB::transaction(function () use ($universityId, $update, $facCodes, $depCodes) {
            if ($update) {
                DB::table('universities')->where('id', $universityId)->update($update);
            }
            foreach ($facCodes as $id => $code) {
                $code = strtoupper(trim((string) $code));
                DB::table('faculties')->where('id', (int) $id)->where('university_id', $universityId)->update(['code' => $code !== '' ? $code : null]);
            }
            foreach ($depCodes as $id => $code) {
                $code = strtoupper(trim((string) $code));
                DB::table('departments as d')
                    ->join('faculties as f', 'f.id', '=', 'd.faculty_id')
                    ->where('d.id', (int) $id)->where('f.university_id', $universityId)
                    ->update(['d.code' => $code !== '' ? $code : null]);
            }
        });

        return ['success' => true, 'message' => 'تم حفظ إعدادات الترقيم.'];
    }

    // -- التوليد -------------------------------------------------------------

    /**
     * يولّد رقم جديد ويحجزه (بيزوّد العدّاد). null لو التوليد متوقف، أو النمط محتاج كلية/قسم لسه مش معروفين.
     *
     * @param 'student'|'staff' $kind
     */
    public function generate(string $kind, int $universityId, ?int $facultyId = null, ?int $departmentId = null, ?string $date = null): ?string
    {
        return $this->build($kind, $universityId, $facultyId, $departmentId, $date, true);
    }

    /** نفس generate() بس من غير ما يحجز رقم — للمعاينة في الإعدادات. */
    public function preview(string $kind, int $universityId, ?int $facultyId = null, ?int $departmentId = null): ?string
    {
        return $this->build($kind, $universityId, $facultyId, $departmentId, null, false, true);
    }

    private function build(string $kind, int $universityId, ?int $facultyId, ?int $departmentId, ?string $date, bool $reserve, bool $ignoreAutoFlag = false): ?string
    {
        if (!self::ready() || !in_array($kind, ['student', 'staff'], true)) {
            return null;
        }
        $s = $this->settings($universityId);
        if (!$s['auto'] && !$ignoreAutoFlag) {
            return null;
        }
        $pattern = $kind === 'student' ? $s['student_pattern'] : $s['staff_pattern'];

        try {
            $when = $date ? Carbon::parse($date) : Carbon::now();
        } catch (\Throwable $e) {
            $when = Carbon::now();
        }

        $needsFac = str_contains($pattern, '{FAC}');
        $needsDep = str_contains($pattern, '{DEP}');
        if (($needsFac && !$facultyId) || ($needsDep && !$departmentId)) {
            return null; // هيتولّد لما الكلية/القسم يتحددوا (أو من زرار «توليد الأرقام الناقصة»)
        }

        $fac = $needsFac ? $this->facultyCode($universityId, (int) $facultyId, $reserve) : '';
        $dep = $needsDep ? $this->departmentCode((int) $departmentId, (int) $facultyId, $reserve) : '';

        $width = 4;
        if (preg_match('/\{SEQ:([0-9])\}/', $pattern, $m)) {
            $width = max(2, (int) $m[1]);
        }
        $fixed = str_replace(
            ['{YYYY}', '{YY}', '{FAC}', '{DEP}'],
            [$when->format('Y'), $when->format('y'), $fac, $dep],
            $pattern
        );
        $scopeKey = mb_substr(preg_replace('/\{SEQ:[0-9]\}/', '#', $fixed), 0, 120);

        if (!$reserve) {
            $last = (int) DB::table('id_counters')->where(['university_id' => $universityId, 'kind' => $kind, 'scope_key' => $scopeKey])->value('last_value');
            return $this->format($fixed, $last + 1, $width);
        }

        return DB::transaction(function () use ($universityId, $kind, $scopeKey, $fixed, $width) {
            $where = ['university_id' => $universityId, 'kind' => $kind, 'scope_key' => $scopeKey];
            $row = DB::table('id_counters')->where($where)->lockForUpdate()->first();
            if (!$row) {
                DB::table('id_counters')->insertOrIgnore($where + ['last_value' => 0, 'created_at' => now(), 'updated_at' => now()]);
                $row = DB::table('id_counters')->where($where)->lockForUpdate()->first();
            }
            $n = (int) ($row->last_value ?? 0);
            for ($i = 0; $i < 5000; $i++) {
                $n++;
                $candidate = $this->format($fixed, $n, $width);
                if (!$this->numberInUse($kind, $universityId, $candidate)) {
                    DB::table('id_counters')->where($where)->update(['last_value' => $n, 'updated_at' => now()]);
                    return $candidate;
                }
            }
            return null;
        });
    }

    private function format(string $fixed, int $n, int $width): string
    {
        // $fixed بيحتوي على {SEQ:n} لسه — بنعوّضه بالرقم المتبطّن.
        return preg_replace('/\{SEQ:[0-9]\}/', str_pad((string) $n, $width, '0', STR_PAD_LEFT), $fixed);
    }

    private function numberInUse(string $kind, int $universityId, string $number): bool
    {
        return $kind === 'student'
            ? DB::table('students')->where('university_id', $universityId)->where('student_number', $number)->exists()
            : DB::table('academic_staff')->where('university_id', $universityId)->where('staff_number', $number)->exists();
    }

    // -- أكواد الكليات والأقسام ----------------------------------------------

    private function facultyCode(int $universityId, int $facultyId, bool $persist): string
    {
        $f = DB::table('faculties')->where('id', $facultyId)->where('university_id', $universityId)->first(['id', 'code']);
        if (!$f) {
            return '00';
        }
        if ($f->code !== null && $f->code !== '') {
            return strtoupper((string) $f->code);
        }
        $taken = DB::table('faculties')->where('university_id', $universityId)->whereNotNull('code')->pluck('code')->map(fn ($c) => strtoupper((string) $c))->all();
        $code = $this->nextFree($taken);
        if ($persist) {
            DB::table('faculties')->where('id', $f->id)->update(['code' => $code]);
        }
        return $code;
    }

    private function departmentCode(int $departmentId, int $facultyId, bool $persist): string
    {
        $d = DB::table('departments')->where('id', $departmentId)->first(['id', 'faculty_id', 'code']);
        if (!$d) {
            return '00';
        }
        if ($d->code !== null && $d->code !== '') {
            return strtoupper((string) $d->code);
        }
        $taken = DB::table('departments')->where('faculty_id', $d->faculty_id)->whereNotNull('code')->pluck('code')->map(fn ($c) => strtoupper((string) $c))->all();
        $code = $this->nextFree($taken);
        if ($persist) {
            DB::table('departments')->where('id', $d->id)->update(['code' => $code]);
        }
        return $code;
    }

    /** أصغر كود من خانتين (01، 02 ...) مش موجود في القايمة. */
    private function nextFree(array $taken): string
    {
        $set = array_flip($taken);
        for ($i = 1; $i < 1000; $i++) {
            $c = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            if (!isset($set[$c])) {
                return $c;
            }
        }
        return '99';
    }

    // -- الأرقام الناقصة (الطلبة/الدكاترة القدام) -----------------------------

    /** @return array{students:int, staff:int} عدد الحسابات اللي مالهاش رقم */
    public function missingCounts(int $universityId, ?int $facultyId = null): array
    {
        $s = DB::table('students')->where('university_id', $universityId)->where(fn ($w) => $w->whereNull('student_number')->orWhere('student_number', ''));
        $t = DB::table('academic_staff')->where('university_id', $universityId)->where(fn ($w) => $w->whereNull('staff_number')->orWhere('staff_number', ''));
        if ($facultyId) {
            $s->where('faculty_id', $facultyId);
            $t->where('faculty_id', $facultyId);
        }
        return ['students' => (int) $s->count(), 'staff' => (int) $t->count()];
    }

    /**
     * يولّد رقم لكل حساب مالوش رقم (بالترتيب: الأقدم الأول). اللي نمطه محتاج كلية/قسم مش محدد بيتسجل في skipped.
     *
     * @param 'student'|'staff' $kind
     * @return array{generated:int, skipped:int}
     */
    public function backfill(string $kind, int $universityId, ?int $facultyId = null): array
    {
        $generated = 0;
        $skipped = 0;
        $table = $kind === 'student' ? 'students' : 'academic_staff';
        $col = $kind === 'student' ? 'student_number' : 'staff_number';

        $q = DB::table($table)->where('university_id', $universityId)->where(fn ($w) => $w->whereNull($col)->orWhere($col, ''))->orderBy('id');
        if ($facultyId) {
            $q->where('faculty_id', $facultyId);
        }

        $q->chunkById(200, function ($rows) use ($kind, $universityId, $table, $col, &$generated, &$skipped) {
            foreach ($rows as $r) {
                $date = $kind === 'student' ? ($r->study_start_date ?? $r->created_at ?? null) : ($r->created_at ?? null);
                $num = $this->generate($kind, $universityId, $r->faculty_id ? (int) $r->faculty_id : null, $r->department_id ? (int) $r->department_id : null, $date ? (string) $date : null);
                if ($num === null) {
                    $skipped++;
                    continue;
                }
                DB::table($table)->where('id', $r->id)->update([$col => $num]);
                $generated++;
            }
        });

        return ['generated' => $generated, 'skipped' => $skipped];
    }

    // -- ربط الموديلات (Student / AcademicStaff) -----------------------------

    /** بيتنادى من saving في الموديل: لو الرقم فاضي والجامعة معروفة بيتولّد تلقائيًا. بيبلع أي خطأ — الحفظ ما يتوقفش بسبب الترقيم. */
    public static function autoFill(string $kind, Model $model): void
    {
        $col = $kind === 'student' ? 'student_number' : 'staff_number';
        if (!empty($model->{$col}) || empty($model->university_id) || !self::ready()) {
            return;
        }
        try {
            $date = null;
            if ($kind === 'student' && $model->study_start_date) {
                $date = $model->study_start_date instanceof \DateTimeInterface ? $model->study_start_date->format('Y-m-d') : (string) $model->study_start_date;
            }
            $num = app(self::class)->generate(
                $kind,
                (int) $model->university_id,
                !empty($model->faculty_id) ? (int) $model->faculty_id : null,
                !empty($model->department_id) ? (int) $model->department_id : null,
                $date
            );
            if ($num !== null) {
                $model->{$col} = $num;
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
