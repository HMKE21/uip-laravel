<?php

namespace App\Services\Realtime;

use App\Services\Tenancy\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * خطة Pusher الاحتياطي — بند 6: تخزين حالة الـ failover على قاعدة المنصة الأم.
 *
 * مش Laravel Cache: الـ cache معزول لكل tenant، وإحنا محتاجين مزوّد نشط واحد للمنصة كلها.
 * القراءة (active) بتتكرر مع كل broadcast، فبتتحفظ في ذاكرة الـ process مدة قصيرة (realtime.failover.state_ttl).
 * ولا method هنا بترمي استثناء: لو القاعدة وقعت بنرجع للـ primary (active = null) والمنصة تكمّل.
 */
final class FailoverStore
{
    private const STATE = 'realtime_failover_state';
    private const EVENTS = 'realtime_failover_events';
    private const ROW = 1;

    /** @var array<string,mixed>|null */
    private static ?array $memo = null;
    private static int $loadedAt = 0;

    /**
     * @return array{active:?string,changed_at:int,forced:?string,forced_by:?int,forced_at:?int,last_reason:?string,evaluated_at:int}
     */
    public static function state(bool $fresh = false): array
    {
        $ttl = max(0, (int) config('realtime.failover.state_ttl', 3));
        if (!$fresh && self::$memo !== null && (time() - self::$loadedAt) < $ttl) {
            return self::$memo;
        }

        $state = self::defaults();
        try {
            $row = self::db()->table(self::STATE)->where('id', self::ROW)->first();
            if ($row) {
                $state = self::normalize((array) $row);
            }
        } catch (\Throwable $e) {
            Log::debug('realtime failover state unavailable: ' . $e->getMessage());
            // نسخة قديمة أحسن من الرجوع المفاجئ للـ primary أثناء عطل لحظي في القاعدة.
            $state = self::$memo ?? $state;
        }
        self::$loadedAt = time();

        return self::$memo = $state;
    }

    /** المزوّد النشط في وضع auto (null = استخدم الـ primary). */
    public static function active(): ?string
    {
        $a = self::state()['active'];

        return in_array($a, RealtimeManager::PROVIDERS, true) ? $a : null;
    }

    /**
     * تنفيذ قرار تحت قفل صف الحالة (transaction + lockForUpdate) عشان عمليتين متزامنتين
     * (الـ scheduler + زرار الأدمن) ماياخدوش قرارين متعارضين.
     *
     * $fn بتاخد الحالة الحالية وبترجع:
     *   ['state' => array|null  حقول تتحدّث في صف الحالة,
     *    'event' => array|null  حدث تبديل يتسجّل (from, to, source, reason, actor_id, snapshot)]
     * والنتيجة: الحالة بعد التنفيذ، أو null لو حصل خطأ.
     *
     * @param callable(array<string,mixed>):array{state?:?array<string,mixed>,event?:?array<string,mixed>} $fn
     * @return array<string,mixed>|null
     */
    public static function apply(callable $fn): ?array
    {
        try {
            $db = self::db();
            $db->table(self::STATE)->insertOrIgnore(['id' => self::ROW, 'changed_at' => 0, 'evaluated_at' => 0]);

            $result = $db->transaction(function () use ($db, $fn) {
                $row = $db->table(self::STATE)->where('id', self::ROW)->lockForUpdate()->first();
                $current = $row ? self::normalize((array) $row) : self::defaults();

                $out = $fn($current);

                if (!empty($out['state'])) {
                    $db->table(self::STATE)->where('id', self::ROW)->update($out['state']);
                }
                if (!empty($out['event'])) {
                    self::insertEvent($db, $out['event']);
                }

                $fresh = $db->table(self::STATE)->where('id', self::ROW)->first();

                return $fresh ? self::normalize((array) $fresh) : $current;
            });
        } catch (\Throwable $e) {
            Log::warning('realtime failover apply failed: ' . $e->getMessage());

            return null;
        }

        self::$memo = $result;
        self::$loadedAt = time();

        return $result;
    }

    /**
     * آخر أحداث التبديل (الأحدث أولاً) — للوحة الأدمن.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function events(int $limit = 50): array
    {
        try {
            return self::db()->table(self::EVENTS)
                ->orderByDesc('id')
                ->limit(max(1, min(500, $limit)))
                ->get()
                ->map(function ($r) {
                    $a = (array) $r;
                    $a['snapshot'] = json_decode((string) ($a['snapshot'] ?? ''), true) ?: [];

                    return $a;
                })
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function pruneEvents(int $keepDays = 90): int
    {
        try {
            return self::db()->table(self::EVENTS)->where('created_at', '<', time() - max(1, $keepDays) * 86400)->delete();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** للاختبارات + بعد أي تعديل خارجي. */
    public static function forget(): void
    {
        self::$memo = null;
        self::$loadedAt = 0;
    }

    /** @return array{active:?string,changed_at:int,forced:?string,forced_by:?int,forced_at:?int,last_reason:?string,evaluated_at:int} */
    private static function defaults(): array
    {
        return ['active' => null, 'changed_at' => 0, 'forced' => null, 'forced_by' => null, 'forced_at' => null, 'last_reason' => null, 'evaluated_at' => 0];
    }

    /**
     * @param array<string,mixed> $row
     * @return array{active:?string,changed_at:int,forced:?string,forced_by:?int,forced_at:?int,last_reason:?string,evaluated_at:int}
     */
    private static function normalize(array $row): array
    {
        $provider = static fn ($v): ?string => in_array($v, RealtimeManager::PROVIDERS, true) ? (string) $v : null;

        return [
            'active'       => $provider($row['active'] ?? null),
            'changed_at'   => (int) ($row['changed_at'] ?? 0),
            'forced'       => $provider($row['forced'] ?? null),
            'forced_by'    => isset($row['forced_by']) ? (int) $row['forced_by'] : null,
            'forced_at'    => isset($row['forced_at']) ? (int) $row['forced_at'] : null,
            'last_reason'  => isset($row['last_reason']) ? (string) $row['last_reason'] : null,
            'evaluated_at' => (int) ($row['evaluated_at'] ?? 0),
        ];
    }

    /** @param array<string,mixed> $e */
    private static function insertEvent(ConnectionInterface $db, array $e): void
    {
        $db->table(self::EVENTS)->insert([
            'from_provider' => $e['from'] ?? null,
            'to_provider'   => (string) $e['to'],
            'source'        => (string) ($e['source'] ?? 'auto'),
            'reason'        => mb_substr((string) ($e['reason'] ?? ''), 0, 80),
            'actor_id'      => $e['actor_id'] ?? null,
            // الـ snapshot أرقام وحالات بس — مفيش مفاتيح ولا secrets ولا رسائل خطأ خام.
            'snapshot'      => json_encode($e['snapshot'] ?? [], JSON_UNESCAPED_UNICODE),
            'created_at'    => time(),
        ]);
    }

    private static function db(): ConnectionInterface
    {
        return DB::connection(TenantContext::centralConnection());
    }
}
