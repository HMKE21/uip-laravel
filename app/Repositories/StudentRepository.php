<?php

namespace App\Repositories;

use App\Models\Student;
use App\Support\StudentFilters;
use Illuminate\Support\Facades\DB;

/**
 * منقولة من app/Repositories/StudentRepository.php القديمة. القديمة فيها
 * كمان distinctScopeValues()/fullHierarchyForUser() (لبند Supervisors
 * لاحقًا) — مش منقولة هنا عمدًا، هتتضاف لما بنده ييجي. bulkAssignGroup()
 * انضافت مع بند 16 (Groups).
 */
class StudentRepository
{
    public function find($id): ?Student
    {
        return Student::find($id);
    }

    public function findByUserId($userId): ?Student
    {
        return Student::where('user_id', $userId)->first();
    }

    /** نفس findByUserId()، لكن بتعمل self-heal لحساب اتسجل قبل ما التسجيل يبقى بيعمل provision لصف students تلقائي. */
    public function getOrCreate($userId): Student
    {
        $student = $this->findByUserId($userId);
        if ($student) {
            return $student;
        }
        return Student::create(['user_id' => $userId]);
    }

    /**
     * بروفايل طالب واحد كامل — أعمدة الحساب (اسم/إيميل/تليفون/أفاتار) +
     * أسماء الكلية/القسم/البرنامج المتحلة — لصفحة show()/update().
     */
    public function withProfileDetails($id): ?array
    {
        $row = DB::table('students as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('universities as uni', 'uni.id', '=', 's.university_id')
            ->leftJoin('faculties as f', 'f.id', '=', 's.faculty_id')
            ->leftJoin('departments as d', 'd.id', '=', 's.department_id')
            ->select(
                's.*',
                'u.full_name', 'u.name_ar', 'u.name_en', 'u.email', 'u.phone', 'u.avatar_path', 'u.status as account_status',
                'uni.official_name_en as university_name_en', 'uni.official_name_ar as university_name_ar',
                'f.name_en as faculty_name_en', 'f.name_ar as faculty_name_ar',
                'd.name_en as department_name_en', 'd.name_ar as department_name_ar'
            )
            ->where('s.id', $id)
            ->first();

        return $row ? (array) $row : null;
    }

    /**
     * التسلسل الهرمي المؤسسي الكامل لطالب واحد (بحساب لوجينه، مش صف
     * students.id) — جامعة/كلية/قسم + مجموعته، لصفحة Contacts
     * (بند 25). نفس أعمدة withProfileDetails() تقريبًا بس مفتاحة بـ
     * user_id ومعاها group_id/group_name صراحة عشان الفرونت يقرر يعرض
     * كارت "My Group Members" ولا لأ.
     */
    public function fullHierarchyForUser($userId): ?array
    {
        $row = DB::table('students as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('universities as uni', 'uni.id', '=', 's.university_id')
            ->leftJoin('faculties as f', 'f.id', '=', 's.faculty_id')
            ->leftJoin('departments as d', 'd.id', '=', 's.department_id')
            ->leftJoin('student_groups as g', 'g.id', '=', 's.group_id')
            ->select(
                's.*',
                'u.full_name', 'u.name_ar', 'u.name_en', 'u.email', 'u.phone', 'u.avatar_path', 'u.status as account_status',
                'uni.official_name_en as university_name_en', 'uni.official_name_ar as university_name_ar',
                'f.name_en as faculty_name_en', 'f.name_ar as faculty_name_ar',
                'd.name_en as department_name_en', 'd.name_ar as department_name_ar',
                'g.name as group_name'
            )
            ->where('s.user_id', $userId)
            ->first();

        return $row ? (array) $row : null;
    }

    /**
     * كل طلاب جامعة، مع حساباتهم + اسم المجموعة + عدد مشاريع لايف —
     * الشكل اللي index() (سكوب جامعة) محتاجه.
     * @return array<int,array<string,mixed>>
     */
    public function forUniversityWithStats($universityId): array
    {
        return $this->withStatsQuery()->where('s.university_id', $universityId)->get()->map(fn ($r) => (array) $r)->all();
    }

    /** نفس forUniversityWithStats()، بس محكومة بكلية واحدة — لـ index() (سكوب كلية). */
    public function forFacultyWithStats($facultyId): array
    {
        return $this->withStatsQuery()->where('s.faculty_id', $facultyId)->get()->map(fn ($r) => (array) $r)->all();
    }

    /**
     * فلاتر الروستر الكاملة (راجع App\Support\StudentFilters). $withStatus=false بيشيل فلتر الحالة — لعدّادات التابات
     * (الكل/نشط/غير نشط/موقوف) اللي لازم تفضل بنفس البحث والفلاتر التانية.
     * بيقبل المفاتيح الجديدة (قوائم) والقديمة المفردة (faculty_id / group_id / department / status).
     */
    private function filteredBase(string $scope, $scopeId, array $f, bool $withStatus)
    {
        $col = $scope === 'faculty' ? 's.faculty_id' : 's.university_id';
        $base = DB::table('students as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->whereNull('u.deleted_at')
            ->where($col, $scopeId);

        return $this->applyFilters($base, $scope, $f, $withStatus);
    }

    /**
     * يطبّق فلاتر الطلاب (App\Support\StudentFilters) على أي استعلام فيه الـ aliases `s` (students) و`u` (users).
     * public عشان شاشات تانية (زي كروت الهوية) تستخدم نفس الفلاتر بالظبط بدل ما تعمل نسختها القديمة.
     * $scope: 'faculty' بيخلّي فلتر الكلية يتجاهَل (حساب الكلية متثبّت على كليته).
     */
    public function applyFilters($base, string $scope, array $f, bool $withStatus = true)
    {
        $exclude = StudentFilters::ints($f['exclude_ids'] ?? null);
        if ($exclude) {
            $base->whereNotIn('s.id', $exclude);
        }

        $search = trim((string) ($f['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . addcslashes($search, '\\%_') . '%';
            $base->where(function ($w) use ($like) {
                $w->where('u.full_name', 'like', $like)
                    ->orWhere('u.name_ar', 'like', $like)
                    ->orWhere('u.name_en', 'like', $like)
                    ->orWhere('s.student_number', 'like', $like)
                    ->orWhere('u.phone', 'like', $like)
                    ->orWhere('u.email', 'like', $like)
                    // رقم كارت الهوية (أي كارت للطالب) — عشان شاشة كروت الهوية تدوّر برقم الكارت بنفس فلتر البحث.
                    ->orWhereExists(fn ($q) => $q->select(DB::raw(1))->from('student_id_cards as scs')
                        ->whereColumn('scs.student_id', 's.id')->where('scs.serial', 'like', $like));
            });
        }

        // الكلية: حساب الكلية متثبّت على كليته أصلًا، فالفلتر ده للجامعة بس.
        if ($scope !== 'faculty') {
            if (isset($f['faculty']) && $f['faculty'] !== '' && $f['faculty'] !== null) {
                $base->where('s.faculty', (string) $f['faculty']);
            }
            $facultyIds = StudentFilters::ints($f['faculty_ids'] ?? $f['faculty_id'] ?? null);
            if ($facultyIds) {
                $base->whereIn('s.faculty_id', $facultyIds);
            }
        }

        // القسم: id (أو أكتر) أو اسم العرض القديم.
        $deptIds = StudentFilters::ints($f['department_ids'] ?? $f['department_id'] ?? null);
        $deptName = null;
        if (isset($f['department']) && $f['department'] !== '' && $f['department'] !== null) {
            if (is_numeric($f['department'])) {
                $deptIds[] = (int) $f['department'];
            } else {
                $deptName = (string) $f['department'];
            }
        }
        if ($deptIds) {
            $base->whereIn('s.department_id', array_values(array_unique($deptIds)));
        }
        if ($deptName !== null) {
            $base->where('s.department', $deptName);
        }

        $this->whereTokens($base, 's.group_id', $f['group_ids'] ?? $f['group_id'] ?? null);
        $this->whereTokens($base, 's.academic_year', $f['academic_years'] ?? $f['academic_year'] ?? null);
        $this->whereTokens($base, 's.current_semester', $f['semesters'] ?? $f['current_semester'] ?? null);

        if ($withStatus) {
            $statuses = StudentFilters::only($f['statuses'] ?? $f['status'] ?? null, StudentFilters::STATUSES);
            if ($statuses) {
                $base->whereIn('u.status', $statuses);
            }
        }

        // حالة الدعوة (محسوبة: pending وانتهت = expired).
        $inv = StudentFilters::only($f['invitation'] ?? null, StudentFilters::INVITATIONS);
        if ($inv) {
            $now = now();
            $base->where(function ($w) use ($inv, $now) {
                if (in_array('pending', $inv, true)) {
                    $w->orWhere(fn ($x) => $x->where('s.invitation_status', 'pending')->where(fn ($y) => $y->whereNull('s.expires_at')->orWhere('s.expires_at', '>=', $now)));
                }
                if (in_array('expired', $inv, true)) {
                    $w->orWhere(fn ($x) => $x->where('s.invitation_status', 'pending')->whereNotNull('s.expires_at')->where('s.expires_at', '<', $now));
                }
                if (in_array('accepted', $inv, true)) {
                    $w->orWhere('s.invitation_status', 'accepted');
                }
                if (in_array('none', $inv, true)) {
                    $w->orWhereNull('s.invitation_status');
                }
            });
        }

        $gender = StudentFilters::only($f['gender'] ?? null, ['male', 'female']);
        if ($gender) {
            $base->whereExists(fn ($q) => $q->select(DB::raw(1))->from('student_personal_data as pdg')
                ->whereColumn('pdg.student_id', 's.id')->whereIn('pdg.gender', $gender));
        }

        if (($f['has_photo'] ?? null) === 'yes') {
            $base->whereNotNull('u.avatar_path')->where('u.avatar_path', '<>', '');
        } elseif (($f['has_photo'] ?? null) === 'no') {
            $base->where(fn ($w) => $w->whereNull('u.avatar_path')->orWhere('u.avatar_path', ''));
        }

        // «ناقصه بياناته»: الطالب اللي ناقصه أي واحدة من المحدد.
        $missing = StudentFilters::only($f['missing'] ?? null, StudentFilters::MISSING);
        if ($missing) {
            $base->where(function ($w) use ($missing) {
                foreach ($missing as $m) {
                    switch ($m) {
                        case 'student_number':
                            $w->orWhereNull('s.student_number')->orWhere('s.student_number', '');
                            break;
                        case 'academic_year':
                            $w->orWhereNull('s.academic_year');
                            break;
                        case 'group':
                            $w->orWhereNull('s.group_id');
                            break;
                        case 'department':
                            $w->orWhereNull('s.department_id');
                            break;
                        case 'photo':
                            $w->orWhereNull('u.avatar_path')->orWhere('u.avatar_path', '');
                            break;
                        case 'phone':
                            $w->orWhereNull('u.phone')->orWhere('u.phone', '');
                            break;
                        case 'national_id':
                            $w->orWhereNotExists(fn ($q) => $q->select(DB::raw(1))->from('student_personal_data as pdn')
                                ->whereColumn('pdn.student_id', 's.id')->whereNotNull('pdn.national_id')->where('pdn.national_id', '<>', ''));
                            break;
                    }
                }
            });
        }

        // كارنيه الطالب (آخر كارت مش ملغي) — نفس تعريف شاشة كروت الهوية.
        $card = $f['id_card'] ?? null;
        if ($card) {
            $latest = "(select max(c2.id) from student_id_cards c2 where c2.student_id = s.id and c2.status <> 'void')";
            if ($card === 'none') {
                $base->whereRaw("not exists (select 1 from student_id_cards c where c.id = {$latest})");
            } elseif ($card === 'needs_renewal' && !empty($f['study_year_label'])) {
                $base->whereRaw("not exists (select 1 from student_id_cards c where c.id = {$latest} and c.study_year_label = ?)", [(string) $f['study_year_label']]);
            } elseif ($card === 'missing_year') {
                $base->whereNull('s.academic_year');
            } elseif (in_array($card, ['awaiting_payment', 'ready', 'printed'], true)) {
                $base->whereRaw("exists (select 1 from student_id_cards c where c.id = {$latest} and c.status = ?)", [$card]);
            }
        }

        if (!empty($f['created_from'])) {
            $base->whereDate('s.created_at', '>=', $f['created_from']);
        }
        if (!empty($f['created_to'])) {
            $base->whereDate('s.created_at', '<=', $f['created_to']);
        }
        if (isset($f['gpa_min']) && $f['gpa_min'] !== null && $f['gpa_min'] !== '') {
            $base->where('s.gpa', '>=', (float) $f['gpa_min']);
        }
        if (isset($f['gpa_max']) && $f['gpa_max'] !== null && $f['gpa_max'] !== '') {
            $base->where('s.gpa', '<=', (float) $f['gpa_max']);
        }

        return $base;
    }

    /** whereIn على أرقام + «none» = IS NULL (أو الاتنين مع بعض). */
    private function whereTokens($q, string $column, $value): void
    {
        $tokens = StudentFilters::tokens($value);
        if (!$tokens) {
            return;
        }
        $none = in_array('none', $tokens, true);
        $ints = array_values(array_unique(array_map('intval', array_filter($tokens, 'ctype_digit'))));
        if (!$none && !$ints) {
            return;
        }
        $q->where(function ($w) use ($column, $ints, $none) {
            if ($ints) {
                $w->whereIn($column, $ints);
            }
            if ($none) {
                $w->orWhereNull($column);
            }
        });
    }

    /**
     * IDs الطلاب المطابقين للفلاتر (بعد استبعاد exclude) — «تحديد كل المطابقين» والعمليات الجماعية.
     * @return array{ids:int[], total:int, capped:bool}
     */
    public function idsMatching(string $scope, $scopeId, array $f, array $excludeIds = [], int $limit = 10000): array
    {
        $q = $this->filteredBase($scope, $scopeId, $f, true);
        if ($excludeIds) {
            $q->whereNotIn('s.id', array_values(array_unique(array_map('intval', $excludeIds))));
        }
        $total = (int) (clone $q)->count();
        $ids = (clone $q)->orderBy('s.id')->limit($limit)->pluck('s.id')->map(fn ($v) => (int) $v)->all();

        return ['ids' => $ids, 'total' => $total, 'capped' => $total > $limit];
    }

    /**
     * خيارات الفلاتر مع عدد الطلاب لكل اختيار (على نطاق الحساب كله، من غير فلاتر): كليات، أقسام، مجموعات، فِرَق، فصول،
     * حالات، وعدّادات «الناقص». بتغذّي لوحة الفلاتر عشان كل اختيار يبان جنبه عدده.
     * @return array<string,mixed>
     */
    public function facets(string $scope, $scopeId): array
    {
        $base = fn () => $this->filteredBase($scope, $scopeId, [], true);

        $agg = $base()->selectRaw(
            "count(*) as total, sum(s.group_id is null) as no_group, sum(s.academic_year is null) as no_year, sum(s.department_id is null) as no_dept, "
            . "sum(u.avatar_path is null or u.avatar_path = '') as no_photo, sum(s.student_number is null or s.student_number = '') as no_number, "
            . "sum(u.phone is null or u.phone = '') as no_phone"
        )->first();

        $count = fn (string $col) => $base()->selectRaw("{$col} as v, count(*) as n")->groupBy($col)->get()
            ->mapWithKeys(fn ($r) => [($r->v === null ? 'none' : (string) $r->v) => (int) $r->n])->all();

        $byStatus = $base()->selectRaw('u.status as v, count(*) as n')->groupBy('u.status')->get()
            ->mapWithKeys(fn ($r) => [(string) $r->v => (int) $r->n])->all();

        // أسماء الكليات والأقسام (كلهم، حتى اللي مفيهمش طلاب) — للفلاتر وللتعديل الجماعي (نقل لكلية/قسم).
        $facQ = DB::table('faculties')->select('id', 'name_ar', 'name_en');
        $scope === 'faculty' ? $facQ->where('id', $scopeId) : $facQ->where('university_id', $scopeId);
        $facRows = $facQ->orderBy('name_en')->get();
        $facIds = $facRows->pluck('id')->all();
        $depRows = $facIds
            ? DB::table('departments')->whereIn('faculty_id', $facIds)->orderBy('name_en')->get(['id', 'faculty_id', 'name_ar', 'name_en'])
            : collect();
        $options = [
            'faculties'   => $facRows->map(fn ($r) => ['id' => (int) $r->id, 'name_ar' => $r->name_ar, 'name_en' => $r->name_en])->all(),
            'departments' => $depRows->map(fn ($r) => ['id' => (int) $r->id, 'faculty_id' => (int) $r->faculty_id, 'name_ar' => $r->name_ar, 'name_en' => $r->name_en])->all(),
        ];

        return [
            'total'     => (int) ($agg->total ?? 0),
            'missing'   => [
                'group' => (int) ($agg->no_group ?? 0), 'academic_year' => (int) ($agg->no_year ?? 0), 'department' => (int) ($agg->no_dept ?? 0),
                'photo' => (int) ($agg->no_photo ?? 0), 'student_number' => (int) ($agg->no_number ?? 0), 'phone' => (int) ($agg->no_phone ?? 0),
            ],
            'years'     => $count('s.academic_year'),
            'semesters' => $count('s.current_semester'),
            'faculties' => $count('s.faculty_id'),
            'departments' => $count('s.department_id'),
            'groups'    => $count('s.group_id'),
            'statuses'  => $byStatus,
            'options'   => $options,
        ];
    }

    /**
     * IDs الطلاب (اللي اتفحصت ملكيتهم) — نفس نطاق الحساب. بيرجّع بس اللي فعلًا تابع للنطاق.
     * @param  int[]  $ids
     * @return int[]
     */
    public function ownedIds(string $scope, $scopeId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }
        $col = $scope === 'faculty' ? 's.faculty_id' : 's.university_id';
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::table('students as s')->where($col, $scopeId)->whereIn('s.id', $chunk)->pluck('s.id') as $id) {
                $out[] = (int) $id;
            }
        }

        return $out;
    }

    /**
     * استعلام التصدير: نفس فلاتر الروستر بالظبط (بحث/كلية/مجموعة/قسم/حالة) + اختياريًا IDs محددة (المختارين بس)،
     * مع join على البيانات الشخصية وكليّة/قسم/مجموعة الطالب. بيرجع Query Builder والخدمة هي اللي بتحدد الأعمدة وبتقرأ بـ chunk.
     *
     * @param  'university'|'faculty'  $scope
     * @param  int[]|null  $ids  لو موجودة بنقيّد على الـ students.id دي بس (الفلاتر لسه شغالة فوقها، فمفيش تخطّي للنطاق)
     */
    public function exportBase(string $scope, $scopeId, array $f, ?array $ids = null)
    {
        $q = $this->filteredBase($scope, $scopeId, $f, true)
            ->whereNull('u.deleted_at')
            ->leftJoin('student_groups as g', 'g.id', '=', 's.group_id')
            ->leftJoin('faculties as fc', 'fc.id', '=', 's.faculty_id')
            ->leftJoin('departments as dp', 'dp.id', '=', 's.department_id')
            ->leftJoin('student_personal_data as p', 'p.student_id', '=', 's.id');
        if ($ids !== null) {
            $q->whereIn('s.id', array_values(array_unique(array_map('intval', $ids))));
        }

        return $q;
    }

    /** @return array{total:int, active:int, inactive:int, suspended:int} عدّادات حالة الحساب بنفس البحث والفلاتر (من غير فلتر الحالة). */
    public function statusCounts(string $scope, $scopeId, array $f): array
    {
        $rows = $this->filteredBase($scope, $scopeId, $f, false)
            ->selectRaw('u.status as st, COUNT(*) as n')->groupBy('u.status')->get();
        $out = ['total' => 0, 'active' => 0, 'inactive' => 0, 'suspended' => 0];
        foreach ($rows as $r) {
            $out['total'] += (int) $r->n;
            if (isset($out[$r->st])) {
                $out[$r->st] = (int) $r->n;
            }
        }
        return $out;
    }

    /**
     * One PAGE of the roster, filtered + sorted + counted in SQL (index() used to load every student of the university with
     * their project counts, then search / filter / sort / slice them in PHP on every request — a 20k-student university paid
     * for 20k rows each time somebody opened the list).
     *
     * @param  'university'|'faculty'  $scope
     * @param  array{search?:string,faculty?:mixed,group_id?:mixed,department?:mixed,status?:mixed,sort?:string,order?:string}  $f
     * @return array{rows: array<int,array<string,mixed>>, total: int}
     */
    public function paginateWithStats(string $scope, $scopeId, array $f, int $page, int $perPage): array
    {
        $base = $this->filteredBase($scope, $scopeId, $f, true);

        $total = (int) (clone $base)->count();

        $sorts = [
            'full_name' => 'u.full_name', 'email' => 'u.email', 'student_number' => 's.student_number',
            'academic_year' => 's.academic_year', 'created_at' => 's.created_at', 'projects_count' => 'projects_count',
            'gpa' => 's.gpa', 'current_semester' => 's.current_semester', 'faculty' => 's.faculty', 'department' => 's.department', 'status' => 'u.status',
        ];
        $sortCol = $sorts[(string) ($f['sort'] ?? 'full_name')] ?? 'u.full_name';
        $dir = strtolower((string) ($f['order'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';

        $rows = (clone $base)
            ->leftJoin('student_groups as g', 'g.id', '=', 's.group_id')
            ->select('s.*', 'u.full_name', 'u.name_ar', 'u.name_en', 'u.email', 'u.phone', 'u.avatar_path', 'u.status as account_status', 'g.name as group_name')
            ->selectSub(function ($q) {
                $q->selectRaw('COUNT(*)')->from('projects as p')->whereColumn('p.owner_id', 's.user_id');
            }, 'projects_count')
            ->selectSub(function ($q) {
                $q->selectRaw('COUNT(*)')->from('projects as p')->whereColumn('p.owner_id', 's.user_id')->where('p.status', 'published');
            }, 'published_count')
            ->orderBy($sortCol, $dir)
            ->orderBy('s.id') // stable order: the same student can never appear on two pages
            ->limit($perPage)
            ->offset(max(0, $page - 1) * $perPage)
            ->get()
            ->map(fn ($r) => (array) $r)
            ->all();

        return ['rows' => $rows, 'total' => $total];
    }

    private function withStatsQuery()
    {
        return DB::table('students as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('student_groups as g', 'g.id', '=', 's.group_id')
            ->select('s.*', 'u.full_name', 'u.name_ar', 'u.name_en', 'u.email', 'u.status as account_status', 'g.name as group_name')
            ->selectSub(function ($q) {
                $q->selectRaw('COUNT(*)')->from('projects as p')->whereColumn('p.owner_id', 's.user_id');
            }, 'projects_count')
            ->selectSub(function ($q) {
                $q->selectRaw('COUNT(*)')->from('projects as p')->whereColumn('p.owner_id', 's.user_id')->where('p.status', 'published');
            }, 'published_count')
            ->orderBy('u.full_name');
    }

    /**
     * Lookup محكوم بالملكية — كل تعديل (update/delete/resend/activate/
     * deactivate) لازم يعدي من هنا. $facultyId اختياري: بورتال الكلية
     * (migration 106) بيمررها عشان حساب كلية يقدر بس يتصرف في طلاب كليته.
     */
    public function findOwned($id, $universityId, $facultyId = null): ?Student
    {
        $student = Student::find($id);
        if (!$student || (int) $student->university_id !== (int) $universityId) {
            return null;
        }
        if ($facultyId !== null && (int) $student->faculty_id !== (int) $facultyId) {
            return null;
        }
        return $student;
    }

    public function findByStudentNumber($universityId, string $studentNumber): ?Student
    {
        return Student::where('university_id', $universityId)->where('student_number', $studentNumber)->first();
    }

    /**
     * بند 14 — Graduation: قائمة خفيفة (Model instances، من غير join
     * إحصائيات) لكل طلاب جامعة/كلية — GraduationService::
     * listForUniversity() بتلف عليها وتحسب أهلية كل طالب واحد واحد
     * (checkEligibility() اللي أصلًا بتعمل query تانية بتفاصيل كاملة)،
     * فمفيش داعي لنفس الـ join الثقيل بتاع forUniversityWithStats() هنا.
     * @return \Illuminate\Support\Collection<int,Student>
     */
    public function forUniversity($universityId)
    {
        return Student::where('university_id', $universityId)->get();
    }

    /** نفس forUniversity()، بس محكومة بكلية واحدة — لبورتال الكلية. */
    public function forFaculty($facultyId)
    {
        return Student::where('faculty_id', $facultyId)->get();
    }

    /**
     * Exam System (Round 2 targeting-picker follow-up): typeahead search
     * لطالب بعينه، محكومة بجامعة الكولر — نفس نمط UniversityRepository::
     * searchAll() (LIKE + LIMIT، من غير الـ join الثقيل بتاع
     * withStatsQuery()). بترجع اسم الكلية/القسم كنص (الأعمدة النصية
     * القديمة faculty/department على students نفسها — راجع Student
     * model docblock) عشان الواجهة تقدر تعرضهم من غير استعلام تاني.
     * بترشح على الحسابات active بس، زي ExamTargetRepository بالظبط.
     * @return array<int,array<string,mixed>>
     */
    public function searchForTargeting($universityId, string $q, int $limit = 20): array
    {
        $needle = '%' . $q . '%';

        return DB::table('students as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('student_groups as g', 'g.id', '=', 's.group_id')
            ->select(
                's.id', 's.student_number', 's.faculty', 's.faculty_id',
                's.department', 's.department_id',
                's.academic_year', 's.group_id', 'g.name as group_name',
                'u.full_name', 'u.name_ar', 'u.name_en', 'u.email'
            )
            ->where('s.university_id', $universityId)
            ->where('u.status', 'active')
            ->where(function ($w) use ($needle) {
                $w->where('u.full_name', 'like', $needle)
                    ->orWhere('u.name_ar', 'like', $needle)
                    ->orWhere('u.name_en', 'like', $needle)
                    ->orWhere('u.email', 'like', $needle)
                    ->orWhere('s.student_number', 'like', $needle);
            })
            ->orderBy('u.full_name')
            ->limit(max(1, min(50, $limit)))
            ->get()
            ->map(fn ($r) => (array) $r)
            ->all();
    }

    /**
     * بند 16 — Groups: نقل مجموعة طلاب (اتفحصت ملكيتهم أصلًا) لمجموعة، أو
     * تصفير المجموعة لو $groupId = null. منقولة من القديمة حرف بحرف
     * (Core\Database -> DB facade).
     */
    public function bulkAssignGroup(array $studentIds, $universityId, $groupId): int
    {
        $studentIds = array_values(array_filter(array_map('intval', $studentIds)));
        if (!$studentIds) {
            return 0;
        }

        return DB::table('students')
            ->whereIn('id', $studentIds)
            ->where('university_id', $universityId)
            ->update(['group_id' => $groupId]);
    }
}
