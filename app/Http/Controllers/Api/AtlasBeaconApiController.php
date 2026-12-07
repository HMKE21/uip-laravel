<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Atlas\AtlasTracer;
use Illuminate\Http\Request;

/**
 * POST /api/v1/atlas/beacon — the browser side of an Atlas trace (src/lib/atlasTrace.js): for each API call, when it started,
 * how long it took and the status it got. Signed-in users only. Everything is re-checked by the Collector's allow-list; the
 * browser never talks to the Collector and never holds its secret.
 */
class AtlasBeaconApiController extends Controller
{
    public function beacon(Request $request)
    {
        $tracer = app(AtlasTracer::class);
        $items = $request->input('spans');
        if (!$tracer->enabled() || !is_array($items) || !(int) $request->attributes->get('uip_user_id')) {
            return $this->apiSuccess(['stored' => 0], 'Atlas tracing is off.');
        }
        $spans = [];
        foreach (array_slice($items, 0, 40) as $it) {
            if (!is_array($it)) {
                continue;
            }
            $method = strtoupper((string) ($it['method'] ?? ''));
            $page = isset($it['page']) && is_string($it['page']) ? $it['page'] : null;
            if ($page !== null && stripos($page, 'deen') !== false) {
                continue;   // Deen section (F6)
            }
            $status = (int) ($it['status'] ?? 0);
            $spans[] = [
                'trace_id' => (string) ($it['trace_id'] ?? ''),
                'span_id' => (string) ($it['span_id'] ?? ''),
                'parent_id' => null,
                'kind' => 'fe.request',
                'name' => $method,
                't' => (int) ($it['t'] ?? 0),
                'd' => (int) ($it['d'] ?? 0),
                'status' => $status >= 100 && $status <= 599 ? $status : null,
                'attrs' => array_filter(['method' => $method, 'page' => $page, 'net_error' => (bool) ($it['net_error'] ?? false)], fn ($v) => $v !== null),
            ];
        }
        if ($spans) {
            app()->terminating(function () use ($spans) {
                AtlasTracer::send('web', $spans);
            });
        }
        return $this->apiSuccess(['stored' => count($spans)]);
    }
}
