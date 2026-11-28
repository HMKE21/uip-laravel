<?php

namespace App\Support;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * حالة تشغيلة "AI Insights" الجارية (queued → running → مفيش).
 *
 * بتتخزن في كاش الـ DATABASE عمدًا (مش CACHE_STORE الافتراضي): الـ queue worker ممكن يبقى خدمة/حاوية تانية غير الـ API،
 * وكاش "file" مش مشترك بينهم — الواجهة كانت هتفضل شايفة "جاري التوليد" للأبد، أو العكس. قاعدة البيانات هي الحاجة الوحيدة
 * اللي الاتنين شايفينها (الـ jobs نفسها فيها).
 */
final class AiInsightsRun
{
    private const KEY = 'ai_insights_run';

    /** أقصى عمر للحالة (ثواني) — شبكة أمان لو الـ worker اتقتل ومحدّش مسحها. لازم يكون أكبر من AI_INSIGHTS_JOB_TIMEOUT. */
    public const TTL = 1200;

    private static function store(): Repository
    {
        return Cache::store('database');
    }

    /** @return array{state:string,user_id:int,queued_at:int,started_at:?int}|null */
    public static function get(): ?array
    {
        $v = self::store()->get(self::KEY);
        return is_array($v) ? $v : null;
    }

    /** بيبدأ تشغيلة جديدة. بيرجّع رقم التشغيلة (run id)، أو null = فيه تشغيلة جارية فعلًا. */
    public static function begin(int $userId): ?string
    {
        $id = bin2hex(random_bytes(8));
        $ok = self::store()->add(self::KEY, [
            'id'         => $id,
            'state'      => 'queued',
            'user_id'    => $userId,
            'queued_at'  => time(),
            'started_at' => null,
        ], self::TTL);
        return $ok ? $id : null;
    }

    /** لسه دي التشغيلة الحالية؟ false = اتلغت (أو اتمسحت/اتبدّلت بتشغيلة تانية). */
    public static function isCurrent(string $runId): bool
    {
        $cur = self::get();
        return $cur !== null && ($cur['id'] ?? null) === $runId;
    }

    /** بيمسح الحالة بس لو لسه دي التشغيلة الحالية (عشان job قديمة ماتمسحش حالة تشغيلة جديدة). */
    public static function clearIf(string $runId): void
    {
        if (self::isCurrent($runId)) {
            self::clear();
        }
    }

    public static function markRunning(): void
    {
        $cur = self::get() ?? ['user_id' => 0, 'queued_at' => time()];
        $cur['state'] = 'running';
        $cur['started_at'] = time();
        self::store()->put(self::KEY, $cur, self::TTL);
    }

    public static function clear(): void
    {
        self::store()->forget(self::KEY);
    }

    /** شكل الحالة للواجهة. */
    public static function forApi(): ?array
    {
        $cur = self::get();
        if (!$cur) {
            return null;
        }
        $since = (int) ($cur['started_at'] ?? $cur['queued_at'] ?? time());
        return [
            'state'   => $cur['state'] ?? 'queued',
            'seconds' => max(0, time() - $since),
        ];
    }
}
