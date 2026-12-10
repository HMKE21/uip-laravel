<?php

namespace App\Services;

use App\Support\Forms\EgyptianNationalId;
use App\Support\Forms\EgyptianPhone;
use Illuminate\Support\Facades\DB;

/**
 * البيانات الشخصية والوظيفية والعلمية لعضو هيئة التدريس (جدول academic_staff_personal_data).
 * نفس منطق StudentFileService::savePersonal: الرقم القومي بيحدّد الميلاد والنوع والمحافظة، والتعديل بيتسجّل في الـ audit log.
 * الصلاحية بتتحدد من الكنترولر (جامعة / كلية) — الخدمة بتتأكد بس إن العضو تابع لنفس الجامعة (والكلية لو حساب كلية).
 */
class StaffPersonalDataService
{
    public const MILITARY = ['completed', 'exempted', 'postponed', 'not_required'];
    public const MARITAL = ['single', 'married', 'divorced', 'widowed'];
    public const RELIGION = ['muslim', 'christian', 'other'];
    public const DEGREE = ['diploma', 'bachelor', 'master', 'phd', 'other'];

    /** عمود => الحد الأقصى للطول. نصوص بتتقصّ. */
    private const TEXT = [
        'passport_number' => 30, 'nationality' => 60, 'birth_place' => 120,
        'address' => 300, 'city' => 100, 'residence_governorate' => 80,
        'emergency_name' => 150, 'emergency_relation' => 60,
        'degree_major' => 150, 'degree_university' => 150, 'degree_country' => 80,
        'job_title' => 150, 'appointment_decision_no' => 60,
        'orcid' => 30, 'google_scholar_url' => 255, 'linkedin_url' => 255, 'website_url' => 255,
    ];
    private const LONG_TEXT = ['research_interests' => 3000, 'notes' => 3000];
    private const PHONES = ['alt_phone', 'emergency_phone'];
    private const URLS = ['google_scholar_url', 'linkedin_url', 'website_url'];
    private const DATES = ['hire_date', 'contract_end_date'];
    private const MASKED = ['national_id', 'passport_number'];

    public const FIELDS = ['national_id', 'passport_number', 'nationality', 'religion', 'gender', 'birth_date', 'birth_place', 'governorate_code', 'governorate',
        'marital_status', 'military_status',
        'alt_phone', 'personal_email', 'address', 'city', 'residence_governorate', 'emergency_name', 'emergency_relation', 'emergency_phone',
        'highest_degree', 'degree_major', 'degree_university', 'degree_country', 'degree_year',
        'job_title', 'hire_date', 'contract_end_date', 'appointment_decision_no',
        'research_interests', 'orcid', 'google_scholar_url', 'linkedin_url', 'website_url', 'notes'];

    /** المطلوب لاكتمال الملف (الموقف من التجنيد للذكور بس). */
    private const REQUIRED = ['national_id', 'birth_date', 'gender', 'nationality', 'address', 'city', 'emergency_phone', 'highest_degree', 'degree_major', 'hire_date'];

    public function __construct(private AuditLogService $audit)
    {
    }

    /** الكتلة الشخصية الكاملة + نسبة اكتمال الملف. */
    public function get(int $staffId, ?string $userPhone): array
    {
        $row = DB::table('academic_staff_personal_data')->where('staff_id', $staffId)->first();
        $out = [];
        foreach (self::FIELDS as $f) {
            $out[$f] = $row->{$f} ?? null;
        }
        $out['degree_year'] = $out['degree_year'] !== null ? (int) $out['degree_year'] : null;
        $out['phone'] = $userPhone;
        $nid = EgyptianNationalId::parse($out['national_id']);
        $out['derived'] = $nid ? ['birth_date' => $nid['birth_date'], 'gender' => $nid['gender'], 'governorate' => $nid['governorate_ar'], 'age' => $nid['age']] : null;
        if ($out['birth_date']) {
            $out['age'] = (int) floor((time() - strtotime((string) $out['birth_date'])) / 31557600);
        } else {
            $out['age'] = null;
        }

        $req = self::REQUIRED;
        if (($out['gender'] ?? null) === 'male') {
            $req[] = 'military_status';
        }
        $missing = array_values(array_filter($req, fn ($k) => $out[$k] === null || $out[$k] === ''));
        $out['completeness'] = ['percent' => (int) round((count($req) - count($missing)) / count($req) * 100), 'missing' => $missing];
        $out['updated_at'] = $row->updated_at ?? null;

        return $out;
    }

    /**
     * @return array{success:bool,message:string,code?:int}
     */
    public function save(int $id, int $universityId, ?int $facultyId, int $actingUserId, array $d, string $l = 'ar'): array
    {
        $ar = $l === 'ar';
        $fail = fn (string $a, string $e, int $code = 422) => ['success' => false, 'message' => $ar ? $a : $e, 'code' => $code];

        $q = DB::table('academic_staff as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.id', $id)->where('s.university_id', $universityId);
        if ($facultyId) {
            $q->where('s.faculty_id', $facultyId);
        }
        $staff = $q->first(['s.id', 's.user_id']);
        if (!$staff) {
            return $fail('عضو هيئة التدريس غير موجود.', 'Staff member not found.', 404);
        }

        $clean = fn ($v, int $max) => ($t = trim((string) $v)) === '' ? null : mb_substr($t, 0, $max);
        $row = [];

        foreach (self::TEXT as $k => $max) {
            if (array_key_exists($k, $d)) {
                $row[$k] = $clean($d[$k], $max);
            }
        }
        foreach (self::LONG_TEXT as $k => $max) {
            if (array_key_exists($k, $d)) {
                $row[$k] = $clean($d[$k], $max);
            }
        }
        foreach (self::URLS as $k) {
            if (isset($row[$k]) && $row[$k] !== null && !preg_match('#^https?://#i', $row[$k])) {
                $row[$k] = 'https://' . $row[$k];
            }
        }
        if (array_key_exists('personal_email', $d)) {
            $e = $clean($d['personal_email'], 190);
            if ($e !== null && !filter_var($e, FILTER_VALIDATE_EMAIL)) {
                return $fail('البريد الشخصي غير صحيح.', 'Invalid personal email.');
            }
            $row['personal_email'] = $e;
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
                    return $fail('رقم التليفون غير صحيح: ' . $v, 'Invalid phone number: ' . $v);
                }
            }
            $row[$k] = $v;
        }
        $enums = ['religion' => self::RELIGION, 'military_status' => self::MILITARY, 'marital_status' => self::MARITAL, 'gender' => ['male', 'female'], 'highest_degree' => self::DEGREE];
        foreach ($enums as $k => $allowed) {
            if (array_key_exists($k, $d)) {
                $v = $clean($d[$k], 30);
                if ($v !== null && !in_array($v, $allowed, true)) {
                    return $fail("قيمة غير صالحة في الحقل {$k}.", "Invalid value for {$k}.");
                }
                $row[$k] = $v;
            }
        }

        // الرقم القومي → تاريخ الميلاد + النوع + المحافظة (مصدر واحد للحقيقة)
        if (array_key_exists('national_id', $d)) {
            $raw = trim((string) $d['national_id']);
            if ($raw === '') {
                $row['national_id'] = null;
            } else {
                $n = EgyptianNationalId::normalize($raw);
                if (!$n) {
                    return $fail('الرقم القومي غير صحيح — يجب أن يتكون من 14 رقمًا صحيحًا (تاريخ ميلاد ورمز محافظة صالحَين).', 'Invalid national ID — it must be a valid 14-digit Egyptian ID.');
                }
                $row['national_id'] = $n;
            }
        }
        if (!empty($row['national_id'])) {
            $dup = DB::table('academic_staff_personal_data as p')->join('academic_staff as s2', 's2.id', '=', 'p.staff_id')
                ->join('users as u2', 'u2.id', '=', 's2.user_id')
                ->where('p.national_id', $row['national_id'])->where('s2.university_id', $universityId)->where('p.staff_id', '!=', $id)
                ->first(['s2.staff_number', 'u2.full_name']);
            if ($dup) {
                return $fail(
                    "هذا الرقم القومي مسجّل لعضو آخر: {$dup->full_name} ({$dup->staff_number}).",
                    "This national ID already belongs to another staff member: {$dup->full_name} ({$dup->staff_number}).",
                    409
                );
            }
            $p = EgyptianNationalId::parse($row['national_id']);
            $row['birth_date'] = $p['birth_date'];
            $row['gender'] = $p['gender'];
            $row['governorate_code'] = $p['governorate_code'];
            $row['governorate'] = $p['governorate_ar'];
        } else {
            if (array_key_exists('birth_date', $d)) {
                $bd = trim((string) $d['birth_date']);
                if ($bd !== '' && (!$this->validDate($bd) || $bd > date('Y-m-d') || $bd < '1930-01-01')) {
                    return $fail('تاريخ الميلاد غير صحيح.', 'Invalid birth date.');
                }
                $row['birth_date'] = $bd !== '' ? $bd : null;
            }
            if (array_key_exists('governorate', $d)) {
                $row['governorate'] = $clean($d['governorate'], 80);
                $row['governorate_code'] = null;
            }
        }

        foreach (self::DATES as $k) {
            if (array_key_exists($k, $d)) {
                $v = trim((string) $d[$k]);
                if ($v !== '' && !$this->validDate($v)) {
                    return $fail('تاريخ غير صحيح في الحقل ' . $k . '.', "Invalid date in {$k}.");
                }
                $row[$k] = $v !== '' ? $v : null;
            }
        }
        if (array_key_exists('degree_year', $d)) {
            $y = $d['degree_year'] === null || $d['degree_year'] === '' ? null : (int) $d['degree_year'];
            if ($y !== null && ($y < 1950 || $y > (int) date('Y') + 1)) {
                return $fail('سنة الحصول على الدرجة غير صحيحة.', 'Invalid degree year.');
            }
            $row['degree_year'] = $y;
        }

        $before = (array) (DB::table('academic_staff_personal_data')->where('staff_id', $id)->first() ?? []);
        $mergedHire = $row['hire_date'] ?? ($before['hire_date'] ?? null);
        $mergedEnd = $row['contract_end_date'] ?? ($before['contract_end_date'] ?? null);
        if ($mergedHire && $mergedEnd && $mergedEnd < $mergedHire) {
            return $fail('يجب أن تكون نهاية العقد بعد تاريخ التعيين.', 'Contract end must be after the hire date.');
        }

        DB::transaction(function () use ($id, $row, $actingUserId) {
            $row['updated_by_user_id'] = $actingUserId;
            $row['updated_at'] = now();
            if (DB::table('academic_staff_personal_data')->where('staff_id', $id)->exists()) {
                DB::table('academic_staff_personal_data')->where('staff_id', $id)->update($row);
            } else {
                DB::table('academic_staff_personal_data')->insert($row + ['staff_id' => $id, 'created_at' => now()]);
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
                $this->audit->record($actingUserId, 'academic_staff.personal_update', 'AcademicStaff', $id, $old, $new);
            } catch (\Throwable $e) {
                // الـ audit مش لازم يوقّع الحفظ
            }
        }

        return ['success' => true, 'message' => $ar ? 'تم حفظ بيانات عضو هيئة التدريس.' : 'Staff data saved.'];
    }

    private function validDate(string $v): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4));
    }
}
