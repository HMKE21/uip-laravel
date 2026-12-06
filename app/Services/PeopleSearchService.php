<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * بحث موحّد عن الناس (طلاب / دكاترة / معيدين) داخل جامعة الباحث، بأي طريقة:
 * الاسم (بتجاهل الألقاب وفروق أ/ا ى/ي ة/ه) أو اليوزرنيم أو الرقم الجامعي/رقم عضو هيئة التدريس،
 * أو الإيميل الكامل (بس لو صاحبه مسمّح بكده في user_network_settings.email_searchable).
 * فلاتر: النوع، الكلية، القسم، السنة الدراسية. شغّال قبل إنشاء المشروع وبعده (project_uuid اختياري).
 */
class PeopleSearchService
{
    public const ROLES_FOR_STUDENT = ['student_member', 'collaborator'];
    public const ROLES_FOR_STAFF   = ['supervisor', 'professor', 'principal_investigator', 'teaching_assistant'];

    private const TITLES = ['دكتور', 'الدكتور', 'دكتوره', 'د', 'استاذ', 'الاستاذ', 'اد', 'ا', 'م', 'مهندس', 'dr', 'prof', 'eng'];
    private const TA_RANKS = ['teaching assistant', 'demonstrator'];

    /** @return int|null جامعة الباحث: طالب أو عضو هيئة تدريس، أو جامعة مشروع معيّن. */
    public function universityFor(int $userId, ?string $projectUuid = null): ?int
    {
        if ($projectUuid) {
            $p = DB::table('projects')->where('uuid', $projectUuid)->first(['university_id', 'owner_id']);
            if ($p) {
                return (int) ($p->university_id ?: DB::table('students')->where('user_id', $p->owner_id)->value('university_id')) ?: null;
            }
        }
        $uni = DB::table('students')->where('user_id', $userId)->value('university_id')
            ?: DB::table('academic_staff')->where('user_id', $userId)->value('university_id');
        return $uni ? (int) $uni : null;
    }

    /** خيارات الفلاتر (كليات + أقسام الجامعة) للـ UI. */
    public function filterOptions(int $universityId): array
    {
        $faculties = DB::table('faculties')->where('university_id', $universityId)->orderBy('name_ar')->get(['id', 'name_ar', 'name_en']);
        $departments = DB::table('departments as d')
            ->join('faculties as f', 'f.id', '=', 'd.faculty_id')
            ->where('f.university_id', $universityId)->orderBy('d.name_ar')
            ->get(['d.id', 'd.faculty_id', 'd.name_ar', 'd.name_en']);
        return [
            'faculties'   => $faculties->map(fn ($r) => ['id' => (int) $r->id, 'name' => ['ar' => $r->name_ar, 'en' => $r->name_en]])->all(),
            'departments' => $departments->map(fn ($r) => ['id' => (int) $r->id, 'faculty_id' => (int) $r->faculty_id, 'name' => ['ar' => $r->name_ar, 'en' => $r->name_en]])->all(),
            'kinds'       => ['student', 'doctor', 'ta'],
        ];
    }

    /**
     * @param array{q?:string,kind?:string,faculty_id?:int,department_id?:int,academic_year?:int,project_uuid?:string,limit?:int,exclude_user_ids?:int[]} $f
     */
    public function search(int $searcherId, array $f): array
    {
        $projectUuid = !empty($f['project_uuid']) ? (string) $f['project_uuid'] : null;
        $uniId = $this->universityFor($searcherId, $projectUuid);
        if (!$uniId) {
            return [];
        }
        $q = trim((string) ($f['q'] ?? ''));
        $kind = (string) ($f['kind'] ?? '');
        $facultyId = (int) ($f['faculty_id'] ?? 0);
        $departmentId = (int) ($f['department_id'] ?? 0);
        $year = (int) ($f['academic_year'] ?? 0);
        $hasFilter = $kind !== '' || $facultyId > 0 || $departmentId > 0 || $year > 0;
        if (mb_strlen($q) < 2 && !$hasFilter) {
            return [];
        }

        $fold = fn (string $v) => strtr(mb_strtolower($v), ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه']);
        $esc = fn (string $v) => str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v);
        $foldCol = fn (string $col) => "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE($col,'أ','ا'),'إ','ا'),'آ','ا'),'ى','ي'),'ة','ه'),'ـ','')";
        $tokens = array_values(array_filter(
            preg_split('/[\s\.\/,،]+/u', $fold($q), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            fn ($t) => !in_array($t, self::TITLES, true)
        ));
        if (mb_strlen($q) >= 2 && !$tokens && !$hasFilter) {
            return [];
        }

        $already = [];
        $projectId = null;
        if ($projectUuid) {
            $projectId = DB::table('projects')->where('uuid', $projectUuid)->value('id');
            if ($projectId) {
                $already = DB::table('project_team_members')->where('project_id', $projectId)->whereNotNull('user_id')
                    ->whereNotIn('status', ['rejected', 'removed'])->pluck('user_id')->map(fn ($v) => (int) $v)->all();
                $ownerId = (int) DB::table('projects')->where('id', $projectId)->value('owner_id');
                $already[] = $ownerId;
            }
        }
        $exclude = array_values(array_unique(array_merge([$searcherId], array_map('intval', (array) ($f['exclude_user_ids'] ?? [])))));

        $rows = DB::table('users as u')
            ->leftJoin('students as s', 's.user_id', '=', 'u.id')
            ->leftJoin('academic_staff as a', 'a.user_id', '=', 'u.id')
            ->leftJoin('academic_ranks as r', 'r.id', '=', 'a.academic_rank_id')
            ->leftJoin('faculties as fa', 'fa.id', '=', DB::raw('COALESCE(s.faculty_id, a.faculty_id)'))
            ->leftJoin('departments as de', 'de.id', '=', DB::raw('COALESCE(s.department_id, a.department_id)'))
            ->whereNull('u.deleted_at')->whereIn('u.status', ['active', 'pending'])
            ->whereNotIn('u.id', $exclude)
            ->where(function ($w) use ($uniId) {
                $w->where('s.university_id', $uniId)->orWhere(function ($x) use ($uniId) {
                    $x->where('a.university_id', $uniId)->where('a.status', 'active');
                });
            });

        $emailGate = Schema::hasTable('user_network_settings');
        if ($emailGate) {
            $rows->leftJoin('user_network_settings as ns', 'ns.user_id', '=', 'u.id');
        }
        $hasUsername = Schema::hasColumn('users', 'username');

        foreach ($tokens as $tok) {
            $like = '%' . $esc(ltrim($tok, '@')) . '%';
            $rows->where(function ($w) use ($like, $tok, $foldCol, $hasUsername, $emailGate) {
                $w->whereRaw($foldCol('LOWER(u.full_name)') . ' LIKE ?', [$like])
                  ->orWhere('s.student_number', 'like', $like)
                  ->orWhere('a.staff_number', 'like', $like);
                if ($hasUsername) {
                    $w->orWhere('u.username', 'like', $like);
                }
                // الإيميل: تطابق كامل بس، ولو صاحبه مقفل البحث بالإيميل مبيظهرش بيه.
                if (str_contains($tok, '@')) {
                    $w->orWhere(function ($e) use ($tok, $emailGate) {
                        $e->where('u.email', $tok);
                        if ($emailGate) {
                            $e->where(fn ($g) => $g->whereNull('ns.email_searchable')->orWhere('ns.email_searchable', 1));
                        }
                    });
                }
            });
        }

        if ($kind === 'student') {
            $rows->whereNotNull('s.id')->whereNull('a.id');
        } elseif ($kind === 'doctor' || $kind === 'ta') {
            $rows->whereNotNull('a.id');
            $taList = "'" . implode("','", self::TA_RANKS) . "'";
            if ($kind === 'ta') {
                $rows->whereRaw("LOWER(COALESCE(r.name_en,'')) IN ($taList)");
            } else {
                $rows->whereRaw("LOWER(COALESCE(r.name_en,'')) NOT IN ($taList)");
            }
        }
        if ($facultyId > 0) {
            $rows->whereRaw('COALESCE(s.faculty_id, a.faculty_id) = ?', [$facultyId]);
        }
        if ($departmentId > 0) {
            $rows->whereRaw('COALESCE(s.department_id, a.department_id) = ?', [$departmentId]);
        }
        if ($year > 0) {
            $rows->where('s.academic_year', $year);
        }

        $limit = max(1, min(30, (int) ($f['limit'] ?? 15)));
        $rows = $rows->selectRaw('u.id, u.full_name, u.email, ' . ($hasUsername ? 'u.username' : 'NULL') . ' AS username, s.student_number, a.staff_number, s.academic_year, '
            . '(a.id IS NOT NULL) AS is_staff, r.name_ar AS rank_ar, r.name_en AS rank_en, '
            . 'fa.id AS faculty_id, fa.name_ar AS faculty_ar, fa.name_en AS faculty_en, de.id AS department_id, de.name_ar AS department_ar, de.name_en AS department_en')
            ->orderBy('u.full_name')->limit($limit)->get();

        return $rows->map(function ($r) use ($already) {
            $isStaff = (bool) $r->is_staff;
            $isTa = $isStaff && in_array(mb_strtolower((string) $r->rank_en), self::TA_RANKS, true);
            return [
                'user_id'   => (int) $r->id,
                'full_name' => $r->full_name,
                'username'  => $r->username,
                'email'     => $this->maskEmail((string) $r->email),
                'code'      => $isStaff ? $r->staff_number : $r->student_number,
                'kind'      => $isStaff ? ($isTa ? 'ta' : 'doctor') : 'student',
                'academic_year' => $r->academic_year !== null ? (int) $r->academic_year : null,
                'rank'      => $isStaff ? ['ar' => $r->rank_ar, 'en' => $r->rank_en] : null,
                'faculty'   => $r->faculty_id ? ['id' => (int) $r->faculty_id, 'ar' => $r->faculty_ar, 'en' => $r->faculty_en] : null,
                'department' => $r->department_id ? ['id' => (int) $r->department_id, 'ar' => $r->department_ar, 'en' => $r->department_en] : null,
                'allowed_roles' => $isStaff ? self::ROLES_FOR_STAFF : self::ROLES_FOR_STUDENT,
                'default_role'  => $isStaff ? ($isTa ? 'teaching_assistant' : 'supervisor') : 'student_member',
                'already_on_project' => in_array((int) $r->id, $already, true),
            ];
        })->all();
    }

    private function maskEmail(string $email): string
    {
        $parts = explode('@', $email, 2);
        if (count($parts) !== 2 || $parts[0] === '') {
            return '';
        }
        return mb_substr($parts[0], 0, 2) . '***@' . $parts[1];
    }
}
