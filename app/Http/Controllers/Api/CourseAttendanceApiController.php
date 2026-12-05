<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Repositories\AcademicStaffRepository;
use App\Repositories\FacultyRepository;
use App\Repositories\StudentRepository;
use App\Repositories\UniversityRepository;
use App\Services\CourseAttendanceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * الحضور والغياب (QR + جيوفنس + جدول المحاضرات + تحضير يدوي + أعذار + سجل دائم)
 *
 *  مديرو المادة (مدرّس / كلية / جامعة):
 *    GET    /attendance/courses/{id}/schedule         — حصص النهاردة/الجاية/اللي فاتت بحالتها (هل ينفع يتفتح؟ امتى؟)
 *    GET    /attendance/courses/{id}/windows          — سجل التحضيرات + الحصص اللي ما اتعقدتش
 *    POST   /attendance/courses/{id}/windows          — فتح تحضير (حصة من الجدول أو تعويضية بسبب؛ QR أو يدوي)
 *    GET    /attendance/courses/{id}/report           — نسب الحضور والحرمان (from/to)
 *    GET    /attendance/courses/{id}/export           — CSV: type = report | log | window | audit
 *    GET    /attendance/courses/{id}/audit            — السجل الدائم (فلاتر + صفحات)
 *    GET    /attendance/courses/{id}/excuses          — أعذار الطلاب (status = pending | all)
 *    POST   /attendance/courses/{id}/outcomes         — حصة لم تُعقد / ملغاة / إجازة بسبب
 *    GET    /attendance/windows/{wid}                 — تفاصيل + قايمة الطلاب
 *    GET    /attendance/windows/{wid}/qr              — توكن الـ QR الحالي (بيتغيّر كل ~30 ثانية)
 *    POST   /attendance/windows/{wid}/close           — قفل + تسجيل الغياب (أو "لم تُعقد" لو فاضي)
 *    POST   /attendance/windows/{wid}/extend          — تمديد
 *    POST   /attendance/windows/{wid}/reopen          — إعادة فتح (جوه وقت الحصة)
 *    PUT    /attendance/windows/{wid}/students/{sid}  — تعديل يدوي للحالة (+ سبب)
 *    POST   /attendance/windows/{wid}/bulk            — تحضير جماعي (الكل / المحدد)
 *    PUT    /attendance/windows/{wid}/students/{sid}/excuse — قبول/رفض عذر
 *  الطالب:
 *    POST   /attendance/check-in                      — تسجيل الحضور (token + lat/lng/accuracy + device_id)
 *    GET    /attendance/my                            — حضوري، حصص النهاردة والجاية، ونسب الغياب
 *    GET    /attendance/my/courses/{id}               — سجلي الكامل في مادة (+ الحصص اللي ما اتعقدتش)
 *    POST   /attendance/windows/{wid}/excuse          — تقديم عذر عن غياب
 *  الكلية / الجامعة:
 *    GET    /attendance/locations                     — مواقع الكليات
 *    PUT    /attendance/locations/{facultyId}         — تحديد موقع ونطاق الكلية
 */
class CourseAttendanceApiController extends Controller
{
    public function __construct(
        private CourseAttendanceService $attendance,
        private UniversityRepository $universities,
        private FacultyRepository $faculties,
        private AcademicStaffRepository $staff,
        private StudentRepository $students
    ) {
    }

    /** نفس CourseApiController::scope() بالظبط. */
    private function scope(Request $request): ?array
    {
        $role = $request->attributes->get('uip_role');
        $userId = (int) $request->attributes->get('uip_user_id');
        $base = ['role' => $role, 'userId' => $userId, 'facultyId' => null, 'staffId' => null, 'studentId' => null];

        switch ($role) {
            case 'university':
                $user = User::find($userId);
                $u = $this->universities->getOrCreate($userId, (string) ($user->full_name ?? ''));
                return $base + ['universityId' => $u->id];
            case 'faculty':
                $f = $this->faculties->findByUserId($userId);
                return $f ? array_merge($base, ['universityId' => $f->university_id, 'facultyId' => (int) $f->id]) : null;
            case 'academic_staff':
                $a = $this->staff->findByUserId($userId);
                return $a ? array_merge($base, ['universityId' => $a->university_id, 'facultyId' => $a->faculty_id ? (int) $a->faculty_id : null, 'staffId' => (int) $a->id]) : null;
            case 'student':
                $s = $this->students->findByUserId($userId);
                return ($s && $s->university_id)
                    ? array_merge($base, ['universityId' => $s->university_id, 'facultyId' => $s->faculty_id ? (int) $s->faculty_id : null, 'studentId' => (int) $s->id])
                    : null;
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
        return $this->apiError($res['message'] ?? 'Error', null, $res['code'] ?? 422);
    }

    private function denied()
    {
        return $this->apiError('Your account is not linked to a university.', null, 403);
    }

    private function invalid($v)
    {
        return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
    }

    public function windows(Request $request, $id)
    {
        $s = $this->scope($request);
        return $s ? $this->respond($this->attendance->listWindows($s, $id, $this->locale($request))) : $this->denied();
    }

    public function open(Request $request, $id)
    {
        $s = $this->scope($request);
        if (!$s) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), [
            'session_id' => 'nullable|integer|min:1',
            'minutes'    => 'nullable|integer|min:1|max:600',
            'mode'       => 'nullable|in:qr,manual',
            'kind'       => 'nullable|in:regular,makeup',
            'reason'     => 'nullable|string|max:300',
            'group_id'   => 'nullable|integer|min:1',
            'lat'        => 'nullable|numeric|between:-90,90|required_with:lng',
            'lng'        => 'nullable|numeric|between:-180,180|required_with:lat',
            'accuracy'   => 'nullable|numeric|min:0|max:100000',
            'title'      => 'nullable|string|max:200',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        return $this->respond($this->attendance->open($s, $id, $request->only(['session_id', 'minutes', 'mode', 'kind', 'reason', 'group_id', 'lat', 'lng', 'accuracy', 'title']), $this->locale($request)), 201);
    }

    public function report(Request $request, $id)
    {
        $s = $this->scope($request);
        return $s ? $this->respond($this->attendance->report($s, $id, $this->locale($request), $request->only(['from', 'to']))) : $this->denied();
    }

    public function show(Request $request, $wid)
    {
        $s = $this->scope($request);
        return $s ? $this->respond($this->attendance->detail($s, $wid, $this->locale($request))) : $this->denied();
    }

    public function qr(Request $request, $wid)
    {
        $s = $this->scope($request);
        return $s ? $this->respond($this->attendance->qr($s, $wid, $this->locale($request))) : $this->denied();
    }

    public function close(Request $request, $wid)
    {
        $s = $this->scope($request);
        return $s ? $this->respond($this->attendance->close($s, $wid, $this->locale($request), ['confirm_absent' => $request->boolean('confirm_absent')])) : $this->denied();
    }

    public function mark(Request $request, $wid, $sid)
    {
        $s = $this->scope($request);
        if (!$s) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), [
            'status' => 'required|in:' . implode(',', CourseAttendanceService::MARKABLE),
            'reason' => 'nullable|string|max:300',
            'note'   => 'nullable|string|max:500',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        return $this->respond($this->attendance->mark($s, $wid, $sid, (string) $request->input('status'), $this->locale($request), $request->only(['reason', 'note'])));
    }

    public function bulk(Request $request, $wid)
    {
        $s = $this->scope($request);
        if (!$s) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), [
            'status'        => 'required|in:' . implode(',', CourseAttendanceService::MARKABLE),
            'student_ids'   => 'nullable|array|max:2000',
            'student_ids.*' => 'integer|min:1',
            'all'           => 'nullable|boolean',
            'only_pending'  => 'nullable|boolean',
            'reason'        => 'nullable|string|max:300',
            'note'          => 'nullable|string|max:500',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        $d = $request->only(['status', 'student_ids', 'reason', 'note']);
        $d['all'] = $request->boolean('all');
        if ($request->has('only_pending')) {
            $d['only_pending'] = $request->boolean('only_pending');
        }
        return $this->respond($this->attendance->bulkMark($s, $wid, $d, $this->locale($request)));
    }

    public function schedule(Request $request, $id)
    {
        $s = $this->scope($request);
        return $s ? $this->respond($this->attendance->schedule($s, $id, $this->locale($request))) : $this->denied();
    }

    public function extend(Request $request, $wid)
    {
        $s = $this->scope($request);
        if (!$s) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), ['minutes' => 'required|integer|min:1|max:600']);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        return $this->respond($this->attendance->extend($s, $wid, (int) $request->input('minutes'), $this->locale($request)));
    }

    public function reopen(Request $request, $wid)
    {
        $s = $this->scope($request);
        if (!$s) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), ['minutes' => 'nullable|integer|min:1|max:600']);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        return $this->respond($this->attendance->reopen($s, $wid, (int) $request->input('minutes', 0), $this->locale($request)));
    }

    public function outcome(Request $request, $id)
    {
        $s = $this->scope($request);
        if (!$s) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), [
            'session_id' => 'required|integer|min:1',
            'date'       => 'required|date_format:Y-m-d',
            'status'     => 'required|in:not_held,cancelled,holiday,clear',
            'reason'     => 'nullable|string|max:300',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        return $this->respond($this->attendance->setOutcome($s, $id, $request->only(['session_id', 'date', 'status', 'reason']), $this->locale($request)));
    }

    public function excuses(Request $request, $id)
    {
        $s = $this->scope($request);
        return $s ? $this->respond($this->attendance->excuses($s, $id, $request->input('status') === 'all' ? 'all' : 'pending', $this->locale($request))) : $this->denied();
    }

    public function reviewExcuse(Request $request, $wid, $sid)
    {
        $s = $this->scope($request);
        if (!$s) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), ['decision' => 'required|in:approve,reject', 'note' => 'nullable|string|max:500']);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        return $this->respond($this->attendance->reviewExcuse($s, $wid, $sid, (string) $request->input('decision'), (string) $request->input('note', ''), $this->locale($request)));
    }

    public function submitExcuse(Request $request, $wid)
    {
        $s = $this->scope($request);
        if (!$s) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), ['text' => 'required|string|min:10|max:1000']);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        return $this->respond($this->attendance->submitExcuse($s, $wid, (string) $request->input('text'), $this->locale($request)), 201);
    }

    public function audit(Request $request, $id)
    {
        $s = $this->scope($request);
        return $s ? $this->respond($this->attendance->auditList($s, $id, $request->only(['action', 'student_id', 'window_id', 'from', 'to', 'page', 'per_page']), $this->locale($request))) : $this->denied();
    }

    public function export(Request $request, $id)
    {
        $s = $this->scope($request);
        if (!$s) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), [
            'type'       => 'required|in:report,log,window,audit',
            'from'       => 'nullable|date_format:Y-m-d',
            'to'         => 'nullable|date_format:Y-m-d',
            'window_id'  => 'nullable|integer|min:1',
            'student_id' => 'nullable|integer|min:1',
            'status'     => 'nullable|in:present,late,absent,excused',
            'action'     => 'nullable|string|max:200',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        $res = $this->attendance->export($s, $id, (string) $request->input('type'), $request->only(['from', 'to', 'window_id', 'student_id', 'status', 'action']), $this->locale($request));
        if (!($res['success'] ?? false)) {
            return $this->apiError($res['message'] ?? 'Error', null, $res['code'] ?? 422);
        }
        return response($res['data']['content'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $res['data']['filename'] . '"',
        ]);
    }

    public function myHistory(Request $request, $id)
    {
        $s = $this->scope($request);
        return $s ? $this->respond($this->attendance->history($s, $id, $this->locale($request))) : $this->denied();
    }

    public function checkIn(Request $request)
    {
        $s = $this->scope($request);
        if (!$s) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), [
            'token'     => 'required|string|max:120',
            'lat'       => 'required|numeric|between:-90,90',
            'lng'       => 'required|numeric|between:-180,180',
            'accuracy'  => 'required|numeric|min:0|max:100000',
            'device_id' => 'nullable|string|max:128',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        return $this->respond($this->attendance->checkIn($s, $request->only(['token', 'lat', 'lng', 'accuracy', 'device_id']), $this->locale($request)));
    }

    public function mine(Request $request)
    {
        $s = $this->scope($request);
        return $s ? $this->respond($this->attendance->mine($s, $this->locale($request))) : $this->denied();
    }

    public function locations(Request $request)
    {
        $s = $this->scope($request);
        return $s ? $this->respond($this->attendance->locations($s)) : $this->denied();
    }

    public function setLocation(Request $request, $facultyId)
    {
        $s = $this->scope($request);
        if (!$s) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), [
            'lat'      => 'required|numeric|between:-90,90',
            'lng'      => 'required|numeric|between:-180,180',
            'radius_m' => 'nullable|integer|between:50,5000',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        return $this->respond($this->attendance->setLocation($s, $facultyId, $request->only(['lat', 'lng', 'radius_m']), $this->locale($request)));
    }
}
