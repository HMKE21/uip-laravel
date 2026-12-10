<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenComplaintService;
use App\Services\Deen\DeenReviewException;
use App\Support\SafeFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/**
 * قسم الدين — الشكاوى والبلاغات (جهة الأدمن). /api/v1/deen/admin/complaints/*
 * كل الـ routes تحت deen.manage أو deen.review (أي واحدة تكفي). كل إجراء بيتسجل في audit_logs (deen.complaints.*).
 */
class DeenComplaintAdminController extends Controller
{
    public function __construct(private DeenComplaintService $complaints)
    {
    }

    private function uid(Request $request): int
    {
        return (int) $request->attributes->get('uip_user_id');
    }

    private function run(callable $fn, string $message = 'OK', int $status = 200): JsonResponse
    {
        try {
            return $this->apiSuccess($fn(), $message, $status)->header('Cache-Control', 'no-store');
        } catch (DeenReviewException $e) {
            return $this->apiError($e->getMessage(), ['code' => $e->errorCode], $e->httpStatus);
        }
    }

    private function invalid(\Illuminate\Contracts\Validation\Validator $v): JsonResponse
    {
        return $this->apiError($v->errors()->first(), $v->errors()->toArray(), 422);
    }

    public function meta(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->complaints->meta() + ['canned_replies' => (array) config('deen_complaints.canned_replies', []), 'admins' => $this->complaints->adminOptions()]);
    }

    /** GET / — صندوق الوارد. فلاتر: status (open|closed|<status>)، priority، template، assigned (me|none|<id>)، overdue=1، unread=1، q، page، per_page. */
    public function index(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'status' => 'nullable|string|max:16', 'priority' => 'nullable|string|in:normal,urgent', 'template' => 'nullable|string|max:32', 'scope' => 'nullable|string|in:deen,platform',
            'assigned' => 'nullable|string|max:12', 'overdue' => 'nullable|boolean', 'unread' => 'nullable|boolean', 'q' => 'nullable|string|max:120',
            'page' => 'nullable|integer|min:1|max:10000', 'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->complaints->list($request->query(), $this->uid($request)));
    }

    /** GET /stats — أرقام اللوحة (خفيفة، تنفع للـ badge والتحديث اللحظي). */
    public function stats(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->complaints->stats(in_array($request->query('scope'), ['deen', 'platform'], true) ? (string) $request->query('scope') : null));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->run(fn () => $this->complaints->show($id));
    }

    /** PATCH /{id} — status و/أو priority و/أو assigned_to (null لإلغاء التعيين). */
    public function update(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'status' => 'sometimes|string|max:16', 'priority' => 'sometimes|string|in:normal,urgent', 'assigned_to' => 'sometimes|nullable|integer|min:1',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->complaints->update($id, $this->uid($request), $request->only(['status', 'priority', 'assigned_to'])), 'Updated');
    }

    /** POST /{id}/replies — visibility: public (يظهر للمشتكي) | internal (ملاحظة للأدمن). set_status اختياري يتطبّق مع الرد (مثلاً needs_info أو resolved). */
    public function reply(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'body' => 'required|string|max:20000', 'visibility' => 'nullable|string|in:public,internal', 'set_status' => 'nullable|string|max:16',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        return $this->run(fn () => $this->complaints->reply($id, $this->uid($request), (string) $request->input('body'), (string) $request->input('visibility', 'public'), $request->input('set_status')), 'Replied', 201);
    }

    /**
     * GET /{id}/attachments/{aid} — الصور والفيديو inline (بيدعم Range للفيديو)، والباقي (PDF/نص) تنزيل. ?download=1 يجبر التنزيل.
     * الملفات على disk خاص ومبتتقدّمش غير من هنا (للأدمن فقط) عن طريق SafeFile.
     */
    public function attachment(Request $request, int $id, int $aid)
    {
        $a = $this->complaints->attachment($id, $aid);
        if (!$a) {
            return $this->apiError('المرفق غير موجود.', ['code' => 'not_found'], 404);
        }
        $path = Storage::disk('local')->path($a->path);
        $headers = [
            'Content-Type'            => $a->mime,
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control'           => 'private, no-store',
        ];
        $inline = in_array($a->kind, ['image', 'video'], true) && !$request->boolean('download');
        $safeName = preg_replace('/[^\p{L}\p{N}._ -]/u', '_', (string) $a->original_name) ?: 'file';
        if ($inline) {
            $headers['Content-Disposition'] = 'inline; filename="' . addcslashes($safeName, '"\\') . '"';

            return SafeFile::inline($path, $headers);
        }

        return SafeFile::download($path, $safeName, $headers);
    }
}
