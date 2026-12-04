<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Repositories\FacultyRepository;
use App\Repositories\UniversityRepository;
use App\Services\AuditLogService;
use App\Services\IdNumberingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * إعدادات الترقيم التلقائي (الرقم الجامعي + رقم عضو هيئة التدريس).
 *
 *   GET  /api/v1/identity/numbering            الإعدادات + أكواد الكليات/الأقسام + عدد الناقص + معاينة (حساب الجامعة)
 *   PUT  /api/v1/identity/numbering            حفظ التشغيل/الأنماط/الأكواد (حساب الجامعة فقط)
 *   POST /api/v1/identity/numbering/generate   {kind: student|staff} — توليد الأرقام الناقصة (جامعة: الكل — كلية: كليتها بس)
 */
class IdentityNumberingApiController extends Controller
{
    public function __construct(
        private IdNumberingService $numbering,
        private UniversityRepository $universities,
        private FacultyRepository $faculties,
        private AuditLogService $auditLog
    ) {
    }

    public function show(Request $request)
    {
        if ($request->attributes->get('uip_role') !== 'university') {
            return $this->apiError('Only university accounts can view the numbering settings.', null, 403);
        }
        $uid = $this->universityId($request);
        if (!IdNumberingService::ready()) {
            return $this->apiError('Run php artisan migrate first.', null, 409);
        }

        $facs = DB::table('faculties')->where('university_id', $uid)->orderBy('id')->get(['id', 'name_ar', 'name_en', 'code']);
        $deps = DB::table('departments')->whereIn('faculty_id', $facs->pluck('id'))->orderBy('id')->get(['id', 'faculty_id', 'name_ar', 'name_en', 'code'])->groupBy('faculty_id');
        $faculties = $facs->map(fn ($f) => [
            'id' => (int) $f->id, 'name_ar' => $f->name_ar, 'name_en' => $f->name_en, 'code' => $f->code,
            'departments' => ($deps[$f->id] ?? collect())->map(fn ($d) => ['id' => (int) $d->id, 'name_ar' => $d->name_ar, 'name_en' => $d->name_en, 'code' => $d->code])->values()->all(),
        ])->values()->all();

        $first = $facs->first();
        $firstDep = $first ? ($deps[$first->id][0] ?? null) : null;

        return $this->apiSuccess([
            'settings'  => $this->numbering->settings($uid),
            'faculties' => $faculties,
            'missing'   => $this->numbering->missingCounts($uid),
            'preview'   => [
                'student' => $this->numbering->preview('student', $uid, $first ? (int) $first->id : null, $firstDep ? (int) $firstDep->id : null),
                'staff'   => $this->numbering->preview('staff', $uid, $first ? (int) $first->id : null, $firstDep ? (int) $firstDep->id : null),
            ],
        ], 'Numbering settings retrieved successfully.');
    }

    public function save(Request $request)
    {
        if ($request->attributes->get('uip_role') !== 'university') {
            return $this->apiError('Only university accounts can change the numbering settings.', null, 403);
        }
        $uid = $this->universityId($request);
        $r = $this->numbering->saveSettings($uid, [
            'auto'             => $request->input('auto'),
            'student_pattern'  => $request->input('student_pattern'),
            'staff_pattern'    => $request->input('staff_pattern'),
            'faculty_codes'    => $request->input('faculty_codes'),
            'department_codes' => $request->input('department_codes'),
        ]);
        if (!$r['success']) {
            return $this->apiError($r['message'], null, 422);
        }
        $this->auditLog->record((int) $request->attributes->get('uip_user_id'), 'university.numbering_update', 'University', $uid, null, [
            'auto' => $request->input('auto'), 'student_pattern' => $request->input('student_pattern'), 'staff_pattern' => $request->input('staff_pattern'),
        ]);

        return $this->apiSuccess(null, $r['message']);
    }

    public function generate(Request $request)
    {
        $role = $request->attributes->get('uip_role');
        $userId = (int) $request->attributes->get('uip_user_id');
        $kind = (string) $request->input('kind');
        if (!in_array($kind, ['student', 'staff'], true)) {
            return $this->apiError('kind must be "student" or "staff".', ['kind' => 'Invalid.'], 422);
        }

        if ($role === 'university') {
            $uid = $this->universityId($request);
            $facultyId = null;
        } elseif ($role === 'faculty') {
            $faculty = $this->faculties->findByUserId($userId);
            if (!$faculty) {
                return $this->apiError('This login is not linked to a faculty.', null, 422);
            }
            $uid = (int) $faculty->university_id;
            $facultyId = (int) $faculty->id;
        } else {
            return $this->apiError('Only university or faculty accounts can generate numbers.', null, 403);
        }

        if (!IdNumberingService::ready()) {
            return $this->apiError('Run php artisan migrate first.', null, 409);
        }
        if (!$this->numbering->settings($uid)['auto']) {
            return $this->apiError('الترقيم التلقائي متوقف — فعّله من إعدادات الترقيم الأول.', null, 422);
        }

        $res = $this->numbering->backfill($kind, $uid, $facultyId);
        $this->auditLog->record($userId, 'university.numbering_backfill', 'University', $uid, null, ['kind' => $kind] + $res);

        return $this->apiSuccess($res + ['missing' => $this->numbering->missingCounts($uid, $facultyId)], 'Numbers generated.');
    }

    private function universityId(Request $request): int
    {
        return (int) $this->universities->getOrCreate((int) $request->attributes->get('uip_user_id'))->id;
    }
}
