<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogService;
use App\Services\Deen\DeenMaintenance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * قسم الدين — بند 5: المراقبة والصيانة. /api/v1/deen/admin/maintenance/*
 *
 * القراءة (status / alerts): deen.manage أو deen.review. التنفيذ (مسح الكاش، تنظيف كاش الصوت): deen.manage (محدّدة على الـ routes).
 * مفيش notReady() هنا: الخدمة بتفحص كل جزء لوحده وبترجّع ready=false بدل ما الصفحة تقع، لأن المراقبة لازم تشتغل حتى لو الجداول ناقصة.
 */
class DeenMaintenanceController extends Controller
{
    public function __construct(private DeenMaintenance $maintenance, private AuditLogService $audit)
    {
    }

    private function actor(Request $request): ?int
    {
        return (int) $request->attributes->get('uip_user_id') ?: null;
    }

    /** GET maintenance — الحالة الكاملة + التنبيهات. */
    public function status(Request $request): JsonResponse
    {
        return $this->apiSuccess($this->maintenance->status())->header('Cache-Control', 'no-store');
    }

    /** GET maintenance/alerts — التنبيهات بس (للشارة في الشاشة الرئيسية). */
    public function alerts(Request $request): JsonResponse
    {
        return $this->apiSuccess($this->maintenance->alerts())->header('Cache-Control', 'no-store');
    }

    /** POST maintenance/clear-cache  {scope: settings|store|daily|all} */
    public function clearCache(Request $request): JsonResponse
    {
        $scope = $request->input('scope', 'all');
        if (!is_string($scope) || !in_array($scope, DeenMaintenance::CLEAR_SCOPES, true)) {
            return $this->apiError('Unknown cache scope.', ['code' => 'invalid_scope', 'allowed' => DeenMaintenance::CLEAR_SCOPES], 422);
        }
        $res = $this->maintenance->clear($scope);
        $this->audit->record($this->actor($request), 'deen.maintenance.clear_cache', 'deen_maintenance', null, null, ['scope' => $scope, 'cleared' => $res['cleared']], $request->ip());

        return $this->apiSuccess($res, 'OK')->header('Cache-Control', 'no-store');
    }

    /** POST maintenance/prune-audio — تنظيف كاش الصوت لحد السقف المضبوط (deen_audio.cache_max_mb). */
    public function pruneAudio(Request $request): JsonResponse
    {
        $limitMb = (int) config('deen_audio.cache_max_mb', 0);
        if ($limitMb <= 0) {
            return $this->apiError('Audio cache has no size limit configured.', ['code' => 'no_limit'], 422);
        }
        $deleted = $this->maintenance->pruneAudio();
        $this->audit->record($this->actor($request), 'deen.maintenance.prune_audio', 'deen_maintenance', null, null, ['deleted' => $deleted, 'limit_mb' => $limitMb], $request->ip());

        return $this->apiSuccess(['deleted' => $deleted, 'limit_mb' => $limitMb, 'cache' => $this->maintenance->cache()['audio']], 'OK')->header('Cache-Control', 'no-store');
    }
}
