<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\University;
use App\Models\User;
use App\Repositories\FacultyRepository;
use App\Repositories\UniversityRepository;
use App\Services\AuditLogService;
use App\Services\FileUploadService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * هوية الكلية على مستندات الطلبات الإدارية (إفادة / إثبات قيد / ...): شعار الكلية + ختمها + توقيع المسؤول + توقيع العميد + اسم ومنصب العميد.
 *
 *  GET    /api/v1/admin-requests/branding[?faculty_id=]          — الكلية (الكلية: كليتها / الجامعة: faculty_id) + هوية الجامعة + قائمة الكليات للجامعة
 *  POST   /api/v1/admin-requests/branding/{kind}                 — multipart `file` (PNG/JPG) — kind: logo | stamp | signature | seal | dean_signature
 *  DELETE /api/v1/admin-requests/branding/{kind}[?faculty_id=]
 *  PATCH  /api/v1/admin-requests/branding/dean                   — dean_name_ar / dean_name_en / dean_title_ar / dean_title_en
 *
 * الجامعة بتتحدد من التوكن، والكلية للدور «كلية» من حسابها هو (مش من أي id جاي من العميل).
 */
class AdminDocBrandingApiController extends Controller
{
    private const KINDS = ['logo' => 'logo_path', 'stamp' => 'stamp_path', 'signature' => 'signature_path', 'seal' => 'seal_path', 'dean_signature' => 'dean_signature_path'];
    private const DEAN = ['dean_name_ar', 'dean_name_en', 'dean_title_ar', 'dean_title_en'];

    public function __construct(
        private UniversityRepository $universities,
        private FacultyRepository $faculties,
        private FileUploadService $uploads,
        private AuditLogService $auditLog
    ) {
    }

    /** @return array{role:string,userId:int,universityId:int,facultyId:?int}|null */
    private function scope(Request $request): ?array
    {
        $role = (string) $request->attributes->get('uip_role');
        $userId = (int) $request->attributes->get('uip_user_id');
        if ($role === 'university') {
            $user = User::find($userId);
            $u = $this->universities->getOrCreate($userId, (string) ($user->full_name ?? ''));
            return ['role' => $role, 'userId' => $userId, 'universityId' => (int) $u->id, 'facultyId' => null];
        }
        if ($role === 'faculty') {
            $f = $this->faculties->findByUserId($userId);
            return $f ? ['role' => $role, 'userId' => $userId, 'universityId' => (int) $f->university_id, 'facultyId' => (int) $f->id] : null;
        }
        return null;
    }

    /** الكلية المقصودة أو null لو مش مسموح/مش موجودة. */
    private function facultyId(array $scope, Request $request): ?int
    {
        if ($scope['role'] === 'faculty') {
            return $scope['facultyId'];
        }
        $fid = (int) $request->input('faculty_id');
        return $fid && DB::table('faculties')->where('id', $fid)->where('university_id', $scope['universityId'])->exists() ? $fid : null;
    }

    private function url(?string $path): ?string
    {
        return $path ? asset(ltrim($path, '/')) : null;
    }

    private function payload(array $scope, ?int $fid): array
    {
        $uni = University::find($scope['universityId']);
        $out = [
            'university' => $uni ? ['name' => $uni->official_name_ar ?: $uni->official_name_en, 'logo_url' => $this->url($uni->logo_path)] + $uni->brandingUrls() : null,
            'faculty' => null,
            'faculties' => $scope['role'] === 'university'
                ? DB::table('faculties')->where('university_id', $scope['universityId'])->orderBy('name_ar')->get(['id', 'name_ar', 'name_en'])
                    ->map(fn ($f) => ['id' => (int) $f->id, 'name' => $f->name_ar ?: $f->name_en])->values()->all()
                : [],
        ];
        if ($fid) {
            $f = DB::table('faculties')->where('id', $fid)->first();
            $out['faculty'] = [
                'id' => (int) $f->id, 'name' => $f->name_ar ?: $f->name_en,
                'logo_url' => $this->url($f->logo_path ?? null), 'stamp_url' => $this->url($f->stamp_path ?? null),
                'signature_url' => $this->url($f->signature_path ?? null), 'dean_signature_url' => $this->url($f->dean_signature_path ?? null),
                'seal_url' => $this->url($f->seal_path ?? null),
                'dean_name_ar' => $f->dean_name_ar ?? null, 'dean_name_en' => $f->dean_name_en ?? null,
                'dean_title_ar' => $f->dean_title_ar ?? null, 'dean_title_en' => $f->dean_title_en ?? null,
            ];
        }
        return $out;
    }

    public function show(Request $request)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->apiError('للجامعة والكلية فقط.', null, 403);
        }
        return $this->apiSuccess($this->payload($scope, $this->facultyId($scope, $request)));
    }

    public function upload(Request $request, string $kind)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->apiError('للجامعة والكلية فقط.', null, 403);
        }
        $v = Validator::make($request->all(), ['file' => 'required|file|mimes:png,jpg,jpeg|max:2048']);
        if ($v->fails()) {
            return $this->apiError($v->errors()->first(), $v->errors()->toArray(), 422);
        }
        $fid = $this->facultyId($scope, $request);
        if (!$fid) {
            return $this->apiError('اختار الكلية الأول.', null, 422);
        }
        $col = self::KINDS[$kind];
        $old = DB::table('faculties')->where('id', $fid)->value($col);
        try {
            $stored = $this->uploads->store($request->file('file'), 'branding', 'f' . $fid, 2048);
        } catch (\RuntimeException $e) {
            return $this->apiError($e->getMessage(), null, 422);
        }
        DB::table('faculties')->where('id', $fid)->update([$col => $stored['stored_path']]);
        if ($old && $old !== $stored['stored_path']) {
            $this->uploads->delete($old);
        }
        $this->auditLog->record($scope['userId'], 'faculty.doc_branding_update', 'Faculty', $fid, [$col => $old], [$col => $stored['stored_path']], $request->ip());
        return $this->apiSuccess($this->payload($scope, $fid), 'تم حفظ الصورة.');
    }

    public function remove(Request $request, string $kind)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->apiError('للجامعة والكلية فقط.', null, 403);
        }
        $fid = $this->facultyId($scope, $request);
        if (!$fid) {
            return $this->apiError('اختار الكلية الأول.', null, 422);
        }
        $col = self::KINDS[$kind];
        $old = DB::table('faculties')->where('id', $fid)->value($col);
        if ($old) {
            DB::table('faculties')->where('id', $fid)->update([$col => null]);
            $this->uploads->delete($old);
            $this->auditLog->record($scope['userId'], 'faculty.doc_branding_remove', 'Faculty', $fid, [$col => $old], null, $request->ip());
        }
        return $this->apiSuccess($this->payload($scope, $fid), 'تم حذف الصورة.');
    }

    public function saveDean(Request $request)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->apiError('للجامعة والكلية فقط.', null, 403);
        }
        $v = Validator::make($request->all(), array_fill_keys(self::DEAN, 'nullable|string|max:200'));
        if ($v->fails()) {
            return $this->apiError($v->errors()->first(), $v->errors()->toArray(), 422);
        }
        $fid = $this->facultyId($scope, $request);
        if (!$fid) {
            return $this->apiError('اختار الكلية الأول.', null, 422);
        }
        $vals = [];
        foreach (self::DEAN as $k) {
            if ($request->has($k)) {
                $t = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $request->input($k)) ?? '');
                $vals[$k] = $t === '' ? null : $t;
            }
        }
        if ($vals) {
            $before = (array) DB::table('faculties')->where('id', $fid)->first(self::DEAN);
            DB::table('faculties')->where('id', $fid)->update($vals);
            $this->auditLog->record($scope['userId'], 'faculty.doc_dean_update', 'Faculty', $fid, $before, $vals, $request->ip());
        }
        return $this->apiSuccess($this->payload($scope, $fid), 'تم حفظ بيانات العميد.');
    }
}
