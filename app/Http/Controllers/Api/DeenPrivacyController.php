<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenPrivacyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * قسم الدين — F6: الخصوصية. /api/v1/deen/privacy/*
 * كل الـ endpoints مقصورة على صاحب الحساب (user_id من uip.auth). مفيش أي طريقة لأدمن يقرأ أو يصدّر أو يمسح بيانات مستخدم تاني من هنا.
 * الردود no-store. التصدير بيرجع JSON داخل apiSuccess (الفرونت بيحوّله لملف تحميل) عشان يعدّي من نفس طبقة تشفير الردود.
 */
class DeenPrivacyController extends Controller
{
    public function __construct(private DeenPrivacyService $privacy)
    {
    }

    public function overview(Request $request): JsonResponse
    {
        return $this->apiSuccess($this->privacy->overview($this->uid($request)))->header('Cache-Control', 'no-store');
    }

    public function export(Request $request): JsonResponse
    {
        return $this->apiSuccess($this->privacy->export($this->uid($request), $request->ip()))
            ->header('Cache-Control', 'no-store, private')->header('Pragma', 'no-cache');
    }

    /**
     * POST privacy/erase {scope: worship|all, confirm: true, revoke?: bool}
     *  - worship: يمسح سجل العبادات/الأهداف/الختمات من السيرفر (revoke=true يلغي الموافقة الحساسة كمان).
     *  - all: يمسح كل بيانات القسم من السيرفر ويقفل المزامنة.
     * confirm=true إجباري (حماية من الضغط بالغلط).
     */
    public function erase(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'scope'   => 'required|string|in:worship,all',
            'confirm' => 'required|accepted',
            'revoke'  => 'sometimes|boolean',
        ]);
        if ($v->fails()) {
            return $this->apiError('Invalid input.', $v->errors()->toArray(), 422);
        }
        $uid = $this->uid($request);
        $res = $request->input('scope') === 'all'
            ? $this->privacy->eraseAll($uid, $request->ip())
            : $this->privacy->eraseWorship($uid, $request->boolean('revoke'), $request->ip());

        return $this->apiSuccess($res, 'Deleted.')->header('Cache-Control', 'no-store');
    }

    private function uid(Request $request): int
    {
        return (int) $request->attributes->get('uip_user_id');
    }
}
