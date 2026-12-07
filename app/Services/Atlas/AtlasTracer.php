<?php

namespace App\Services\Atlas;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Atlas trace for the current request (or the current queue job): collects Spans in memory and posts them to the Collector
 * AFTER the response is sent. Metadata only. Every public method swallows its own errors: tracing must never break the app.
 */
final class AtlasTracer
{
    private bool $active = false;
    private string $traceId = '';
    private string $rootSpanId = '';
    private ?string $parentSpanId = null;
    private float $t0 = 0.0;
    private string $source = 'laravel';
    /** @var array<int, array<string, mixed>> */
    private array $spans = [];
    /** @var array<string, array{0:int,1:float,2:float}> "op|table" => [count, ms, start ms] */
    private array $db = [];
    private int $jobStart = 0;

    public function enabled(): bool
    {
        $secret = config('atlas.secret');
        return (bool) config('atlas.enabled') && is_string($secret) && strlen($secret) >= 32;
    }

    public function active(): bool
    {
        return $this->active;
    }

    public function traceId(): string
    {
        return $this->traceId;
    }

    public function currentSpanId(): string
    {
        return $this->rootSpanId;
    }

    private function reset(): void
    {
        $this->active = false;
        $this->traceId = $this->rootSpanId = '';
        $this->parentSpanId = null;
        $this->spans = [];
        $this->db = [];
        $this->source = 'laravel';
    }

    private static function validId(mixed $v, int $len): ?string
    {
        return is_string($v) && preg_match('/^[0-9a-f]{' . $len . '}$/', $v) === 1 && trim($v, '0') !== '' ? $v : null;
    }

    public static function pseudonym(int $userId): string
    {
        return 'u_' . substr(hash_hmac('sha256', (string) $userId, (string) config('atlas.user_salt')), 0, 12);
    }

    /** Start tracing an HTTP request (called from the route middleware, so the route is already known). */
    public function beginHttp(Request $request): void
    {
        $this->reset();
        try {
            if (!$this->enabled() || $request->isMethod('OPTIONS')) {
                return;
            }
            $route = $request->route();
            $uri = $route ? ltrim((string) $route->uri(), '/') : '';
            // Deen section (F6): nothing inside it is ever recorded.
            if ($uri === '' || stripos($uri, 'deen') !== false || Str::is((array) config('atlas.skip', []), $uri)) {
                return;
            }
            $sample = (float) config('atlas.sample', 1.0);
            if ($sample < 1.0 && (mt_rand() / mt_getrandmax()) > $sample) {
                return;
            }
            $this->start(self::validId($request->header('X-Trace-Id'), 32), self::validId($request->header('X-Span-Id'), 16), 'laravel');
        } catch (\Throwable) {
            $this->reset();
        }
    }

    /** Start tracing a queue job that carries the trace of the request that dispatched it. */
    public function beginJob(?string $traceId, ?string $parentSpanId): void
    {
        $this->reset();
        try {
            if (!$this->enabled()) {
                return;
            }
            $traceId = self::validId($traceId, 32);
            if ($traceId === null && !config('atlas.trace_untraced_jobs')) {
                return;
            }
            $this->start($traceId, self::validId($parentSpanId, 16), 'worker');
            $this->jobStart = hrtime(true);
        } catch (\Throwable) {
            $this->reset();
        }
    }

    private function start(?string $traceId, ?string $parent, string $source): void
    {
        $this->traceId = $traceId ?? bin2hex(random_bytes(16));
        $this->parentSpanId = $parent;
        $this->rootSpanId = bin2hex(random_bytes(8));
        $this->t0 = microtime(true) * 1000;
        $this->source = $source;
        $this->active = true;
    }

    /** One Span under the root span. Attributes outside the Collector's allow-list are dropped there. */
    public function add(string $kind, array $attrs, float $durMs = 0.0, ?int $status = null, ?float $startMs = null): void
    {
        if (!$this->active || count($this->spans) >= (int) config('atlas.max_spans', 400)) {
            return;
        }
        try {
            $this->spans[] = [
                'trace_id' => $this->traceId,
                'span_id' => bin2hex(random_bytes(8)),
                'parent_id' => $this->rootSpanId,
                'kind' => $kind,
                't' => (int) round($startMs ?? microtime(true) * 1000),
                'd' => max(0, (int) round($durMs)),
                'status' => $status,
                'attrs' => $attrs,
            ];
        } catch (\Throwable) {
        }
    }

    /** DB::listen hook. Only the table name and the operation are kept: never the SQL text or its bindings. */
    public function db(string $sql, float $ms): void
    {
        if (!$this->active) {
            return;
        }
        foreach (self::tablesOf($sql) as [$op, $table]) {
            $k = $op . '|' . $table;
            if (!isset($this->db[$k])) {
                $this->db[$k] = [0, 0.0, microtime(true) * 1000 - $ms];
            }
            $this->db[$k][0]++;
            $this->db[$k][1] += $ms;
        }
    }

    /** @return array<int, array{0:string,1:string}> */
    private static function tablesOf(string $sql): array
    {
        $s = ltrim($sql);
        $id = '[`"\[]?([A-Za-z0-9_]+)[`"\]]?';
        $schema = '(?:[`"\[]?[A-Za-z0-9_]+[`"\]]?\.)?';
        $found = [];
        if (preg_match('/^(?:select|with)\b/i', $s)) {
            if (preg_match_all('/\b(?:from|join)\s+' . $schema . $id . '/i', $s, $m)) {
                foreach ($m[1] as $t) {
                    $found[] = ['R', $t];
                }
            }
        } elseif (preg_match('/^(?:insert|replace)\s+(?:or\s+\w+\s+|ignore\s+)?into\s+' . $schema . $id . '/i', $s, $m)) {
            $found[] = ['C', $m[1]];
        } elseif (preg_match('/^update\s+(?:or\s+\w+\s+)?' . $schema . $id . '/i', $s, $m)) {
            $found[] = ['U', $m[1]];
        } elseif (preg_match('/^delete\s+from\s+' . $schema . $id . '/i', $s, $m)) {
            $found[] = ['D', $m[1]];
        }
        $out = [];
        foreach ($found as [$op, $t]) {
            if ($t === '' || strlen($t) > 64 || ctype_digit($t) || in_array(strtolower($t), ['sqlite_master', 'sqlite_sequence', 'migrations'], true)) {
                continue;
            }
            $out[$op . '|' . $t] = [$op, $t];
        }
        return array_values($out);
    }

    private function dbSpans(): void
    {
        foreach ($this->db as $k => [$n, $ms, $start]) {
            [$op, $table] = explode('|', $k, 2);
            $this->add('db', ['table' => $table, 'op' => $op, 'n' => $n], $ms, null, $start);
        }
        $this->db = [];
    }

    /** End of an HTTP request (terminate phase, after the response is on its way). */
    public function finishHttp(Request $request, $response, float $durMs): void
    {
        if (!$this->active) {
            return;
        }
        try {
            $route = $request->route();
            $attrs = ['method' => $request->getMethod(), 'route' => '/' . ltrim((string) $route->uri(), '/')];
            $uid = (int) $request->attributes->get('uip_user_id');
            if ($uid > 0) {
                $attrs['user'] = self::pseudonym($uid);
            }
            $role = (string) $request->attributes->get('uip_role', '');
            if ($role !== '') {
                $attrs['role'] = substr($role, 0, 40);
            }
            $tenant = (int) $request->attributes->get('tenant_id');
            if ($tenant > 0) {
                $attrs['tenant'] = 't' . $tenant;
            }
            $action = (string) $route->getActionName();
            if ($action !== 'Closure' && str_contains($action, '@')) {
                [$c, $a] = explode('@', $action, 2);
                $attrs['controller'] = class_basename($c);
                $attrs['action'] = $a;
            }
            $len = $response->headers->get('Content-Length');
            if (is_numeric($len)) {
                $attrs['bytes_out'] = (int) $len;
            }
            $this->dbSpans();
            $this->spans[] = [
                'trace_id' => $this->traceId,
                'span_id' => $this->rootSpanId,
                'parent_id' => $this->parentSpanId,
                'kind' => 'http',
                't' => (int) round($this->t0),
                'd' => max(0, (int) round($durMs)),
                'status' => (int) $response->getStatusCode(),
                'attrs' => $attrs,
            ];
            $this->flush();
        } catch (\Throwable) {
        }
        $this->reset();
    }

    /** End of a queue job (called from the worker events). */
    public function finishJob(string $job, ?string $queue, int $attempt, string $outcome, ?\Throwable $e = null): void
    {
        if (!$this->active) {
            return;
        }
        try {
            if ($e !== null) {
                $this->error($e);
            }
            $this->dbSpans();
            $attrs = ['job' => $job, 'attempt' => $attempt, 'outcome' => $outcome];
            if ($queue) {
                $attrs['queue'] = $queue;
            }
            $this->spans[] = [
                'trace_id' => $this->traceId,
                'span_id' => $this->rootSpanId,
                'parent_id' => $this->parentSpanId,
                'kind' => 'job',
                't' => (int) round($this->t0),
                'd' => max(0, (int) round((hrtime(true) - $this->jobStart) / 1e6)),
                'status' => null,
                'attrs' => $attrs,
            ];
            $this->flush();
        } catch (\Throwable) {
        }
        $this->reset();
    }

    /** Exception class and file:line only. The message is never sent (it can contain data). */
    public function error(\Throwable $e): void
    {
        $file = str_replace(rtrim(base_path(), '/') . '/', '', $e->getFile());
        $this->add('error', ['cls' => get_class($e), 'file' => $file, 'line' => (int) $e->getLine()]);
    }

    private function flush(): void
    {
        foreach (array_chunk($this->spans, 400) as $chunk) {
            self::send($this->source, $chunk);
        }
        $this->spans = [];
    }

    /** Signed POST to the Collector. Short timeouts, and a 30 second pause after any failure so a stopped Collector costs nothing. */
    public static function send(string $source, array $spans): void
    {
        if (!$spans) {
            return;
        }
        $down = storage_path('framework/atlas.down');
        try {
            if (is_file($down) && @filemtime($down) > time() - 30) {
                return;
            }
            $body = json_encode(['v' => 1, 'env' => (string) config('atlas.env', 'staging'), 'source' => $source, 'spans' => $spans], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $ts = (int) round(microtime(true) * 1000);
            $sig = hash_hmac('sha256', $ts . '.' . $body, (string) config('atlas.secret'));
            $res = Http::withHeaders(['X-Atlas-Timestamp' => (string) $ts, 'X-Atlas-Signature' => $sig])
                ->withBody($body, 'application/json')
                ->connectTimeout(0.3)
                ->timeout(0.8)
                ->post(rtrim((string) config('atlas.url'), '/') . '/v1/ingest');
            if ($res->status() >= 400) {
                @touch($down);
            }
        } catch (\Throwable) {
            @touch($down);
        }
    }
}
