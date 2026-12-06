<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Repositories\FacultyRepository;
use App\Repositories\UniversityRepository;
use App\Services\TimetablePlannerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * مخطّط الجداول — /api/v1/timetable-planner/… (الجامعة والكلية فقط)
 *
 *  GET  overview                      — مخالفات الجدول الحي (?faculty_id &department_id &academic_year &semester &limit)
 *  POST check                         — فحص حصة مقترحة قبل الحفظ (سحب/إفلات): { course_id, session_id?, day, start, end, room_id, staff_id, … }
 *  GET|PUT rules                      — القواعد وتخصيصها (تفعيل/شدّة/براميتر/reset)
 *  GET|POST|PUT|DELETE rooms[/{id}]   — القاعات والمباني
 *  GET|POST|PUT|DELETE blackouts[/{id}]
 *  PUT  staff/{id}/availability       — أوقات الدكتور
 *  GET|POST drafts, GET drafts/{id}   — المسودات + معاينة قبل/بعد
 *  POST drafts/{id}/changes           — تسجيل تغيير (create|update|delete)   DELETE drafts/{id}/changes/{cid}
 *  POST drafts/{id}/auto              — جدولة تلقائية { requests: [{course_id, kind, minutes, count, group_id, staff_id}] }
 *  POST drafts/{id}/submit|approve|reject|publish|archive
 *  GET  snapshots / POST snapshots/{id}/rollback — التراجع عن آخر نشر
 *  GET  audit
 */
class TimetablePlannerApiController extends Controller
{
    public function __construct(
        private TimetablePlannerService $planner,
        private UniversityRepository $universities,
        private FacultyRepository $faculties
    ) {
    }

    /** الجامعة والكلية بس (نفس منطق CourseTimetableApiController::scope للدورين دول). */
    private function scope(Request $request): ?array
    {
        $role = $request->attributes->get('uip_role');
        $userId = (int) $request->attributes->get('uip_user_id');
        $base = ['role' => $role, 'userId' => $userId, 'facultyId' => null, 'staffId' => null, 'studentId' => null];
        if ($role === 'university') {
            $user = User::find($userId);
            $u = $this->universities->getOrCreate($userId, (string) ($user->full_name ?? ''));
            return $base + ['universityId' => $u->id];
        }
        if ($role === 'faculty') {
            $f = $this->faculties->findByUserId($userId);
            return $f ? array_merge($base, ['universityId' => $f->university_id, 'facultyId' => (int) $f->id]) : null;
        }
        return null;
    }

    private function locale(Request $r): string
    {
        return $r->input('locale') === 'en' ? 'en' : 'ar';
    }

    private function respond(array $res, int $okStatus = 200)
    {
        if ($res['success']) {
            return $this->apiSuccess($res['data'] ?? null, $res['message'] ?? 'OK', $okStatus);
        }
        return $this->apiError($res['message'] ?? 'Error', isset($res['data']) ? ['details' => $res['data']] : null, $res['code'] ?? 422);
    }

    /** @param callable(array,string):array $fn */
    private function run(Request $request, callable $fn, int $okStatus = 200)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->apiError('You are not allowed to manage timetables.', null, 403);
        }
        return $this->respond($fn($scope, $this->locale($request)), $okStatus);
    }

    private function validated(Request $request, array $rules)
    {
        $v = Validator::make($request->all(), $rules);
        return $v->fails() ? $v : null;
    }

    private const TIME = ['regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'];

    public function overview(Request $r)
    {
        return $this->run($r, fn ($s, $l) => $this->planner->overview($s, $r->only(['faculty_id', 'department_id', 'academic_year', 'semester', 'limit']), $l));
    }

    public function check(Request $r)
    {
        if ($v = $this->validated($r, ['course_id' => 'required|integer|min:1', 'session_id' => 'nullable|integer|min:1', 'day' => 'nullable|integer|between:1,7',
            'start' => array_merge(['nullable'], self::TIME), 'end' => array_merge(['nullable'], self::TIME), 'room_id' => 'nullable|integer', 'staff_id' => 'nullable|integer'])) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->run($r, fn ($s, $l) => $this->planner->checkCandidate($s, $r->only(['course_id', 'session_id', 'faculty_id', 'group_id', 'kind', 'day', 'start', 'end', 'room_id', 'staff_id', 'from', 'to', 'size', 'joint', 'acks']), $l));
    }

    public function rulesShow(Request $r)
    {
        return $this->run($r, fn ($s, $l) => $this->planner->rulesShow($s, $l));
    }

    public function rulesSave(Request $r)
    {
        if ($v = $this->validated($r, ['rules' => 'required|array|max:100', 'rules.*.code' => 'required|string|max:40', 'rules.*.enabled' => 'nullable|boolean',
            'rules.*.severity' => 'nullable|in:block,warn,info', 'rules.*.params' => 'nullable|array', 'rules.*.reset' => 'nullable|boolean'])) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->run($r, fn ($s, $l) => $this->planner->rulesSave($s, $r->only('rules'), $l));
    }

    public function roomsIndex(Request $r)
    {
        return $this->run($r, fn ($s, $l) => $this->planner->roomsList($s, $l));
    }

    private function roomRules(): array
    {
        return ['code' => 'required|string|max:40', 'name_ar' => 'nullable|string|max:160', 'name_en' => 'nullable|string|max:160', 'building_id' => 'nullable|integer',
            'kind' => 'nullable|in:lecture_hall,classroom,lab,computer_lab,studio,other', 'capacity' => 'nullable|integer|min:0|max:5000', 'floor' => 'nullable|string|max:20',
            'features' => 'nullable|array', 'faculty_id' => 'nullable|integer', 'active' => 'nullable|boolean', 'notes' => 'nullable|string|max:500'];
    }

    public function roomStore(Request $r)
    {
        if ($v = $this->validated($r, $this->roomRules())) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->run($r, fn ($s, $l) => $this->planner->roomSave($s, null, $r->all(), $l), 201);
    }

    public function roomUpdate(Request $r, $id)
    {
        if ($v = $this->validated($r, $this->roomRules())) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->run($r, fn ($s, $l) => $this->planner->roomSave($s, (int) $id, $r->all(), $l));
    }

    public function roomDestroy(Request $r, $id)
    {
        return $this->run($r, fn ($s, $l) => $this->planner->roomDelete($s, (int) $id, $l));
    }

    public function blackoutsIndex(Request $r)
    {
        return $this->run($r, fn ($s, $l) => $this->planner->blackoutsList($s, $l));
    }

    private function blackoutRules(): array
    {
        return ['scope_type' => 'nullable|in:university,faculty,room,staff', 'scope_id' => 'nullable|integer', 'label' => 'required|string|max:160', 'day_of_week' => 'nullable|integer|between:1,7',
            'start_time' => array_merge(['nullable'], self::TIME), 'end_time' => array_merge(['nullable'], self::TIME), 'starts_on' => 'nullable|date_format:Y-m-d', 'ends_on' => 'nullable|date_format:Y-m-d', 'active' => 'nullable|boolean'];
    }

    public function blackoutStore(Request $r)
    {
        if ($v = $this->validated($r, $this->blackoutRules())) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->run($r, fn ($s, $l) => $this->planner->blackoutSave($s, null, $r->all(), $l), 201);
    }

    public function blackoutUpdate(Request $r, $id)
    {
        if ($v = $this->validated($r, $this->blackoutRules())) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->run($r, fn ($s, $l) => $this->planner->blackoutSave($s, (int) $id, $r->all(), $l));
    }

    public function blackoutDestroy(Request $r, $id)
    {
        return $this->run($r, fn ($s, $l) => $this->planner->blackoutDelete($s, (int) $id, $l));
    }

    public function availabilitySave(Request $r, $id)
    {
        if ($v = $this->validated($r, ['items' => 'present|array|max:60', 'items.*.kind' => 'required|in:unavailable,preferred', 'items.*.day_of_week' => 'required|integer|between:1,7',
            'items.*.start_time' => array_merge(['required'], self::TIME), 'items.*.end_time' => array_merge(['required'], self::TIME)])) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->run($r, fn ($s, $l) => $this->planner->availabilitySave($s, (int) $id, (array) $r->input('items', []), $l));
    }

    public function draftsIndex(Request $r)
    {
        return $this->run($r, fn ($s, $l) => $this->planner->draftsList($s, $r->only('status'), $l));
    }

    public function draftStore(Request $r)
    {
        if ($v = $this->validated($r, ['name' => 'required|string|max:160', 'term' => 'nullable|string|max:60', 'faculty_id' => 'nullable|integer', 'academic_year' => 'nullable|integer|between:1,8', 'semester' => 'nullable|integer|between:1,3', 'notes' => 'nullable|string|max:2000'])) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->run($r, fn ($s, $l) => $this->planner->draftCreate($s, $r->all(), $l), 201);
    }

    public function draftShow(Request $r, $id)
    {
        return $this->run($r, fn ($s, $l) => $this->planner->draftShow($s, (int) $id, $l));
    }

    public function changeStore(Request $r, $id)
    {
        if ($v = $this->validated($r, ['op' => 'required|in:create,update,delete', 'course_id' => 'nullable|integer', 'session_id' => 'nullable|integer', 'payload' => 'nullable|array',
            'payload.day' => 'nullable|integer|between:1,7', 'payload.start' => array_merge(['nullable'], self::TIME), 'payload.end' => array_merge(['nullable'], self::TIME), 'note' => 'nullable|string|max:300'])) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->run($r, fn ($s, $l) => $this->planner->changeAdd($s, (int) $id, $r->only(['op', 'course_id', 'session_id', 'payload', 'note']), $l), 201);
    }

    public function changeDestroy(Request $r, $id, $cid)
    {
        return $this->run($r, fn ($s, $l) => $this->planner->changeRemove($s, (int) $id, (int) $cid, $l));
    }

    public function auto(Request $r, $id)
    {
        if ($v = $this->validated($r, ['requests' => 'required|array|min:1|max:500', 'requests.*.course_id' => 'required|integer', 'requests.*.kind' => 'nullable|in:lecture,section,lab,tutorial',
            'requests.*.minutes' => 'nullable|integer|between:30,240', 'requests.*.count' => 'nullable|integer|between:1,10', 'requests.*.group_id' => 'nullable|integer', 'requests.*.staff_id' => 'nullable|integer'])) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->run($r, fn ($s, $l) => $this->planner->autoSchedule($s, (int) $id, (array) $r->input('requests'), $l));
    }

    public function submit(Request $r, $id)
    {
        return $this->run($r, fn ($s, $l) => $this->planner->submit($s, (int) $id, $l));
    }

    public function approve(Request $r, $id)
    {
        return $this->run($r, fn ($s, $l) => $this->planner->review($s, (int) $id, true, $r->input('note'), $l));
    }

    public function reject(Request $r, $id)
    {
        return $this->run($r, fn ($s, $l) => $this->planner->review($s, (int) $id, false, $r->input('note'), $l));
    }

    public function publish(Request $r, $id)
    {
        return $this->run($r, fn ($s, $l) => $this->planner->publish($s, (int) $id, $l));
    }

    public function archive(Request $r, $id)
    {
        return $this->run($r, fn ($s, $l) => $this->planner->discard($s, (int) $id, $l));
    }

    public function snapshots(Request $r)
    {
        return $this->run($r, fn ($s, $l) => $this->planner->snapshots($s, $l));
    }

    public function rollback(Request $r, $id)
    {
        return $this->run($r, fn ($s, $l) => $this->planner->rollback($s, (int) $id, $l));
    }

    public function audit(Request $r)
    {
        return $this->run($r, fn ($s, $l) => $this->planner->auditList($s, $r->only(['draft_id', 'limit']), $l));
    }
}
