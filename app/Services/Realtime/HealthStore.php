<?php

namespace App\Services\Realtime;

use App\Services\Tenancy\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * خطة Pusher الاحتياطي — بند 5: تخزين قياسات الصحة على قاعدة المنصة الأم.
 *
 * مش Laravel Cache لأنه معزول لكل tenant، وإحنا محتاجين صورة واحدة للمنصة كلها.
 * record() بيجمّع في الذاكرة بس؛ الكتابة في flush() (بعد الرد / بعد كل job) عشان
 * البث ما يبطأش، وعشان ما نمسكش قفل على صف العدّاد جوه transaction.
 * ولا method هنا بترمي استثناء: المراقبة ما تكسرش المنصة.
 */
final class HealthStore
{
    public const PUBLISH = 'publish';
    public const PROBE = 'probe';

    private const AUTO_FLUSH_AT = 50;
    private const BUCKETS = 'realtime_health_buckets';
    private const STATES = 'realtime_health_states';
    private const REPORTS = 'realtime_client_reports';

    /** @var array<string,array<string,mixed>> */
    private static array $buffer = [];
    private static int $pending = 0;

    public static function record(string $provider, string $source, bool $ok, ?int $latencyMs = null, ?string $error = null): void
    {
        $b = &self::$buffer[$provider . '|' . $source];
        $b ??= [
            'ok' => 0, 'fail' => 0, 'latency_sum' => 0, 'latency_count' => 0, 'latency_max' => 0,
            'tail_fail' => 0, 'last_ok_at' => null, 'last_fail_at' => null, 'last_error' => null, 'last_latency' => null,
        ];

        if ($ok) {
            $b['ok']++;
            $b['tail_fail'] = 0;
            $b['last_ok_at'] = time();
        } else {
            $b['fail']++;
            $b['tail_fail']++;
            $b['last_fail_at'] = time();
            $b['last_error'] = self::sanitize((string) $error);
        }
        if ($latencyMs !== null) {
            $ms = max(0, $latencyMs);
            $b['latency_sum'] += $ms;
            $b['latency_count']++;
            $b['latency_max'] = max($b['latency_max'], $ms);
            $b['last_latency'] = $ms;
        }
        unset($b);

        if (++self::$pending >= self::AUTO_FLUSH_AT) {
            try {
                if (self::db()->transactionLevel() === 0) {
                    self::flush();
                }
            } catch (\Throwable $e) {
                // هنكتب في flush الجاي
            }
        }
    }

    public static function flush(): void
    {
        if (self::$buffer === []) {
            return;
        }
        $buffer = self::$buffer;
        self::$buffer = [];
        self::$pending = 0;

        try {
            $bucket = intdiv(time(), 60);
            foreach ($buffer as $key => $b) {
                [$provider, $source] = explode('|', $key, 2);
                self::writeBucket($provider, $source, $bucket, $b);
                self::writeState($provider, $source, $b);
            }
        } catch (\Throwable $e) {
            Log::debug('realtime health write failed: ' . $e->getMessage());
        }
    }

    /** مقاييس إضافية من الفحص الدوري (connections, channels, queue, load). */
    public static function saveMeta(string $provider, array $meta): void
    {
        try {
            self::db()->table(self::STATES)
                ->where('provider', $provider)->where('source', self::PROBE)
                ->update(['meta' => json_encode($meta)]);
        } catch (\Throwable $e) {
            Log::debug('realtime health meta failed: ' . $e->getMessage());
        }
    }

    /** تقرير متصفح: آخر تقرير لنفس المستخدم في نفس الدقيقة هو اللي بيتحسب (مفيش إغراق). */
    public static function clientReport(string $provider, string $reporter, bool $ok, ?int $handshakeMs, ?string $reason): void
    {
        try {
            self::db()->table(self::REPORTS)->upsert(
                [[
                    'provider'     => $provider,
                    'reporter'     => hash('sha256', $reporter),
                    'bucket'       => intdiv(time(), 60),
                    'ok'           => $ok ? 1 : 0,
                    'handshake_ms' => $handshakeMs,
                    'reason'       => $reason,
                ]],
                ['provider', 'reporter', 'bucket'],
                ['ok', 'handshake_ms', 'reason']
            );
        } catch (\Throwable $e) {
            Log::debug('realtime client report failed: ' . $e->getMessage());
        }
    }

    /** @return array{ok:int,fail:int,fail_rate_pct:?int,avg_ms:?int,max_ms:?int} */
    public static function window(string $provider, string $source, int $minutes): array
    {
        $row = null;
        try {
            $row = self::db()->table(self::BUCKETS)
                ->where('provider', $provider)->where('source', $source)
                ->where('bucket', '>', intdiv(time(), 60) - $minutes)
                ->selectRaw('SUM(ok) AS ok, SUM(fail) AS fail, SUM(latency_sum) AS ls, SUM(latency_count) AS lc, MAX(latency_max) AS lm')
                ->first();
        } catch (\Throwable $e) {
        }
        $ok = (int) ($row->ok ?? 0);
        $fail = (int) ($row->fail ?? 0);
        $count = (int) ($row->lc ?? 0);

        return [
            'ok'            => $ok,
            'fail'          => $fail,
            'fail_rate_pct' => ($ok + $fail) > 0 ? (int) round($fail * 100 / ($ok + $fail)) : null,
            'avg_ms'        => $count > 0 ? (int) round((int) $row->ls / $count) : null,
            'max_ms'        => $count > 0 ? (int) $row->lm : null,
        ];
    }

    /** @return array{reporters:int,failed:int,fail_rate_pct:?int,avg_handshake_ms:?int} */
    public static function clientWindow(string $provider, int $minutes): array
    {
        $row = null;
        try {
            $row = self::db()->table(self::REPORTS)
                ->where('provider', $provider)
                ->where('bucket', '>', intdiv(time(), 60) - $minutes)
                ->selectRaw('COUNT(DISTINCT reporter) AS total, COUNT(DISTINCT CASE WHEN ok = 0 THEN reporter END) AS failed, AVG(handshake_ms) AS hs')
                ->first();
        } catch (\Throwable $e) {
        }
        $total = (int) ($row->total ?? 0);
        $failed = (int) ($row->failed ?? 0);

        return [
            'reporters'        => $total,
            'failed'           => $failed,
            'fail_rate_pct'    => $total > 0 ? (int) round($failed * 100 / $total) : null,
            'avg_handshake_ms' => isset($row->hs) ? (int) round((float) $row->hs) : null,
        ];
    }

    /** @return array<string,mixed>|null */
    public static function state(string $provider, string $source): ?array
    {
        try {
            $row = self::db()->table(self::STATES)->where('provider', $provider)->where('source', $source)->first();
        } catch (\Throwable $e) {
            return null;
        }
        if (!$row) {
            return null;
        }
        $a = (array) $row;
        unset($a['id'], $a['provider'], $a['source']);
        $a['meta'] = json_decode((string) ($a['meta'] ?? ''), true) ?: [];

        return $a;
    }

    public static function prune(int $hours): int
    {
        try {
            $limit = intdiv(time(), 60) - max(1, $hours) * 60;

            return self::db()->table(self::BUCKETS)->where('bucket', '<', $limit)->delete()
                + self::db()->table(self::REPORTS)->where('bucket', '<', $limit)->delete();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** رسائل أخطاء Pusher ممكن يبقى فيها رابط موقّع (auth_key / auth_signature): نشيل الـ query كلها. */
    public static function sanitize(string $error): string
    {
        $error = (string) preg_replace('/\?[^\s"\'`]*/', '?…', $error);
        $error = (string) preg_replace('/(auth_[a-z]+|secret|key)=[^&\s]+/i', '$1=…', $error);

        return mb_substr($error, 0, 300);
    }

    /** للاختبارات. */
    public static function reset(): void
    {
        self::$buffer = [];
        self::$pending = 0;
    }

    private static function db(): ConnectionInterface
    {
        return DB::connection(TenantContext::centralConnection());
    }

    /** @param array<string,mixed> $b */
    private static function writeBucket(string $provider, string $source, int $bucket, array $b): void
    {
        $key = ['provider' => $provider, 'source' => $source, 'bucket' => $bucket];
        $max = (int) $b['latency_max'];
        // قيم صحيحة (int) بس جوه DB::raw — مفيش مدخلات نصية.
        $update = [
            'ok'            => DB::raw('ok + ' . (int) $b['ok']),
            'fail'          => DB::raw('fail + ' . (int) $b['fail']),
            'latency_sum'   => DB::raw('latency_sum + ' . (int) $b['latency_sum']),
            'latency_count' => DB::raw('latency_count + ' . (int) $b['latency_count']),
            'latency_max'   => DB::raw("CASE WHEN latency_max < {$max} THEN {$max} ELSE latency_max END"),
        ];

        if (self::db()->table(self::BUCKETS)->where($key)->update($update) === 0) {
            self::db()->table(self::BUCKETS)->insertOrIgnore($key);
            self::db()->table(self::BUCKETS)->where($key)->update($update);
        }
    }

    /** @param array<string,mixed> $b */
    private static function writeState(string $provider, string $source, array $b): void
    {
        $key = ['provider' => $provider, 'source' => $source];
        self::db()->table(self::STATES)->insertOrIgnore($key);

        $update = [];
        // لو حصل أي نجاح في الدفعة، العدّاد بيبدأ من آخر سلسلة فشل بعده؛ غير كده بنزوّد (atomic).
        $update['consecutive_failures'] = $b['ok'] > 0
            ? (int) $b['tail_fail']
            : DB::raw('consecutive_failures + ' . (int) $b['tail_fail']);

        if ($b['last_ok_at'] !== null) {
            $update['last_ok_at'] = $b['last_ok_at'];
        }
        if ($b['last_fail_at'] !== null) {
            $update['last_fail_at'] = $b['last_fail_at'];
            $update['last_error'] = $b['last_error'];
        }
        if ($b['last_latency'] !== null) {
            $update['last_latency_ms'] = $b['last_latency'];
        }
        if ($b['tail_fail'] > 0) {
            $update['healthy_since'] = null;
        } elseif ($b['fail'] > 0) {
            $update['healthy_since'] = time(); // اتعافى جوه نفس الدفعة
        }
        self::db()->table(self::STATES)->where($key)->update($update);

        if ($b['tail_fail'] === 0) {
            self::db()->table(self::STATES)->where($key)->whereNull('healthy_since')->update(['healthy_since' => time()]);
        }
    }
}
