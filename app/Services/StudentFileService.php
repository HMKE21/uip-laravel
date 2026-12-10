<?php

namespace App\Services;

use App\Support\Forms\EgyptianNationalId;
use App\Support\Forms\EgyptianPhone;
use Illuminate\Support\Facades\DB;

/**
 * ملف الطالب (لوحة الجامعة/الكلية): كل بيانات الطالب في مكان واحد —
 *  الهوية والحساب، البيانات الشخصية والقانونية (الرقم القومي، الأب، الميلاد، المحافظة...)، الأكاديمي (الكلية/القسم/الفرقة/المواد/الدرجات)،
 *  والمصاريف والخصومات. التعديل على البيانات الشخصية بيتسجّل في الـ audit log، والرقم القومي بيحدّد تاريخ الميلاد والنوع والمحافظة أوتوماتيك.
 * `$scope` = ['role','userId','universityId','facultyId'] (نفس شكل FeeApiController::scope()).
 */
class StudentFileService
{
    public const MILITARY = ['completed', 'exempted', 'postponed', 'not_required'];
    public const MARITAL = ['single', 'married', 'divorced', 'widowed'];
    public const RELIGION = ['muslim', 'christian', 'other'];

    /** عمود => [الحد الأقصى للطول]. كلها نصوص بتتقصّ. */
    private const TEXT = [
        'passport_number' => 30, 'nationality' => 60, 'birth_place' => 120,
        'father_name' => 150, 'father_job' => 120, 'mother_name' => 150,
        'guardian_name' => 150, 'guardian_relation' => 60, 'emergency_name' => 150,
        'address' => 300, 'city' => 100, 'residence_governorate' => 80,
        'admission_type' => 40, 'secondary_certificate' => 80, 'secondary_school' => 150,
    ];
    private const PHONES = ['father_phone', 'mother_phone', 'guardian_phone', 'emergency_phone', 'alt_phone'];
    private const MASKED = ['national_id', 'father_national_id', 'passport_number'];

    public function __construct(private FeeService $fees, private AuditLogService $audit)
    {
    }

    private function ar(string $l): bool
    {
        return $l === 'ar';
    }

    private function fail(string $l, string $ar, string $en, int $code = 422): array
    {
        return ['success' => false, 'message' => $this->ar($l) ? $ar : $en, 'code' => $code];
    }

    private function isManager(array $scope): bool
    {
        return ($scope['role'] ?? null) === 'university' || (($scope['role'] ?? null) === 'faculty' && !empty($scope['facultyId']));
    }

    private function base(array $scope)
    {
        return DB::table('students as s')->join('users as u', 'u.id', '=', 's.user_id')->whereNull('u.deleted_at')
            ->where('s.university_id', $scope['universityId'])
            ->when($scope['role'] === 'faculty', fn ($q) => $q->where('s.faculty_id', (int) $scope['facultyId']));
    }

    private function nm(string $l, $a, $e)
    {
        return $this->ar($l) ? ($a ?: $e) : ($e ?: $a);
    }

    // ------------------------------------------------------------------ read

    /** صف الطالب الكامل (من غير جدول programs — اتشال خلاص، القسم هو الوحدة). */
    private function fetchStudent(array $scope, int $id)
    {
        return $this->base($scope)
            ->leftJoin('faculties as fc', 'fc.id', '=', 's.faculty_id')->leftJoin('departments as dp', 'dp.id', '=', 's.department_id')
            ->leftJoin('student_groups as g', 'g.id', '=', 's.group_id')
            ->where('s.id', $id)
            ->first(['s.*', 'u.full_name', 'u.name_ar', 'u.name_en', 'u.email', 'u.phone', 'u.avatar_path', 'u.status as account_status', 'u.last_login_at',
                'u.created_at as user_created_at', 'u.email_verified_at',
                'fc.name_ar as fac_ar', 'fc.name_en as fac_en', 'dp.name_ar as dep_ar', 'dp.name_en as dep_en', 'g.name as group_name']);
    }

    private function build(array $scope, object $s, string $l): array
    {
        return [
            'identity' => [
                'id' => (int) $s->id, 'user_id' => (int) $s->user_id, 'full_name' => $s->full_name, 'name_ar' => $s->name_ar, 'name_en' => $s->name_en,
                'student_number' => $s->student_number, 'university_email' => $s->university_email ?? null, 'avatar_path' => $s->avatar_path,
            ],
            'account' => [
                'email' => $s->email, 'phone' => $s->phone, 'status' => $s->account_status, 'email_verified' => (bool) $s->email_verified_at,
                'last_login_at' => $s->last_login_at, 'created_at' => $s->user_created_at,
                'invitation_status' => $s->invitation_status ?? null, 'invited_at' => $s->invited_at ?? null, 'accepted_at' => $s->accepted_at ?? null,
            ],
            'academic' => $this->academic($s, $l),
            'personal' => $this->personal((int) $s->id, $s->phone),
            'courses' => $this->courses($scope, (int) $s->id, $l),
        ];
    }

    public function show(array $scope, int $id, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $s = $this->fetchStudent($scope, $id);
        if (!$s) {
            return $this->fail($l, 'الطالب غير موجود.', 'Student not found.', 404);
        }
        $data = $this->build($scope, $s, $l);
        $data['fees'] = $this->feesBlock($scope, (int) $s->id, $l);
        $data['self'] = false;
        return ['success' => true, 'message' => 'OK', 'data' => $data];
    }

    /** ملف الطالب نفسه (قراءة): نفس البيانات من غير الملاحظات الإدارية وملاحظات الإعفاء والخصومات الداخلية. */
    public function showSelf(array $scope, string $l): array
    {
        if (($scope['role'] ?? null) !== 'student' || empty($scope['studentId'])) {
            return $this->fail($l, 'للطلاب فقط.', 'Students only.', 403);
        }
        $s = $this->fetchStudent($scope, (int) $scope['studentId']);
        if (!$s) {
            return $this->fail($l, 'ملف الطالب غير موجود.', 'Student file not found.', 404);
        }
        $data = $this->build($scope, $s, $l);
        $data['personal']['notes'] = null; // ملاحظات إدارية — مش للطالب
        $fees = $this->feesBlock($this->managerScope($scope), (int) $s->id, $l);
        $fees['rows'] = array_map(function ($r) {
            unset($r['waive_note']);
            return $r;
        }, $fees['rows']);
        $fees['discounts'] = null;
        $data['fees'] = $fees;
        $data['self'] = true;
        $data['editable'] = self::SELF_EDITABLE;
        return ['success' => true, 'message' => 'OK', 'data' => $data];
    }

    /** الحقول اللي الطالب يقدر يحدّثها بنفسه (تواصل وإقامة وولي الأمر). الباقي (هوية/أسماء/قومي/تجنيد/قبول) للإدارة فقط. */
    public const SELF_EDITABLE = ['phone', 'alt_phone', 'address', 'city', 'residence_governorate', 'emergency_name', 'emergency_phone',
        'father_phone', 'mother_phone', 'guardian_name', 'guardian_relation', 'guardian_phone'];

    public function saveSelf(array $scope, array $d, string $l): array
    {
        if (($scope['role'] ?? null) !== 'student' || empty($scope['studentId'])) {
            return $this->fail($l, 'للطلاب فقط.', 'Students only.', 403);
        }
        $d = array_intersect_key($d, array_flip(self::SELF_EDITABLE));
        if (!$d) {
            return $this->fail($l, 'لا توجد بيانات للتحديث.', 'Nothing to update.');
        }
        $r = $this->savePersonal($this->managerScope($scope), (int) $scope['studentId'], $d, $l);
        if (!$r['success']) {
            return $r;
        }
        $out = $this->showSelf($scope, $l);
        return $out['success'] ? $this->msg($out, $this->ar($l) ? 'تم تحديث بياناتك.' : 'Your details were updated.') : $out;
    }

    /** نطاق إداري داخلي بحدود جامعة الطالب بس — بنستخدمه لقراءة المصاريف/حفظ التواصل للطالب نفسه (الـ id بيتثبّت من الحساب مش من الطلب). */
    private function managerScope(array $scope): array
    {
        return ['role' => 'university', 'userId' => (int) $scope['userId'], 'universityId' => (int) $scope['universityId'], 'facultyId' => null];
    }

    private function academic(object $s, string $l): array
    {
        return [
            'faculty_id' => $s->faculty_id ? (int) $s->faculty_id : null, 'faculty' => $this->nm($l, $s->fac_ar, $s->fac_en),
            'department_id' => $s->department_id ? (int) $s->department_id : null, 'department' => $this->nm($l, $s->dep_ar, $s->dep_en),
            'academic_year' => $s->academic_year !== null ? (int) $s->academic_year : null, 'current_semester' => $s->current_semester !== null ? (int) $s->current_semester : null,
            'gpa' => $s->gpa !== null ? (float) $s->gpa : null,
            'study_start_date' => $s->study_start_date, 'expected_graduation_date' => $s->expected_graduation_date,
            'group_id' => $s->group_id ? (int) $s->group_id : null, 'group_name' => $s->group_name,
        ];
    }

    /** المواد المسجّل فيها + الدرجات المنشورة + معدل محسوب من الدرجات المنشورة. */
    private function courses(array $scope, int $studentId, string $l): array
    {
        $rows = DB::table('course_enrollments as e')->join('courses as c', 'c.id', '=', 'e.course_id')
            ->leftJoin('course_final_grades as g', fn ($j) => $j->on('g.course_id', '=', 'c.id')->on('g.student_id', '=', 'e.student_id'))
            ->where('e.student_id', $studentId)->where('c.university_id', $scope['universityId'])
            ->orderByDesc('e.id')->limit(200)
            ->get(['c.id', 'c.code', 'c.name_ar', 'c.name_en', 'c.credit_hours', 'c.academic_year', 'c.semester', 'c.status', 'e.source', 'e.enrolled_at',
                'g.letter', 'g.percentage', 'g.grade_points', 'g.is_fail', 'g.deprived', 'g.status as grade_status']);
        $hours = 0;
        $pts = 0.0;
        $gradedHours = 0;
        $passed = 0;
        $failed = 0;
        $list = [];
        foreach ($rows as $r) {
            $published = $r->grade_status === 'published';
            $ch = (int) $r->credit_hours;
            if ($r->status === 'active' && $r->source !== 'summer') {
                $hours += $ch;
            }
            if ($published && $r->grade_points !== null && $ch > 0 && !$r->deprived) {
                $pts += (float) $r->grade_points * $ch;
                $gradedHours += $ch;
            }
            if ($published) {
                $r->is_fail ? $failed++ : $passed++;
            }
            $list[] = [
                'id' => (int) $r->id, 'code' => $r->code, 'name' => $this->nm($l, $r->name_ar, $r->name_en), 'credit_hours' => $r->credit_hours !== null ? $ch : null,
                'academic_year' => $r->academic_year !== null ? (int) $r->academic_year : null, 'semester' => $r->semester !== null ? (int) $r->semester : null,
                'source' => $r->source, 'enrolled_at' => $r->enrolled_at,
                'grade' => $published ? ['letter' => $r->letter, 'percentage' => (float) $r->percentage, 'points' => $r->grade_points !== null ? (float) $r->grade_points : null, 'fail' => (bool) $r->is_fail, 'deprived' => (bool) $r->deprived] : null,
            ];
        }
        return [
            'total' => count($list), 'current_hours' => $hours, 'graded_hours' => $gradedHours, 'passed' => $passed, 'failed' => $failed,
            'computed_gpa' => $gradedHours > 0 ? round($pts / $gradedHours, 2) : null, 'list' => $list,
        ];
    }

    private function feesBlock(array $scope, int $studentId, string $l): array
    {
        $empty = ['totals' => ['total' => 0.0, 'paid' => 0.0, 'balance' => 0.0, 'overdue' => 0, 'open' => 0], 'rows' => [], 'discounts' => null];
        try {
            $ledger = $this->fees->ledger($scope, ['student_id' => $studentId], $l);
            $rows = $ledger['success'] ? ($ledger['data'] ?? []) : [];
            $tot = $empty['totals'];
            foreach ($rows as $r) {
                if ($r['status'] === 'waived') {
                    continue;
                }
                $tot['total'] += $r['amount'];
                $tot['paid'] += $r['paid'];
                $tot['balance'] += $r['balance'];
                $tot['overdue'] += $r['overdue'] ? 1 : 0;
                $tot['open'] += in_array($r['status'], ['unpaid', 'partial'], true) ? 1 : 0;
            }
            foreach (['total', 'paid', 'balance'] as $k) {
                $tot[$k] = round($tot[$k], 2);
            }
            $disc = $this->fees->studentDiscounts($scope, $studentId, $l);
            return ['totals' => $tot, 'rows' => array_values($rows), 'discounts' => $disc['success'] ? $disc['data'] : null];
        } catch (\Throwable $e) {
            report($e);
            return $empty;
        }
    }

    // ------------------------------------------------------------------ personal / legal

    private const FIELDS = ['national_id', 'passport_number', 'nationality', 'religion', 'gender', 'birth_date', 'birth_place', 'governorate_code', 'governorate',
        'father_name', 'father_job', 'father_phone', 'father_national_id', 'mother_name', 'mother_phone', 'guardian_name', 'guardian_relation', 'guardian_phone',
        'emergency_name', 'emergency_phone', 'address', 'city', 'residence_governorate', 'alt_phone', 'military_status', 'marital_status',
        'admission_type', 'secondary_certificate', 'secondary_year', 'secondary_score', 'secondary_percentage', 'secondary_school', 'notes'];

    /** المطلوب لاكتمال الملف (والموقف من التجنيد للذكور بس). */
    private const REQUIRED = ['national_id', 'birth_date', 'gender', 'governorate', 'nationality', 'father_name', 'mother_name', 'address', 'city', 'guardian_phone', 'secondary_certificate'];

    private function personal(int $studentId, ?string $userPhone): array
    {
        $row = DB::table('student_personal_data')->where('student_id', $studentId)->first();
        $out = [];
        foreach (self::FIELDS as $f) {
            $out[$f] = $row->{$f} ?? null;
        }
        foreach (['secondary_score', 'secondary_percentage'] as $f) {
            $out[$f] = $out[$f] !== null ? (float) $out[$f] : null;
        }
        $out['secondary_year'] = $out['secondary_year'] !== null ? (int) $out['secondary_year'] : null;
        $out['phone'] = $userPhone;
        $nid = EgyptianNationalId::parse($out['national_id']);
        $out['derived'] = $nid ? ['birth_date' => $nid['birth_date'], 'gender' => $nid['gender'], 'governorate' => $nid['governorate_ar'], 'age' => $nid['age']] : null;
        $req = self::REQUIRED;
        if (($out['gender'] ?? null) === 'male') {
            $req[] = 'military_status';
        }
        $missing = array_values(array_filter($req, fn ($k) => $k === 'guardian_phone'
            ? empty($out['guardian_phone']) && empty($out['father_phone'])
            : ($out[$k] === null || $out[$k] === '')));
        $out['completeness'] = ['percent' => (int) round((count($req) - count($missing)) / count($req) * 100), 'missing' => $missing];
        $out['updated_at'] = $row->updated_at ?? null;
        return $out;
    }

    /**
     * $lean = true (الاستيراد الجماعي): نفس التحقق والحفظ والـ audit بالظبط، بس من غير ما نبني ملف الطالب كامل
     * (show() بيجيب المواد والمصاريف) — مع ألف صف ده الفرق بين ثواني ودقايق.
     */
    public function savePersonal(array $scope, int $id, array $d, string $l, bool $lean = false): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $s = $this->base($scope)->where('s.id', $id)->first(['s.id', 's.user_id']);
        if (!$s) {
            return $this->fail($l, 'الطالب غير موجود.', 'Student not found.', 404);
        }
        $clean = fn ($v, int $max) => ($t = trim((string) $v)) === '' ? null : mb_substr($t, 0, $max);
        $row = [];
        foreach (self::TEXT as $k => $max) {
            if (array_key_exists($k, $d)) {
                $row[$k] = $clean($d[$k], $max);
            }
        }
        if (array_key_exists('notes', $d)) {
            $row['notes'] = $clean($d['notes'], 3000);
        }
        foreach (self::PHONES as $k) {
            if (!array_key_exists($k, $d)) {
                continue;
            }
            $v = $clean($d[$k], 30);
            if ($v !== null) {
                $n = EgyptianPhone::normalize($v);
                if ($n) {
                    $v = $n;
                } elseif (!preg_match('/^\+?[0-9\s\-]{7,20}$/', $v)) {
                    return $this->fail($l, 'رقم التليفون غير صحيح: ' . $v, 'Invalid phone number: ' . $v);
                }
            }
            $row[$k] = $v;
        }
        foreach (['religion' => self::RELIGION, 'military_status' => self::MILITARY, 'marital_status' => self::MARITAL, 'gender' => ['male', 'female']] as $k => $allowed) {
            if (array_key_exists($k, $d)) {
                $v = $clean($d[$k], 30);
                if ($v !== null && !in_array($v, $allowed, true)) {
                    return $this->fail($l, "قيمة غير صالحة في الحقل {$k}.", "Invalid value for {$k}.");
                }
                $row[$k] = $v;
            }
        }
        // الرقم القومي → تاريخ الميلاد + النوع + المحافظة (مصدر واحد للحقيقة)
        foreach (['national_id', 'father_national_id'] as $k) {
            if (!array_key_exists($k, $d)) {
                continue;
            }
            $raw = trim((string) $d[$k]);
            if ($raw === '') {
                $row[$k] = null;
                continue;
            }
            $n = EgyptianNationalId::normalize($raw);
            if (!$n) {
                return $this->fail($l, 'الرقم القومي غير صحيح — يجب أن يتكون من 14 رقمًا صحيحًا (تاريخ ميلاد ورمز محافظة صالحَين).', 'Invalid national ID — it must be a valid 14-digit Egyptian ID.');
            }
            $row[$k] = $n;
        }
        if (!empty($row['national_id'])) {
            $dup = DB::table('student_personal_data as p')->join('students as s2', 's2.id', '=', 'p.student_id')
                ->where('p.national_id', $row['national_id'])->where('s2.university_id', $scope['universityId'])->where('p.student_id', '!=', $id)
                ->join('users as u2', 'u2.id', '=', 's2.user_id')->first(['s2.student_number', 'u2.full_name']);
            if ($dup) {
                return $this->fail($l, "هذا الرقم القومي مسجّل لطالب آخر: {$dup->full_name} ({$dup->student_number}).", "This national ID already belongs to another student: {$dup->full_name} ({$dup->student_number}).", 409);
            }
            $p = EgyptianNationalId::parse($row['national_id']);
            $row['birth_date'] = $p['birth_date'];
            $row['gender'] = $p['gender'];
            $row['governorate_code'] = $p['governorate_code'];
            $row['governorate'] = $p['governorate_ar'];
        } else {
            if (array_key_exists('birth_date', $d)) {
                $bd = trim((string) $d['birth_date']);
                if ($bd !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $bd) || !checkdate((int) substr($bd, 5, 2), (int) substr($bd, 8, 2), (int) substr($bd, 0, 4)) || $bd > date('Y-m-d') || $bd < '1930-01-01')) {
                    return $this->fail($l, 'تاريخ الميلاد غير صحيح.', 'Invalid birth date.');
                }
                $row['birth_date'] = $bd !== '' ? $bd : null;
            }
            if (array_key_exists('governorate', $d)) {
                $row['governorate'] = $clean($d['governorate'], 80);
                $row['governorate_code'] = null;
            }
        }
        if (array_key_exists('secondary_year', $d)) {
            $y = $d['secondary_year'] === null || $d['secondary_year'] === '' ? null : (int) $d['secondary_year'];
            if ($y !== null && ($y < 1980 || $y > (int) date('Y') + 1)) {
                return $this->fail($l, 'سنة الثانوية غير صحيحة.', 'Invalid secondary-school year.');
            }
            $row['secondary_year'] = $y;
        }
        foreach (['secondary_score' => 1000, 'secondary_percentage' => 100] as $k => $max) {
            if (array_key_exists($k, $d)) {
                $v = $d[$k] === null || $d[$k] === '' ? null : round((float) $d[$k], 2);
                if ($v !== null && ($v < 0 || $v > $max)) {
                    return $this->fail($l, "يجب أن تكون قيمة {$k} بين 0 و {$max}.", "{$k} must be between 0 and {$max}.");
                }
                $row[$k] = $v;
            }
        }
        $userPhone = null;
        $setPhone = array_key_exists('phone', $d);
        if ($setPhone) {
            $raw = trim((string) $d['phone']);
            if ($raw !== '') {
                $userPhone = EgyptianPhone::normalize($raw);
                if (!$userPhone) {
                    return $this->fail($l, 'رقم موبايل الطالب غير صحيح.', 'Invalid student mobile number.');
                }
            }
        }

        $before = (array) (DB::table('student_personal_data')->where('student_id', $id)->first() ?? []);
        DB::transaction(function () use ($id, $row, $scope, $s, $setPhone, $userPhone) {
            $row['updated_by_user_id'] = $scope['userId'];
            $row['updated_at'] = now();
            if (DB::table('student_personal_data')->where('student_id', $id)->exists()) {
                DB::table('student_personal_data')->where('student_id', $id)->update($row);
            } else {
                DB::table('student_personal_data')->insert($row + ['student_id' => $id, 'created_at' => now()]);
            }
            if ($setPhone) {
                DB::table('users')->where('id', $s->user_id)->update(['phone' => $userPhone, 'updated_at' => now()]);
            }
        });

        $mask = fn ($k, $v) => $v !== null && in_array($k, self::MASKED, true) ? '***' . substr((string) $v, -4) : $v;
        $old = [];
        $new = [];
        foreach ($row as $k => $v) {
            if (in_array($k, ['updated_by_user_id', 'updated_at'], true)) {
                continue;
            }
            if (($before[$k] ?? null) != $v) {
                $old[$k] = $mask($k, $before[$k] ?? null);
                $new[$k] = $mask($k, $v);
            }
        }
        if ($old || $new) {
            try {
                $this->audit->record($scope['userId'], 'university.student_personal_update', 'Student', $id, $old, $new);
            } catch (\Throwable $e) {
            }
        }

        if ($lean) {
            return ['success' => true, 'message' => $this->ar($l) ? 'تم حفظ بيانات الطالب.' : 'Student data saved.'];
        }

        return $this->msg($this->show($scope, $id, $l), $this->ar($l) ? 'تم حفظ بيانات الطالب.' : 'Student data saved.');
    }

    private function msg(array $r, string $m): array
    {
        if ($r['success']) {
            $r['message'] = $m;
        }
        return $r;
    }
}
