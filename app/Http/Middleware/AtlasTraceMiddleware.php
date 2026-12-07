<?php

namespace App\Http\Middleware;

use App\Services\Atlas\AtlasTracer;
use Closure;
use Illuminate\Http\Request;

/**
 * Atlas trace (step 6). First in the api group so it times the whole request. Reads X-Trace-Id / X-Span-Id from the browser
 * (or makes its own), echoes the trace id back, and posts the Spans to the Collector in terminate() — after the response is sent.
 * Metadata only. Off unless ATLAS_COLLECTOR_ENABLED=true. It never changes the response except for adding X-Trace-Id.
 */
class AtlasTraceMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        $tracer = app(AtlasTracer::class);
        $tracer->beginHttp($request);
        if (!$tracer->active()) {
            return $next($request);
        }
        $start = hrtime(true);
        $response = $next($request);
        try {
            $request->attributes->set('atlas_ms', (hrtime(true) - $start) / 1e6);
            $response->headers->set('X-Trace-Id', $tracer->traceId());
        } catch (\Throwable) {
        }
        return $response;
    }

    public function terminate(Request $request, $response): void
    {
        app(AtlasTracer::class)->finishHttp($request, $response, (float) $request->attributes->get('atlas_ms', 0));
    }
}
