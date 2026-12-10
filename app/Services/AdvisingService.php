<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * الإرشاد الأكاديمي: مجموعات إرشاد — كل مجموعة طلبة ليها مرشد (دكتور / معيد).
 * المرشد بيظهر في جدول الطالب الرسمي وبيراجع/يوافق على جداول طلابه.
 * الإدارة: الجامعة (كل الكليات) والكلية (كليتها). المرشد بيشوف مجموعاته بس.
 * `$scope` هو نفس مصفوفة CourseApiController::scope().
 */
class AdvisingService
{
    private function ar(string $l): bool
    {
        return $l === 'ar';
    }

    private function fail(string $l, string $ar, string $en, int $code = 422): array
    {
        return ['success' => false, 'message' => $this->ar($l) ? $ar : $en, 'code' => $code];
    }

    private function canManage(array $scope): bool
    {
        return in_array($scope['role'] ?? null, ['university', 'faculty'], true);
    }

    /** مجموعة إرشاد في نطاق المستخدم (للإدارة) أو null. */
    private function ownGroup(array $scope, int $id): ?object
    {
        $g = DB::table('advising_groups')->where('id', $id)->where('university_id', $scope['universityId'])->first();
        if (!$g) {
            return null;
        }
        if (($scope['role'] ?? null) === 'faculty' && (int) $g->faculty_id !== (int) $scope['facultyId']) {
            return null;
        }
        return $g;
    }

    // ------------------------------------------------------------------ reads

    public function list(array $scope, string $l): array
    {
        $q = DB::table('advising_groups as g')
            ->leftJoin('academic_staff as a', 'a.id', '=', 'g.advisor_staff_id')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where('g.university_id', $scope['universityId']);
        switch ($scope['role'] ?? null) {
            case 'university':
                break;
            case 'faculty':
                $q->where('g.faculty_id', $scope['facultyId']);
                break;
            case 'academic_staff':
                $q->where('g.advisor_staff_id', $scope['staffId']);
                break;
            default:
                return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        $rows = $q->selectRaw('g.id, g.name, g.faculty_id, g.advisor_staff_id, u.full_name as advisor_name,
                (SELECT COUNT(*) FROM advising_group_students x WHERE x.advising_group_id = g.id) as students_count')
            ->orderBy('g.name')->limit(500)->get();

        return ['success' => true, 'data' => [
            'groups'     => $rows->map(fn ($g) => [
                'id' => (int) $g->id, 'name' => $g->name,
                'faculty_id' => $g->faculty_id ? (int) $g->faculty_id : null,
                'advisor_staff_id' => $g->advisor_staff_id ? (int) $g->advisor_staff_id : null,
                'advisor_name' => $g->advisor_name,
                'students_count' => (int) $g->students_count,
            ])->values()->all(),
            'can_manage' => $this->canManage($scope),
            'advisors'   => $this->canManage($scope) ? $this->advisorOptions($scope) : [],
        ]];
    }

    private function advisorOptions(array $scope): array
    {
        return DB::table('academic_staff as a')->join('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.university_id', $scope['universityId'])->where('a.status', 'active')
            ->when(($scope['role'] ?? null) === 'faculty', fn ($q) => $q->where('a.faculty_id', $scope['facultyId']))
            ->orderBy('u.full_name')->limit(500)->get(['a.id', 'u.full_name'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->full_name])->values()->all();
    }

    public function members(array $scope, $groupId, string $l): array
    {
        $g = DB::table('advising_groups')->where('id', (int) $groupId)->where('university_id', $scope['universityId'])->first();
        if (!$g) {
            return $this->fail($l, 'المجموعة غير موجودة.', 'Group not found.', 404);
        }
        $isOwnAdvisor = ($scope['role'] ?? null) === 'academic_staff' && (int) $g->advisor_staff_id === (int) $scope['staffId'];
        $inFaculty = ($scope['role'] ?? null) === 'faculty' && (int) $g->faculty_id === (int) $scope['facultyId'];
        if (!($scope['role'] === 'university' || $inFaculty || $isOwnAdvisor)) {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        $rows = DB::table('advising_group_students as m')->join('students as s', 's.id', '=', 'm.student_id')->join('users as u', 'u.id', '=', 's.user_id')
            ->where('m.advising_group_id', $g->id)->orderBy('u.full_name')->limit(2000)
            ->get(['s.id', 's.student_number', 's.academic_year', 's.gpa', 'u.full_name']);
        return ['success' => true, 'data' => $rows->map(fn ($s) => [
            'id' => (int) $s->id, 'full_name' => $s->full_name, 'student_number' => $s->student_number,
            'academic_year' => $s->academic_year !== null ? (int) $s->academic_year : null,
        ])->values()->all()];
    }

    /** طلاب بدون مجموعة إرشاد (للإضافة) — بحث بالاسم أو الرقم. */
    public function candidates(array $scope, string $q, string $l): array
    {
        if (!$this->canManage($scope)) {
            return $this->fail($l, 'للإدارة فقط.', 'Management only.', 403);
        }
        $q = trim($q);
        $rows = DB::table('students as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.university_id', $scope['universityId'])
            ->when($scope['role'] === 'faculty', fn ($w) => $w->where('s.faculty_id', $scope['facultyId']))
            ->whereNotExists(fn ($w) => $w->select(DB::raw(1))->from('advising_group_students as m')->whereColumn('m.student_id', 's.id'))
            ->when($q !== '', function ($w) use ($q) {
                $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
                $w->where(fn ($x) => $x->where('u.full_name', 'like', $like)->orWhere('s.student_number', 'like', $like));
            })
            ->orderBy('u.full_name')->limit(60)->get(['s.id', 's.student_number', 's.academic_year', 'u.full_name']);
        return ['success' => true, 'data' => $rows->map(fn ($s) => [
            'id' => (int) $s->id, 'full_name' => $s->full_name, 'student_number' => $s->student_number,
            'academic_year' => $s->academic_year !== null ? (int) $s->academic_year : null,
        ])->values()->all()];
    }

    /** مرشد طالب (أول مجموعة إرشاد ليه) — للجدول الرسمي. */
    public function advisorOf(int $studentId): ?array
    {
        $r = DB::table('advising_group_students as m')->join('advising_groups as g', 'g.id', '=', 'm.advising_group_id')
            ->leftJoin('academic_staff as a', 'a.id', '=', 'g.advisor_staff_id')->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where('m.student_id', $studentId)->first(['g.id as gid', 'g.name', 'a.id as staff_id', 'u.full_name', 'u.id as user_id']);
        return $r ? ['group_id' => (int) $r->gid, 'group_name' => $r->name, 'staff_id' => $r->staff_id ? (int) $r->staff_id : null, 'user_id' => $r->user_id ? (int) $r->user_id : null, 'name' => $r->full_name] : null;
    }

    // ------------------------------------------------------------------ writes

    public function save(array $scope, ?int $id, array $d, string $l): array
    {
        if (!$this->canManage($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') {
            return $this->fail($l, 'اكتب اسم المجموعة.', 'Enter a group name.');
        }
        $advisor = $d['advisor_staff_id'] ?? null;
        if ($advisor) {
            $ok = DB::table('academic_staff')->where('id', (int) $advisor)->where('university_id', $scope['universityId'])
                ->when($scope['role'] === 'faculty', fn ($q) => $q->where('faculty_id', $scope['facultyId']))->exists();
            if (!$ok) {
                return $this->fail($l, 'المرشد غير تابع لنطاقك.', 'That advisor is outside your scope.');
            }
        }
        $facultyId = $scope['role'] === 'faculty' ? (int) $scope['facultyId'] : (!empty($d['faculty_id']) ? (int) $d['faculty_id'] : null);
        if ($scope['role'] === 'university' && $facultyId && !DB::table('faculties')->where('id', $facultyId)->where('university_id', $scope['universityId'])->exists()) {
            return $this->fail($l, 'الكلية غير موجودة.', 'Faculty not found.');
        }

        $dup = DB::table('advising_groups')->where('university_id', $scope['universityId'])->where('name', $name)
            ->where(fn ($q) => $facultyId ? $q->where('faculty_id', $facultyId) : $q->whereNull('faculty_id'))
            ->when($id, fn ($q) => $q->where('id', '!=', $id))->exists();
        if ($dup) {
            return $this->fail($l, 'اسم المجموعة موجود بالفعل.', 'A group with that name already exists.');
        }

        if ($id) {
            if (!$this->ownGroup($scope, $id)) {
                return $this->fail($l, 'المجموعة غير موجودة.', 'Group not found.', 404);
            }
            DB::table('advising_groups')->where('id', $id)->update(['name' => $name, 'advisor_staff_id' => $advisor ?: null, 'updated_at' => now()]);
            return ['success' => true, 'message' => $this->ar($l) ? 'تم حفظ المجموعة.' : 'Group saved.', 'data' => ['id' => $id]];
        }
        $newId = DB::table('advising_groups')->insertGetId([
            'university_id' => $scope['universityId'], 'faculty_id' => $facultyId, 'name' => $name,
            'advisor_staff_id' => $advisor ?: null, 'created_by_user_id' => $scope['userId'], 'created_at' => now(), 'updated_at' => now(),
        ]);
        return ['success' => true, 'message' => $this->ar($l) ? 'تمت إضافة المجموعة.' : 'Group added.', 'data' => ['id' => (int) $newId]];
    }

    public function delete(array $scope, $id, string $l): array
    {
        if (!$this->canManage($scope) || !$this->ownGroup($scope, (int) $id)) {
            return $this->fail($l, 'المجموعة غير موجودة.', 'Group not found.', 404);
        }
        DB::transaction(function () use ($id) {
            DB::table('advising_group_students')->where('advising_group_id', (int) $id)->delete();
            DB::table('advising_groups')->where('id', (int) $id)->delete();
        });
        return ['success' => true, 'message' => $this->ar($l) ? 'تم حذف المجموعة.' : 'Group deleted.', 'data' => null];
    }

    /** إضافة/نقل طلاب لمجموعة إرشاد (الطالب في مجموعة واحدة بس). */
    public function addStudents(array $scope, $groupId, array $studentIds, string $l): array
    {
        $g = $this->canManage($scope) ? $this->ownGroup($scope, (int) $groupId) : null;
        if (!$g) {
            return $this->fail($l, 'المجموعة غير موجودة.', 'Group not found.', 404);
        }
        $ids = DB::table('students')->whereIn('id', array_map('intval', $studentIds))->where('university_id', $scope['universityId'])
            ->when($scope['role'] === 'faculty', fn ($q) => $q->where('faculty_id', $scope['facultyId']))
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
        if (!$ids) {
            return $this->fail($l, 'لا يوجد طلاب صالحون للإضافة.', 'No valid students to add.');
        }
        DB::transaction(function () use ($ids, $g) {
            DB::table('advising_group_students')->whereIn('student_id', $ids)->delete();
            DB::table('advising_group_students')->insert(array_map(fn ($sid) => [
                'advising_group_id' => (int) $g->id, 'student_id' => $sid, 'created_at' => now(), 'updated_at' => now(),
            ], $ids));
        });
        return ['success' => true, 'message' => $this->ar($l) ? 'تمت إضافة ' . count($ids) . ' طالب.' : count($ids) . ' student(s) added.', 'data' => ['added' => count($ids)]];
    }

    public function removeStudent(array $scope, $groupId, $studentId, string $l): array
    {
        $g = $this->canManage($scope) ? $this->ownGroup($scope, (int) $groupId) : null;
        if (!$g) {
            return $this->fail($l, 'المجموعة غير موجودة.', 'Group not found.', 404);
        }
        DB::table('advising_group_students')->where('advising_group_id', $g->id)->where('student_id', (int) $studentId)->delete();
        return ['success' => true, 'message' => $this->ar($l) ? 'تم إزالة الطالب.' : 'Student removed.', 'data' => null];
    }
}
