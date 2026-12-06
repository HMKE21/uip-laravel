<?php

namespace App\Services\Comms;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * UIPE Communication Gateway — البند 5: عدّاد التكلفة.
 *
 * سعر الشريحة بيتحدد من جدول comm_rates (الأدمن يضبطه)، بالأولوية: (مزوّد + دولة) ← (مزوّد + أي دولة) ← (أي مزوّد + دولة) ← (أي مزوّد + أي دولة).
 * التكلفة بتتسجّل على الرسالة لما المزوّد يقبلها (status = sent)، = عدد الشرايح × سعر الشريحة. مفيش سعر = 0.
 * الوحدة المخزّنة micro (1e-6 من العملة) عشان نتجنب الكسور العشرية. المبالغ دي تقدير للمنصة وليست فاتورة المزوّد.
 */
class CommCostService
{
    private const CACHE_KEY = 'comm_rates:v1';
    private const CACHE_TTL = 60;

    /** @return array<int,array{driver:string,country:string,micro:int,currency:string}> */
    private function table(): array
    {
        try {
            return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, fn () => DB::table('comm_rates')->get()
                ->map(fn ($r) => ['driver' => (string) $r->driver, 'country' => (string) $r->country, 'micro' => (int) $r->segment_cost_micro, 'currency' => (string) $r->currency])->all());
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array{micro:int,currency:?string} سعر الشريحة. */
    public function rate(?string $driver, ?string $country): array
    {
        $rows = $this->table();
        foreach ([[$driver, $country], [$driver, '*'], ['*', $country], ['*', '*']] as [$d, $c]) {
            if ($d === null || $c === null || $d === '' || $c === '') {
                continue;
            }
            foreach ($rows as $r) {
                if ($r['driver'] === $d && $r['country'] === $c) {
                    return ['micro' => $r['micro'], 'currency' => $r['currency']];
                }
            }
        }

        return ['micro' => 0, 'currency' => null];
    }

    /** @return array{micro:int,currency:?string} إجمالي تكلفة رسالة. */
    public function estimate(?string $driver, ?string $country, int $segments): array
    {
        $r = $this->rate($driver, $country);

        return ['micro' => $r['micro'] * max(0, $segments), 'currency' => $r['micro'] > 0 ? $r['currency'] : null];
    }

    /** @return array<int,array<string,mixed>> */
    public function list(): array
    {
        return DB::table('comm_rates')->orderBy('driver')->orderBy('country')->get()->map(fn ($r) => [
            'id' => (int) $r->id, 'driver' => $r->driver, 'country' => $r->country,
            'per_segment' => self::fromMicro((int) $r->segment_cost_micro), 'currency' => $r->currency, 'updated_at' => $r->updated_at,
        ])->all();
    }

    /** @return array{ok:bool,error:?string} */
    public function save(?string $driver, ?string $country, mixed $perSegment, string $currency, ?int $byUserId): array
    {
        $driver = trim((string) $driver) ?: '*';
        $country = ltrim(trim((string) $country), '+') ?: '*';
        if ($driver !== '*' && !array_key_exists($driver, app(CommConfigService::class)->drivers())) {
            return ['ok' => false, 'error' => 'Unknown driver.'];
        }
        if ($country !== '*' && preg_match('/^\d{1,4}$/', $country) !== 1) {
            return ['ok' => false, 'error' => 'Country must be a calling code (digits, e.g. 20) or empty for any.'];
        }
        $currency = strtoupper(trim($currency));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            return ['ok' => false, 'error' => 'Currency must be a 3-letter code (e.g. USD, EGP).'];
        }
        if (!is_numeric($perSegment) || (float) $perSegment < 0 || (float) $perSegment > 1000) {
            return ['ok' => false, 'error' => 'per_segment must be a number between 0 and 1000.'];
        }
        $micro = (int) round((float) $perSegment * 1_000_000);
        $now = now();
        $exists = DB::table('comm_rates')->where('driver', $driver)->where('country', $country)->exists();
        if ($exists) {
            DB::table('comm_rates')->where('driver', $driver)->where('country', $country)
                ->update(['segment_cost_micro' => $micro, 'currency' => $currency, 'updated_by_user_id' => $byUserId, 'updated_at' => $now]);
        } else {
            DB::table('comm_rates')->insert(['driver' => $driver, 'country' => $country, 'segment_cost_micro' => $micro, 'currency' => $currency, 'updated_by_user_id' => $byUserId, 'created_at' => $now, 'updated_at' => $now]);
        }
        Cache::forget(self::CACHE_KEY);

        return ['ok' => true, 'error' => null];
    }

    public function remove(int $id): bool
    {
        $n = DB::table('comm_rates')->where('id', $id)->delete();
        Cache::forget(self::CACHE_KEY);

        return $n > 0;
    }

    public static function fromMicro(int $micro): string
    {
        return rtrim(rtrim(number_format($micro / 1_000_000, 6, '.', ''), '0'), '.') ?: '0';
    }
}
