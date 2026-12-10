<?php

namespace App\Services;

use App\Models\Department;
use App\Repositories\FacultyRepository;
use App\Repositories\StudentGroupRepository;
use App\Repositories\StudentRepository;
use Illuminate\Support\Facades\DB;

/**
 * التعديل الجماعي لطلاب الجامعة/الكلية: حالة الحساب، المجموعة، الفرقة، الفصل، الترقية (+١)، والكلية/القسم.
 *
 *  - بيشتغل على قائمة IDs اتفحصت ملكيتها (حساب الكلية مايلمسش غير طلاب كليته).
 *  - dry_run=true بيرجّع بالظبط كام طالب هيتغيّر (وكام مش هيتأثر) من غير ما يكتب أي حاجة — الواجهة بتعرضه قبل التأكيد.
 *  - كل التنفيذ في transaction واحدة: يا كله يتنفّذ يا مفيش حاجة.
 *  - سجل مراجعة واحد للعملية كلها (university.students_bulk_update).
 *
 * changes (المفاتيح الموجودة بس هي اللي بتتنفّذ):
 *   status            active | suspended
 *   group_id          رقم المجموعة أو null لإخراجهم من أي مجموعة
 *   academic_year     1..8 أو null (مسح الفرقة)
 *   current_semester  1..4 أو null
 *   promote           {years: 1..3, reset_semester: bool} — بيرفع الفرقة (اللي من غير فرقة أو عند الحد الأقصى بيتخطّى)
 *   faculty_id        (للجامعة بس) نقل لكلية — بيمسح القسم لو القسم مش مختار معاه
 *   department_id     رقم القسم (كليته بتتحدد منه) أو null لمسح القسم
 * لو الكلية/القسم اتغيّروا لطالب ومفيش group_id في نفس العملية، المجموعة بتتمسح (زي تعديل الطالب الفردي).
 */
class StudentBulkService
{
    public const MAX_TARGET = 10000;
    public const MAX_YEAR = 8;
    private const CHUNK = 500;

    public function __construct(
        private StudentRepository $students,
        private StudentGroupRepository $groups,
        private FacultyRepository $faculties,
        private AuditLogService $audit
    ) {
    }

    private function t(string $l, string $ar, string $en): string
    {
        return $l === 'ar' ? $ar : $en;
    }

    private function fail(string $l, string $ar, string $en, int $code = 422): array
    {
        return ['success' => false, 'message' => $this->t($l, $ar, $en), 'code' => $code];
    }

    /** @return array{0:string,1:int} [scopeType, scopeId] */
    private function scopeKey(array $scope): array
    {
        return $scope['facultyId'] !== null ? ['faculty', (int) $scope['facultyId']] : ['university', (int) $scope['universityId']];
    }

    /**
     * يحدد الطلاب المستهدفين: mode=ids (قائمة صريحة) أو mode=filter (كل المطابقين للفلاتر ما عدا exclude_ids).
     * @param  array{mode?:string,ids?:array,filters?:array,exclude_ids?:array}  $target
     * @return array{ids:int[], total:int, capped:bool}
     */
    public function resolveTarget(array $scope, array $target): array
    {
        [$type, $id] = $this->scopeKey($scope);
        if (($target['mode'] ?? 'ids') === 'filter') {
            return $this->students->idsMatching($type, $id, (array) ($target['filters'] ?? []), (array) ($target['exclude_ids'] ?? []), self::MAX_TARGET);
        }
        $ids = $this->students->ownedIds($type, $id, (array) ($target['ids'] ?? []));
        $capped = count($ids) > self::MAX_TARGET;

        return ['ids' => array_slice($ids, 0, self::MAX_TARGET), 'total' => count($ids), 'capped' => $capped];
    }

    /**
     * @param  int[]  $ids  طلاب اتفحصت ملكيتهم
     * @return array<string,mixed>
     */
    public function apply(array $scope, array $ids, array $changes, bool $dryRun, string $l): array
    {
        [$type, $scopeId] = $this->scopeKey($scope);
        $uid = (int) $scope['universityId'];
        $ids = $this->students->ownedIds($type, $scopeId, $ids); // دفاعي: مهما جه من الواجهة
        if (!$ids) {
            return $this->fail($l, 'مفيش طلاب مطابقين.', 'No matching students.', 404);
        }
        if (count($ids) > self::MAX_TARGET) {
            return $this->fail($l, 'العدد كبير — ضيّق الفلاتر (الحد ' . self::MAX_TARGET . ' طالب في العملية).', 'Too many students — narrow the filters (max ' . self::MAX_TARGET . ' per operation).');
        }

        $has = fn (string $k) => array_key_exists($k, $changes);
        $promote = $has('promote') && is_array($changes['promote']) ? $changes['promote'] : null;
        $any = $has('status') || $has('group_id') || $has('academic_year') || $has('current_semester') || $promote || $has('faculty_id') || $has('department_id');
        if (!$any) {
            return $this->fail($l, 'اختر تعديلًا واحدًا على الأقل.', 'Choose at least one change.');
        }
        if ($promote && $has('academic_year')) {
            return $this->fail($l, 'لا يمكنك تحديد فرقة ثابتة وترقية في العملية نفسها.', 'Choose either a fixed academic year or a promotion, not both.');
        }

        // ------------------------------------------------------------ validation (قبل أي كتابة)
        $status = null;
        if ($has('status')) {
            $status = (string) $changes['status'];
            if (!in_array($status, ['active', 'suspended'], true)) {
                return $this->fail($l, 'يجب أن تكون حالة الحساب نشطًا أو موقوفًا.', 'Account status must be active or suspended.');
            }
        }

        $year = null;
        if ($has('academic_year')) {
            $year = $changes['academic_year'] === null || $changes['academic_year'] === '' ? null : (int) $changes['academic_year'];
            if ($year !== null && ($year < 1 || $year > self::MAX_YEAR)) {
                return $this->fail($l, 'يجب أن تكون الفرقة من 1 إلى ' . self::MAX_YEAR . '.', 'Academic year must be between 1 and ' . self::MAX_YEAR . '.');
            }
        }

        $semester = null;
        if ($has('current_semester')) {
            $semester = $changes['current_semester'] === null || $changes['current_semester'] === '' ? null : (int) $changes['current_semester'];
            if ($semester !== null && ($semester < 1 || $semester > 4)) {
                return $this->fail($l, 'يجب أن يكون الفصل الدراسي من 1 إلى 4.', 'Semester must be between 1 and 4.');
            }
        }

        $promoteYears = 0;
        $promoteReset = false;
        if ($promote) {
            $promoteYears = max(1, min(3, (int) ($promote['years'] ?? 1)));
            $promoteReset = !empty($promote['reset_semester']);
        }

        $groupId = null;
        $targetGroup = null;
        if ($has('group_id')) {
            $groupId = $changes['group_id'] === null || $changes['group_id'] === '' ? null : (int) $changes['group_id'];
            if ($groupId !== null) {
                $targetGroup = $this->groups->findOwned($groupId, $uid);
                if (!$targetGroup) {
                    return $this->fail($l, 'المجموعة غير موجودة.', 'Group not found.', 404);
                }
                if ($targetGroup->max_members !== null) {
                    $already = (int) DB::table('students')->where('group_id', $groupId)->whereIn('id', $ids)->count();
                    $resulting = $this->groups->memberCount($groupId) - $already + count($ids);
                    if ($resulting > (int) $targetGroup->max_members) {
                        return $this->fail($l, "ستتجاوز المجموعة حدها الأقصى ({$targetGroup->max_members} عضو) — الناتج {$resulting}.", "This group would exceed its cap of {$targetGroup->max_members} member(s) — it would reach {$resulting}.");
                    }
                }
            }
        }

        // الكلية / القسم
        $setFaculty = false;
        $setDept = false;
        $faculty = null;
        $dept = null;
        if ($has('faculty_id') && $changes['faculty_id'] !== null && $changes['faculty_id'] !== '') {
            if ($scope['facultyId'] !== null) {
                return $this->fail($l, 'لا يستطيع حساب الكلية نقل الطلاب إلى كلية أخرى — هذا متاح للجامعة فقط.', 'A faculty account cannot move students to another faculty — only the university can.', 403);
            }
            $faculty = $this->faculties->findOwned((int) $changes['faculty_id'], $uid);
            if (!$faculty) {
                return $this->fail($l, 'الكلية المختارة غير صحيحة أو لا تنتمي لجامعتك.', 'The selected faculty is invalid or does not belong to your university.');
            }
            $setFaculty = true;
        }
        if ($has('department_id') && $changes['department_id'] !== null && $changes['department_id'] !== '') {
            $dept = Department::find((int) $changes['department_id']);
            if (!$dept) {
                return $this->fail($l, 'القسم المختار غير موجود.', 'The selected department was not found.', 404);
            }
            if ($faculty && (int) $dept->faculty_id !== (int) $faculty->id) {
                return $this->fail($l, 'القسم المختار لا ينتمي للكلية المختارة.', 'The selected department does not belong to the selected faculty.');
            }
            if (!$faculty) {
                $faculty = $this->faculties->findOwned((int) $dept->faculty_id, $uid);
                if (!$faculty) {
                    return $this->fail($l, 'القسم لا ينتمي لجامعتك.', 'That department does not belong to your university.');
                }
                if ($scope['facultyId'] !== null && (int) $faculty->id !== (int) $scope['facultyId']) {
                    return $this->fail($l, 'يجب أن يكون القسم من كليتك.', 'The department must belong to your faculty.', 403);
                }
                $setFaculty = true;
            }
            $setDept = true;
        }
        $clearDeptOnly = $has('department_id') && !$dept && !$setFaculty && ($changes['department_id'] === null || $changes['department_id'] === '');

        $fid = $faculty ? (int) $faculty->id : 0;
        $did = $dept ? (int) $dept->id : 0;
        $fname = $faculty ? $faculty->name($l) : null;
        $dname = $dept ? $dept->name($l) : null;

        // ------------------------------------------------------------ تنفيذ / محاكاة
        $res = [
            'status' => ['changed' => 0], 'group' => ['changed' => 0], 'academic_year' => ['changed' => 0], 'current_semester' => ['changed' => 0],
            'promote' => ['changed' => 0, 'skipped_no_year' => 0, 'skipped_max' => 0],
            'affiliation' => ['changed' => 0, 'groups_cleared' => 0],
        ];
        $touched = [];
        $now = now();

        $run = function () use ($ids, $dryRun, $status, $has, $year, $semester, $promote, $promoteYears, $promoteReset, $groupId, $setFaculty, $setDept, $clearDeptOnly, $fid, $did, $fname, $dname, &$res, &$touched, $now) {
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                // 1) حالة الحساب
                if ($status !== null) {
                    $userIds = DB::table('students as s')->join('users as u', 'u.id', '=', 's.user_id')->whereIn('s.id', $chunk)->where('u.status', '<>', $status)
                        ->pluck('u.id')->all();
                    $res['status']['changed'] += count($userIds);
                    if ($userIds && !$dryRun) {
                        DB::table('users')->whereIn('id', $userIds)->update(['status' => $status, 'updated_at' => $now]);
                    }
                    $touched += array_fill_keys(DB::table('students')->whereIn('user_id', $userIds ?: [0])->pluck('id')->all(), true);
                }

                // 2) الكلية / القسم (قبل المجموعة والفرقة عشان مسح المجموعة يتحسب صح)
                if ($setFaculty || $setDept || $clearDeptOnly) {
                    $q = DB::table('students')->whereIn('id', $chunk);
                    if ($setDept) {
                        $q->where(fn ($w) => $w->whereRaw('coalesce(faculty_id,0) <> ?', [$fid])->orWhereRaw('coalesce(department_id,0) <> ?', [$did]));
                        $upd = ['faculty_id' => $fid, 'department_id' => $did, 'faculty' => $fname, 'department' => $dname];
                    } elseif ($setFaculty) {
                        $q->whereRaw('coalesce(faculty_id,0) <> ?', [$fid]);
                        $upd = ['faculty_id' => $fid, 'department_id' => null, 'faculty' => $fname, 'department' => null];
                    } else {
                        $q->whereNotNull('department_id');
                        $upd = ['department_id' => null, 'department' => null];
                    }
                    $changedIds = (clone $q)->pluck('id')->all();
                    $res['affiliation']['changed'] += count($changedIds);
                    if ($changedIds && !$has('group_id')) {
                        $withGroup = DB::table('students')->whereIn('id', $changedIds)->whereNotNull('group_id')->pluck('id')->all();
                        $res['affiliation']['groups_cleared'] += count($withGroup);
                        if ($withGroup && !$dryRun) {
                            DB::table('students')->whereIn('id', $withGroup)->update(['group_id' => null, 'updated_at' => $now]);
                        }
                    }
                    if ($changedIds && !$dryRun) {
                        DB::table('students')->whereIn('id', $changedIds)->update($upd + ['updated_at' => $now]);
                    }
                    $touched += array_fill_keys($changedIds, true);
                }

                // 3) المجموعة
                if ($has('group_id')) {
                    $q = DB::table('students')->whereIn('id', $chunk);
                    $groupId === null ? $q->whereNotNull('group_id') : $q->where(fn ($w) => $w->whereNull('group_id')->orWhere('group_id', '<>', $groupId));
                    $changedIds = $q->pluck('id')->all();
                    $res['group']['changed'] += count($changedIds);
                    if ($changedIds && !$dryRun) {
                        DB::table('students')->whereIn('id', $changedIds)->update(['group_id' => $groupId, 'updated_at' => $now]);
                    }
                    $touched += array_fill_keys($changedIds, true);
                }

                // 4) الفرقة الثابتة
                if ($has('academic_year')) {
                    $q = DB::table('students')->whereIn('id', $chunk);
                    $year === null ? $q->whereNotNull('academic_year') : $q->where(fn ($w) => $w->whereNull('academic_year')->orWhere('academic_year', '<>', $year));
                    $changedIds = $q->pluck('id')->all();
                    $res['academic_year']['changed'] += count($changedIds);
                    if ($changedIds && !$dryRun) {
                        DB::table('students')->whereIn('id', $changedIds)->update(['academic_year' => $year, 'updated_at' => $now]);
                    }
                    $touched += array_fill_keys($changedIds, true);
                }

                // 5) الترقية
                if ($promote) {
                    $noYear = (int) DB::table('students')->whereIn('id', $chunk)->whereNull('academic_year')->count();
                    $atMax = (int) DB::table('students')->whereIn('id', $chunk)->whereNotNull('academic_year')->whereRaw('academic_year + ? > ?', [$promoteYears, self::MAX_YEAR])->count();
                    $okIds = DB::table('students')->whereIn('id', $chunk)->whereNotNull('academic_year')->whereRaw('academic_year + ? <= ?', [$promoteYears, self::MAX_YEAR])->pluck('id')->all();
                    $res['promote']['skipped_no_year'] += $noYear;
                    $res['promote']['skipped_max'] += $atMax;
                    $res['promote']['changed'] += count($okIds);
                    if ($okIds && !$dryRun) {
                        $upd = ['academic_year' => DB::raw('academic_year + ' . (int) $promoteYears), 'updated_at' => $now];
                        if ($promoteReset) {
                            $upd['current_semester'] = 1;
                        }
                        DB::table('students')->whereIn('id', $okIds)->update($upd);
                    }
                    $touched += array_fill_keys($okIds, true);
                }

                // 6) الفصل الدراسي
                if ($has('current_semester')) {
                    $q = DB::table('students')->whereIn('id', $chunk);
                    $semester === null ? $q->whereNotNull('current_semester') : $q->where(fn ($w) => $w->whereNull('current_semester')->orWhere('current_semester', '<>', $semester));
                    $changedIds = $q->pluck('id')->all();
                    $res['current_semester']['changed'] += count($changedIds);
                    if ($changedIds && !$dryRun) {
                        DB::table('students')->whereIn('id', $changedIds)->update(['current_semester' => $semester, 'updated_at' => $now]);
                    }
                    $touched += array_fill_keys($changedIds, true);
                }
            }
        };

        try {
            $dryRun ? $run() : DB::transaction($run);
        } catch (\Throwable $e) {
            report($e);

            return $this->fail($l, 'حدث خطأ غير متوقع ولم يتم تغيير أي شيء.', 'An unexpected error occurred — nothing was changed.', 500);
        }

        // نخلّي النتيجة تحتوي بس على اللي اتطلب.
        $out = [];
        foreach (['status' => $status !== null, 'group' => $has('group_id'), 'academic_year' => $has('academic_year'), 'current_semester' => $has('current_semester'),
            'promote' => (bool) $promote, 'affiliation' => $setFaculty || $setDept || $clearDeptOnly] as $k => $asked) {
            if ($asked) {
                $out[$k] = $res[$k];
            }
        }
        $data = ['dry_run' => $dryRun, 'targeted' => count($ids), 'students_affected' => count($touched), 'results' => $out];

        if (!$dryRun) {
            try {
                $this->audit->record($scope['userId'], 'university.students_bulk_update', 'Student', 0, null, [
                    'count' => count($ids), 'affected' => count($touched), 'changes' => $changes, 'results' => $out,
                    'student_ids' => array_slice($ids, 0, 1000),
                ]);
            } catch (\Throwable $e) {
            }
        }

        return ['success' => true, 'message' => $dryRun
            ? $this->t($l, 'معاينة التعديل — لم يتم تغيير أي شيء.', 'Edit preview — nothing was changed.')
            : $this->t($l, 'تم تنفيذ التعديل على ' . count($touched) . ' طالب.', 'Updated ' . count($touched) . ' student(s).'), 'data' => $data];
    }
}
