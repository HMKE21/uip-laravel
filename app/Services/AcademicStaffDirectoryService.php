<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * صفحة أعضاء هيئة التدريس الغنية (الجامعة + الكلية): قائمة بإحصائيات وفلاتر وصور، ملف كامل لكل دكتور/معيد،
 * ربطه بالمواد (course_staff)، تعديل بياناته الشخصية والوظيفية، وصورته.
 *
 * كل ميثود بتاخد $universityId (+ $facultyId لو الكولر حساب كلية) من الكنترولر — أبدًا من العميل —
 * وكل lookup مقيّد بالجامعة/الكلية بالظبط زي AcademicStaffRepository::findOwnedByUniversity().
 */
class AcademicStaffDirectoryService
{
    private const EMPLOYMENT = ['full_time', 'part_time', 'visiting'];

    public function __construct(
        private AuditLogService $auditLog,
        private FileUploadService $uploads,
        private StaffPersonalDataService $personal
    ) {
    }

    // -- القايمة -------------------------------------------------------------

    /**
     * @param array{search?:string,faculty_id?:mixed,department_id?:mixed,rank_id?:mixed,status?:string,sort?:string,order?:string} $f
     * @return array{rows: array<int,array<string,mixed>>, total:int, counts: array<string,int>}
     */
    public function listing(int $universityId, ?int $facultyId, array $f, int $page, int $perPage): array
    {
        $base = DB::table('academic_staff as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.university_id', $universityId);
        if ($facultyId) {
            $base->where('s.faculty_id', $facultyId);
        } elseif (!empty($f['faculty_id'])) {
            $base->where('s.faculty_id', (int) $f['faculty_id']);
        }
        if (!empty($f['department_id'])) {
            $base->where('s.department_id', (int) $f['department_id']);
        }
        if (!empty($f['rank_id'])) {
            $base->where('s.academic_rank_id', (int) $f['rank_id']);
        }
        $search = trim((string) ($f['search'] ?? ''));
        if ($search !== '') {
            \App\Support\SearchLike::apply($base, ['u.full_name', 'u.name_ar', 'u.name_en', 'u.email', 's.staff_number', 's.specialization'], $search);
        }

        // عدّادات التابات (بنفس الفلاتر ما عدا الحالة).
        $countRow = (clone $base)->selectRaw(
            "COUNT(*) AS total,
             SUM(CASE WHEN s.status = 'active' THEN 1 ELSE 0 END) AS active,
             SUM(CASE WHEN s.status = 'inactive' THEN 1 ELSE 0 END) AS inactive,
             SUM(CASE WHEN s.invitation_status = 'pending' THEN 1 ELSE 0 END) AS invite_pending"
        )->first();
        $counts = [
            'total'          => (int) ($countRow->total ?? 0),
            'active'         => (int) ($countRow->active ?? 0),
            'inactive'       => (int) ($countRow->inactive ?? 0),
            'invite_pending' => (int) ($countRow->invite_pending ?? 0),
        ];

        $status = (string) ($f['status'] ?? '');
        if ($status === 'active' || $status === 'inactive') {
            $base->where('s.status', $status);
        } elseif ($status === 'invite_pending') {
            $base->where('s.invitation_status', 'pending');
        }
        $total = (int) (clone $base)->count();

        $sorts = [
            'full_name' => 'u.full_name', 'created_at' => 's.created_at', 'staff_number' => 's.staff_number',
            'courses_count' => 'courses_count', 'students_count' => 'students_count', 'exams_count' => 'exams_count',
        ];
        $sortCol = $sorts[(string) ($f['sort'] ?? 'full_name')] ?? 'u.full_name';
        $dir = strtolower((string) ($f['order'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';

        $rows = (clone $base)
            ->leftJoin('academic_ranks as r', 'r.id', '=', 's.academic_rank_id')
            ->leftJoin('faculties as fa', 'fa.id', '=', 's.faculty_id')
            ->leftJoin('departments as d', 'd.id', '=', 's.department_id')
            ->select(
                's.id', 's.user_id', 's.university_id', 's.faculty_id', 's.department_id', 's.academic_rank_id', 's.staff_number', 's.bio',
                's.status', 's.invitation_status', 's.invited_at', 's.accepted_at', 's.expires_at', 's.created_at', 's.updated_at',
                's.specialization', 's.office_location', 's.office_hours', 's.employment_type',
                'u.full_name', 'u.name_ar', 'u.name_en', 'u.email', 'u.phone', 'u.avatar_path', 'u.last_login_at',
                'r.name_en as rank_name_en', 'r.name_ar as rank_name_ar', 'r.category as rank_category',
                'fa.name_en as faculty_name_en', 'fa.name_ar as faculty_name_ar',
                'd.name_en as department_name_en', 'd.name_ar as department_name_ar'
            )
            ->selectSub(fn ($q) => $q->selectRaw('COUNT(*)')->from('course_staff as cs')->whereColumn('cs.academic_staff_id', 's.id'), 'courses_count')
            ->selectSub(
                fn ($q) => $q->selectRaw('COUNT(DISTINCT ce.student_id)')->from('course_enrollments as ce')
                    ->join('course_staff as cs2', 'cs2.course_id', '=', 'ce.course_id')->whereColumn('cs2.academic_staff_id', 's.id'),
                'students_count'
            )
            ->selectSub(fn ($q) => $q->selectRaw('COUNT(*)')->from('exams as ex')->whereColumn('ex.created_by_academic_staff_id', 's.id'), 'exams_count')
            ->orderBy($sortCol, $dir)->orderBy('s.id')
            ->limit($perPage)->offset(max(0, $page - 1) * $perPage)
            ->get()->map(fn ($r) => (array) $r)->all();

        // أسماء المواد (أول 3 لكل عضو) — كويري واحدة للصفحة كلها.
        $ids = array_map(fn ($r) => (int) $r['id'], $rows);
        $byStaff = [];
        if ($ids) {
            $cs = DB::table('course_staff as cs')->join('courses as c', 'c.id', '=', 'cs.course_id')
                ->whereIn('cs.academic_staff_id', $ids)->orderBy('c.code')
                ->get(['cs.academic_staff_id', 'c.id', 'c.code', 'c.name_ar', 'c.name_en']);
            foreach ($cs as $c) {
                $byStaff[(int) $c->academic_staff_id][] = ['id' => (int) $c->id, 'code' => $c->code, 'name_ar' => $c->name_ar, 'name_en' => $c->name_en];
            }
        }
        foreach ($rows as &$row) {
            $row['effective_invitation_status'] = AcademicStaffManagementService::effectiveInvitationStatus($row);
            $row['courses_count'] = (int) $row['courses_count'];
            $row['students_count'] = (int) $row['students_count'];
            $row['exams_count'] = (int) $row['exams_count'];
            $row['courses_preview'] = array_slice($byStaff[(int) $row['id']] ?? [], 0, 3);
        }
        unset($row);

        return ['rows' => $rows, 'total' => $total, 'counts' => $counts];
    }

    // -- الملف الكامل ----------------------------------------------------------

    /** @return array<string,mixed>|null */
    public function profile(int $id, int $universityId, ?int $facultyId): ?array
    {
        $row = $this->ownedQuery($id, $universityId, $facultyId)
            ->leftJoin('academic_ranks as r', 'r.id', '=', 's.academic_rank_id')
            ->leftJoin('faculties as fa', 'fa.id', '=', 's.faculty_id')
            ->leftJoin('departments as d', 'd.id', '=', 's.department_id')
            ->select(
                's.id', 's.user_id', 's.faculty_id', 's.department_id', 's.academic_rank_id', 's.staff_number', 's.bio', 's.status',
                's.invitation_status', 's.invited_at', 's.accepted_at', 's.expires_at', 's.created_at',
                's.specialization', 's.office_location', 's.office_hours', 's.employment_type',
                'u.full_name', 'u.name_ar', 'u.name_en', 'u.email', 'u.phone', 'u.avatar_path', 'u.last_login_at',
                'r.name_en as rank_name_en', 'r.name_ar as rank_name_ar',
                'fa.name_en as faculty_name_en', 'fa.name_ar as faculty_name_ar',
                'd.name_en as department_name_en', 'd.name_ar as department_name_ar'
            )->first();
        if (!$row) {
            return null;
        }
        $p = (array) $row;
        $p['effective_invitation_status'] = AcademicStaffManagementService::effectiveInvitationStatus($p);
        // البيانات الشخصية والوظيفية والعلمية (الرقم القومي، الميلاد، المؤهل، التعيين...) + نسبة اكتمال الملف.
        $p['personal'] = $this->personal->get($id, $p['phone'] ?? null);

        $courses = $this->courses($id);
        $p['courses'] = $courses;
        $p['stats'] = [
            'courses'  => count($courses),
            'students' => (int) DB::table('course_enrollments as ce')->join('course_staff as cs', 'cs.course_id', '=', 'ce.course_id')
                ->where('cs.academic_staff_id', $id)->distinct()->count('ce.student_id'),
            'exams'    => (int) DB::table('exams')->where('created_by_academic_staff_id', $id)->count(),
        ];
        $p['recent_exams'] = DB::table('exams')->where('created_by_academic_staff_id', $id)->orderByDesc('id')->limit(5)
            ->get(['id', 'title', 'created_at'])->map(fn ($e) => (array) $e)->all();

        // تاريخ المناصب (عميد/رئيس قسم/...): اسم الرتبة + اسم النطاق.
        $assignments = DB::table('staff_assignments as a')->join('academic_ranks as ar', 'ar.id', '=', 'a.academic_rank_id')
            ->where('a.academic_staff_id', $id)->orderByDesc('a.start_date')
            ->get(['a.id', 'a.scope_type', 'a.scope_id', 'a.start_date', 'a.end_date', 'a.is_active', 'a.notes', 'ar.name_ar as rank_name_ar', 'ar.name_en as rank_name_en']);
        $p['leadership'] = $assignments->map(function ($a) {
            $scopeAr = $scopeEn = null;
            if ($a->scope_type === 'faculty') {
                $s = DB::table('faculties')->where('id', $a->scope_id)->first(['name_ar', 'name_en']);
            } elseif ($a->scope_type === 'department') {
                $s = DB::table('departments')->where('id', $a->scope_id)->first(['name_ar', 'name_en']);
            } else {
                $s = DB::table('universities')->where('id', $a->scope_id)->first(['official_name_ar as name_ar', 'official_name_en as name_en']);
            }
            return (array) $a + ['scope_name_ar' => $s->name_ar ?? null, 'scope_name_en' => $s->name_en ?? null];
        })->all();

        return $p;
    }

    /** @return array<int,array<string,mixed>> */
    public function courses(int $staffId): array
    {
        return DB::table('course_staff as cs')->join('courses as c', 'c.id', '=', 'cs.course_id')
            ->where('cs.academic_staff_id', $staffId)->orderBy('c.code')
            ->select('c.id', 'c.code', 'c.name_ar', 'c.name_en', 'c.credit_hours', 'c.academic_year', 'c.semester', 'c.status', 'c.faculty_id', 'c.department_id')
            ->selectSub(fn ($q) => $q->selectRaw('COUNT(*)')->from('course_enrollments as ce')->whereColumn('ce.course_id', 'c.id'), 'students_count')
            ->get()->map(function ($r) {
                $a = (array) $r;
                $a['students_count'] = (int) $a['students_count'];
                return $a;
            })->all();
    }

    /** مواد الجامعة (أو الكلية) اللي لسه مش مربوطة بالعضو ده — لقايمة «ربط مادة». */
    public function courseCandidates(int $id, int $universityId, ?int $facultyId, string $search): ?array
    {
        if (!$this->ownedQuery($id, $universityId, $facultyId)->exists()) {
            return null;
        }
        $q = DB::table('courses as c')->where('c.university_id', $universityId)->where('c.status', 'active')
            ->whereNotExists(fn ($x) => $x->select(DB::raw(1))->from('course_staff as cs')->whereColumn('cs.course_id', 'c.id')->where('cs.academic_staff_id', $id));
        if ($facultyId) {
            $q->where(fn ($w) => $w->where('c.faculty_id', $facultyId)->orWhereNull('c.faculty_id'));
        }
        if ($search !== '') {
            \App\Support\SearchLike::apply($q, ['c.code', 'c.name_ar', 'c.name_en'], $search);
        }
        return $q->orderBy('c.code')->limit(50)->get(['c.id', 'c.code', 'c.name_ar', 'c.name_en', 'c.credit_hours', 'c.academic_year', 'c.semester'])
            ->map(fn ($r) => (array) $r)->all();
    }

    /** @return array{success:bool, message:string} */
    public function attachCourse(int $id, int $courseId, int $universityId, ?int $facultyId, int $actingUserId): array
    {
        if (!$this->ownedQuery($id, $universityId, $facultyId)->exists()) {
            return ['success' => false, 'message' => 'عضو هيئة التدريس غير موجود.'];
        }
        $course = DB::table('courses')->where('id', $courseId)->where('university_id', $universityId)->first(['id', 'faculty_id']);
        if (!$course) {
            return ['success' => false, 'message' => 'المادة غير موجودة في جامعتك.'];
        }
        if ($facultyId && $course->faculty_id && (int) $course->faculty_id !== $facultyId) {
            return ['success' => false, 'message' => 'المادة تابعة لكلية أخرى.'];
        }
        DB::table('course_staff')->insertOrIgnore(['course_id' => $courseId, 'academic_staff_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
        $this->auditLog->record($actingUserId, 'academic_staff.course_attach', 'AcademicStaff', $id, null, ['course_id' => $courseId]);
        return ['success' => true, 'message' => 'تم ربط المادة.'];
    }

    /** @return array{success:bool, message:string} */
    public function detachCourse(int $id, int $courseId, int $universityId, ?int $facultyId, int $actingUserId): array
    {
        if (!$this->ownedQuery($id, $universityId, $facultyId)->exists()) {
            return ['success' => false, 'message' => 'عضو هيئة التدريس غير موجود.'];
        }
        $n = DB::table('course_staff')->where('course_id', $courseId)->where('academic_staff_id', $id)->delete();
        if ($n) {
            $this->auditLog->record($actingUserId, 'academic_staff.course_detach', 'AcademicStaff', $id, ['course_id' => $courseId], null);
        }
        return ['success' => true, 'message' => 'تم فك ربط المادة.'];
    }

    // -- تعديل البيانات --------------------------------------------------------

    /**
     * الاسم (عربي/إنجليزي) + الهاتف + رقم عضو هيئة التدريس + التخصص + المكتب + الساعات المكتبية + نوع التعيين.
     * أي مفتاح مش موجود في $data بيتسيب زي ما هو.
     *
     * @param array<string,mixed> $data
     * @return array{success:bool, message:string}
     */
    public function updateDetails(int $id, int $universityId, ?int $facultyId, int $actingUserId, array $data, string $locale = 'ar'): array
    {
        $staff = $this->ownedQuery($id, $universityId, $facultyId)->first(['s.id', 's.user_id', 's.staff_number', 's.specialization', 's.office_location', 's.office_hours', 's.employment_type']);
        if (!$staff) {
            return ['success' => false, 'message' => 'عضو هيئة التدريس غير موجود.'];
        }
        $user = User::find($staff->user_id);
        if (!$user) {
            return ['success' => false, 'message' => 'الحساب غير موجود.'];
        }

        $userChanges = [];
        $staffChanges = [];

        if (array_key_exists('name_ar', $data) || array_key_exists('name_en', $data)) {
            $names = \App\Support\BilingualName::resolve($data['name_ar'] ?? $user->name_ar, $data['name_en'] ?? $user->name_en, $locale);
            if (!$names['ok']) {
                return ['success' => false, 'message' => reset($names['errors'])];
            }
            $userChanges += \App\Support\BilingualName::columns($names);
        }
        if (array_key_exists('phone', $data)) {
            $phone = trim((string) $data['phone']);
            if ($phone !== '' && !preg_match('/^[0-9+\-\s()]{6,30}$/', $phone)) {
                return ['success' => false, 'message' => 'رقم الهاتف غير صحيح.'];
            }
            $userChanges['phone'] = $phone !== '' ? $phone : null;
        }
        if (array_key_exists('staff_number', $data)) {
            $num = trim((string) $data['staff_number']);
            if ($num !== '') {
                $dup = DB::table('academic_staff')->where('university_id', $universityId)->where('staff_number', $num)->where('id', '!=', $id)->exists();
                if ($dup) {
                    return ['success' => false, 'message' => 'رقم عضو هيئة التدريس مستخدم بالفعل.'];
                }
            }
            $staffChanges['staff_number'] = $num !== '' ? mb_substr($num, 0, 50) : null;
        }
        foreach (['specialization' => 200, 'office_location' => 160, 'office_hours' => 255] as $key => $max) {
            if (array_key_exists($key, $data)) {
                $v = trim((string) $data[$key]);
                $staffChanges[$key] = $v !== '' ? mb_substr($v, 0, $max) : null;
            }
        }
        if (array_key_exists('employment_type', $data)) {
            $v = (string) $data['employment_type'];
            if ($v !== '' && !in_array($v, self::EMPLOYMENT, true)) {
                return ['success' => false, 'message' => 'نوع التعيين غير صحيح.'];
            }
            $staffChanges['employment_type'] = $v !== '' ? $v : null;
        }

        if (!$userChanges && !$staffChanges) {
            return ['success' => false, 'message' => 'مفيش حاجة اتغيرت.'];
        }

        DB::transaction(function () use ($user, $userChanges, $id, $staffChanges) {
            if ($userChanges) {
                $user->fill($userChanges);
                $user->save();
            }
            if ($staffChanges) {
                DB::table('academic_staff')->where('id', $id)->update($staffChanges + ['updated_at' => now()]);
            }
        });

        $this->auditLog->record($actingUserId, 'academic_staff.details_update', 'AcademicStaff', $id, null, $userChanges + $staffChanges);

        return ['success' => true, 'message' => 'تم حفظ البيانات.'];
    }

    /** حفظ البيانات الشخصية والوظيفية والعلمية (PUT /directory/{id}/personal). */
    public function savePersonal(int $id, int $universityId, ?int $facultyId, int $actingUserId, array $data, string $locale = 'ar'): array
    {
        return $this->personal->save($id, $universityId, $facultyId, $actingUserId, $data, $locale);
    }

    /** @return array{success:bool, message:string, avatar_path?:string} */
    public function storeAvatar(int $id, int $universityId, ?int $facultyId, int $actingUserId, ?UploadedFile $file): array
    {
        $staff = $this->ownedQuery($id, $universityId, $facultyId)->first(['s.id', 's.user_id']);
        if (!$staff) {
            return ['success' => false, 'message' => 'عضو هيئة التدريس غير موجود.'];
        }
        $user = User::find($staff->user_id);
        if (!$user) {
            return ['success' => false, 'message' => 'الحساب غير موجود.'];
        }
        try {
            \App\Services\ProfilePhotoService::assertIdPhoto($file);
            $stored = $this->uploads->store($file, 'avatars', (string) $user->id);
        } catch (\RuntimeException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
        if ($user->avatar_path) {
            $this->uploads->delete($user->avatar_path);
        }
        $before = ['avatar_path' => $user->avatar_path];
        $user->fill(['avatar_path' => $stored['stored_path']]);
        $user->save();
        $this->auditLog->record($actingUserId, 'academic_staff.avatar_update', 'AcademicStaff', $id, $before, ['avatar_path' => $stored['stored_path']]);

        return ['success' => true, 'message' => 'تم تحديث الصورة.', 'avatar_path' => $stored['stored_path']];
    }

    /** academic_staff + users، مقيّد بالجامعة (والكلية لو حساب كلية). */
    private function ownedQuery(int $id, int $universityId, ?int $facultyId)
    {
        $q = DB::table('academic_staff as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.id', $id)->where('s.university_id', $universityId);
        if ($facultyId) {
            $q->where('s.faculty_id', $facultyId);
        }
        return $q;
    }
}
