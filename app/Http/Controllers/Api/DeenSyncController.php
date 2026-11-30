<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenSyncException;
use App\Services\Deen\DeenSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * قسم الدين — F5: مزامنة بيانات المستخدم بين أجهزته. /api/v1/deen/sync/*
 * كل الـ endpoints مقصورة على صاحب الحساب (user_id من uip.auth) ومفيش أي طريقة لقراءة بيانات مستخدم تاني، حتى للأدمن.
 * أكواد الأخطاء: sync_unavailable (503) | sync_disabled (403) | no_changes / too_many_changes (422) | validation (422).
 */
class DeenSyncController extends Controller
{
    public function __construct(private DeenSyncService $sync)
    {
    }

    public function status(Request $request): JsonResponse
    {
        return $this->apiSuccess($this->sync->status($this->uid($request)))->header('Cache-Control', 'no-store');
    }

    public function settings(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), ['enabled' => 'required|boolean', 'sensitive' => 'sometimes|boolean']);
        if ($v->fails()) {
            return $this->apiError('Invalid input.', $v->errors()->toArray(), 422);
        }

        return $this->run(fn () => $this->apiSuccess($this->sync->settings(
            $this->uid($request), $request->boolean('enabled'), $request->boolean('sensitive'), $request->ip()
        )));
    }

    public function changes(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), ['since' => 'sometimes|integer|min:0', 'limit' => 'sometimes|integer|min:1|max:1000', 'collections' => 'sometimes|string|max:200']);
        if ($v->fails()) {
            return $this->apiError('Invalid input.', $v->errors()->toArray(), 422);
        }
        $only = $request->query('collections') ? array_values(array_filter(array_map('trim', explode(',', (string) $request->query('collections'))))) : null;

        return $this->run(fn () => $this->apiSuccess($this->sync->changes(
            $this->uid($request), (int) $request->query('since', 0), $request->query('limit') !== null ? (int) $request->query('limit') : null, $only
        ))->header('Cache-Control', 'no-store'));
    }

    public function push(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), ['device_id' => 'sometimes|nullable|string|max:64', 'changes' => 'required|array']);
        if ($v->fails()) {
            return $this->apiError('Invalid input.', $v->errors()->toArray(), 422);
        }

        return $this->run(fn () => $this->apiSuccess($this->sync->push(
            $this->uid($request), $request->input('device_id'), (array) $request->input('changes')
        )));
    }

    /** يمسح كل نسخة السيرفر ويقفل المزامنة. */
    public function wipe(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->apiSuccess($this->sync->wipe($this->uid($request), $request->ip()), 'Server copy deleted.'));
    }

    private function uid(Request $request): int
    {
        return (int) $request->attributes->get('uip_user_id');
    }

    private function run(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (DeenSyncException $e) {
            return $this->apiError($e->getMessage(), ['code' => $e->errorCode], $e->status);
        }
    }
}
