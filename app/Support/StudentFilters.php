<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * مصدر واحد لفلاتر قائمة الطلاب. نفس الفلاتر بتشتغل في: القائمة، عدّادات التابات، التصدير، «تحديد كل المطابقين»،
 * والتعديل الجماعي — فلو الشاشة بتعرض ٣٧ طالب، كل عملية جماعية بتشتغل على نفس الـ ٣٧ بالظبط.
 *
 * كل فلتر متعدد القيم بيتقبل: مصفوفة، JSON، أو نص مفصول بفواصل ("1,2,3") — عشان يعدّي في GET و multipart.
 * القيم الخاصة: "none" في group_id / academic_year / current_semester = «اللي من غير».
 */
class StudentFilters
{
    public const STATUSES = ['active', 'inactive', 'suspended', 'pending'];
    public const INVITATIONS = ['pending', 'accepted', 'expired', 'none'];
    public const MISSING = ['student_number', 'academic_year', 'group', 'department', 'photo', 'phone', 'national_id'];
    public const ID_CARD = ['none', 'awaiting_payment', 'ready', 'printed', 'needs_renewal', 'missing_year'];

    /** مصفوفة قيم نظيفة (strings) من array | JSON | "a,b,c". @return string[] */
    public static function tokens($value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY);
        }
        $out = [];
        foreach ((array) $value as $v) {
            if (is_scalar($v) && trim((string) $v) !== '') {
                $out[] = trim((string) $v);
            }
        }

        return array_values(array_unique($out));
    }

    /** أرقام صحيحة موجبة بس. @return int[] */
    public static function ints($value): array
    {
        $out = [];
        foreach (self::tokens($value) as $t) {
            if (ctype_digit($t) && (int) $t > 0) {
                $out[] = (int) $t;
            }
        }

        return array_values(array_unique($out));
    }

    /** قيم من قائمة مسموح بيها بس. @return string[] */
    public static function only($value, array $allowed): array
    {
        return array_values(array_intersect(self::tokens($value), $allowed));
    }

    private static function date($v): ?string
    {
        $v = is_string($v) ? trim($v) : '';

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
    }

    private static function num($v): ?float
    {
        return (is_string($v) || is_numeric($v)) && is_numeric($v) ? (float) $v : null;
    }

    /**
     * الفلاتر من الريكوست (query أو body أو filters{} متداخلة). مفاتيح مفردة قديمة (faculty_id / group_id / department / status)
     * لسه شغالة وبتتحوّل لقوائم.
     *
     * @return array<string,mixed>
     */
    public static function fromRequest(Request $r): array
    {
        $src = $r->input('filters');
        $get = function (string $key) use ($r, $src) {
            if (is_array($src) && array_key_exists($key, $src)) {
                return $src[$key];
            }

            return $r->input($key);
        };

        $department = $get('department');
        $departmentIds = self::ints($get('department_ids') ?? $get('department_id'));
        $departmentName = null;
        if (is_string($department) && trim($department) !== '') {
            if (ctype_digit(trim($department))) {
                $departmentIds[] = (int) $department;
            } else {
                $departmentName = trim($department);
            }
        }

        $f = [
            'search'         => trim((string) ($get('search') ?: $get('q') ?: '')),
            'faculty'        => ($v = $get('faculty')) !== null && trim((string) $v) !== '' ? trim((string) $v) : null,
            'faculty_ids'    => self::ints($get('faculty_ids') ?? $get('faculty_id')),
            'department'     => $departmentName,
            'department_ids' => array_values(array_unique($departmentIds)),
            'group_ids'      => array_values(array_filter(self::tokens($get('group_ids') ?? $get('group_id')), fn ($t) => $t === 'none' || ctype_digit($t))),
            'academic_years' => array_values(array_filter(self::tokens($get('academic_years') ?? $get('academic_year')), fn ($t) => $t === 'none' || ctype_digit($t))),
            'semesters'      => array_values(array_filter(self::tokens($get('semesters') ?? $get('current_semester')), fn ($t) => $t === 'none' || ctype_digit($t))),
            'statuses'       => self::only($get('statuses') ?? $get('status'), self::STATUSES),
            'invitation'     => self::only($get('invitation'), self::INVITATIONS),
            'gender'         => self::only($get('gender'), ['male', 'female']),
            'has_photo'      => in_array($get('has_photo'), ['yes', 'no'], true) ? $get('has_photo') : null,
            'missing'        => self::only($get('missing'), self::MISSING),
            'id_card'        => in_array($get('id_card'), self::ID_CARD, true) ? $get('id_card') : null,
            'created_from'   => self::date($get('created_from')),
            'created_to'     => self::date($get('created_to')),
            'gpa_min'        => self::num($get('gpa_min')),
            'gpa_max'        => self::num($get('gpa_max')),
            'sort'           => (string) ($r->input('sort') ?: 'full_name'),
            'order'          => (string) ($r->input('order') ?: 'asc'),
        ];

        // «محتاج كارت السنة» محتاج اسم السنة الدراسية الحالية (نفس حساب شاشة الكروت).
        if ($f['id_card'] === 'needs_renewal') {
            try {
                $f['study_year_label'] = app(\App\Services\IdCardService::class)->studyYearLabel();
            } catch (\Throwable $e) {
                $f['id_card'] = null;
            }
        }

        return $f;
    }

    /** عدد الفلاتر المفعّلة (من غير البحث والترتيب) — للشارة على زرار الفلاتر. */
    public static function activeCount(array $f): int
    {
        $n = 0;
        foreach (['faculty', 'department', 'has_photo', 'id_card', 'created_from', 'created_to', 'gpa_min', 'gpa_max'] as $k) {
            if (isset($f[$k]) && $f[$k] !== null && $f[$k] !== '') {
                $n++;
            }
        }
        foreach (['faculty_ids', 'department_ids', 'group_ids', 'academic_years', 'semesters', 'statuses', 'invitation', 'gender', 'missing'] as $k) {
            if (!empty($f[$k])) {
                $n++;
            }
        }

        return $n;
    }
}
