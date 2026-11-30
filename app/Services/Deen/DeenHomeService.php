<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\Cache;

/**
 * قسم الدين — بند 6: بيانات الرئيسية (من غير أي بيانات مستخدم ومن غير استعلام داتا بيز).
 *  - modules : إيه المتاح دلوقتي في القسم (الفرونت بيخفي/يظهر البطاقات حسبه بدل «قريبًا»).
 *  - daily   : آية اليوم وذكر اليوم، مختارين بترتيب ثابت حسب التاريخ.
 * التاريخ بييجي من الجهاز (تاريخ المستخدم المحلي) ومقيّد بـ ±2 يوم من تاريخ السيرفر.
 */
class DeenHomeService
{
    public function __construct(private DeenStore $store)
    {
    }

    /** تاريخ صالح (YYYY-MM-DD) في حدود ±2 يوم من النهارده (UTC)، وإلا تاريخ السيرفر. */
    public static function resolveDate(?string $given, ?int $now = null): string
    {
        $now ??= time();
        $today = gmdate('Y-m-d', $now);
        if ($given === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $given)) {
            return $today;
        }
        $ts = strtotime($given . ' 00:00:00 UTC');
        if ($ts === false || gmdate('Y-m-d', $ts) !== $given) {
            return $today;
        }
        $diff = abs((int) round(($ts - strtotime($today . ' 00:00:00 UTC')) / 86400));

        return $diff <= 2 ? $given : $today;
    }

    public static function dayNumber(string $date): int
    {
        return (int) floor(strtotime($date . ' 00:00:00 UTC') / 86400);
    }

    /** نسخة تتغيّر مع المحتوى والتاريخ (للـ ETag). */
    public function version(string $date): string
    {
        $cat = DeenReminderCatalog::fromConfig();
        $parts = [$date, $cat->enabled() ? '1' : '0', $cat->smart() ? '1' : '0', config('deen_audio.enabled') ? '1' : '0', config('deen_sync.enabled') ? '1' : '0'];
        foreach (DeenDomains::ALL as $d) {
            $parts[] = $this->store->domainVersion($d) . '.' . $this->store->domainReviewRev($d);
        }

        return md5(implode('|', $parts));
    }

    /** @return array<string,mixed> */
    public function payload(string $date): array
    {
        return [
            'date'    => $date,
            'modules' => $this->modules(),
            'daily'   => ['ayah' => $this->dailyAyah($date), 'dhikr' => $this->dailyDhikr($date)],
        ];
    }

    /** @return array<string,mixed> */
    public function modules(): array
    {
        $reciters = 0;
        if (config('deen_audio.enabled')) {
            foreach ((array) ($this->store->manifestOf(DeenDomains::AUDIO)['sources'] ?? []) as $s) {
                if ($this->store->sourceServable((string) ($s['key'] ?? ''))) {
                    $reciters++;
                }
            }
        }
        $adhkar = [];
        foreach ((array) ($this->store->manifestOf(DeenDomains::ADHKAR)['sources'] ?? []) as $s) {
            $k = (string) ($s['key'] ?? '');
            if ($k !== '' && $this->store->sourceServable($k)) {
                $adhkar[] = (string) ($s['code'] ?? substr($k, 6));
            }
        }
        $cat = DeenReminderCatalog::fromConfig();

        return [
            'quran'     => ['ready' => $this->store->ready(), 'available' => $this->store->ready() && $this->store->allServable(DeenQuranKeys::TEXT)],
            'audio'     => ['enabled' => (bool) config('deen_audio.enabled'), 'available' => $reciters > 0, 'reciters' => $reciters],
            'adhkar'    => ['available' => $adhkar !== [], 'codes' => $adhkar],
            'tasbih'    => ['available' => $this->tool(DeenDomains::TOOLS_TASBIH)],
            'prayer'    => ['available' => $this->tool(DeenDomains::TOOLS_PRAYER)],
            'occasions' => ['available' => $this->tool(DeenDomains::TOOLS_OCCASIONS)],
            // بند 7: الكتالوج بس (متاح بعد الاعتماد). السجل نفسه على الجهاز، ومزامنته اختيارية بموافقة حساسة منفصلة (مجموعات ibadah / goals / khatma).
            'worship'   => ['available' => $this->tool(DeenDomains::TOOLS_WORSHIP), 'sync' => (bool) config('deen_sync.enabled')],
            'reminders' => ['enabled' => $cat->enabled(), 'smart' => $cat->smart()],
            'sync'      => ['available' => (bool) config('deen_sync.enabled')],
        ];
    }

    private function tool(string $key): bool
    {
        return $this->store->domainReady(DeenDomains::TOOLS) && $this->store->sourceServable($key);
    }

    // ------------------------------------------------------------------ daily

    /** @return array{s:int,a:int,t:string,p:?int}|null */
    public function dailyAyah(string $date): ?array
    {
        if (!$this->store->ready() || !$this->store->allServable(DeenQuranKeys::TEXT)) {
            return null;
        }
        $list = [];
        foreach ((array) config('deen.daily.ayahs', []) as $pair) {
            $s = (int) ($pair[0] ?? 0);
            $a = (int) ($pair[1] ?? 0);
            $max = DeenAudioCache::ayahCount($s);
            if ($max !== null && $a >= 1 && $a <= $max) {
                $list[] = [$s, $a];
            }
        }
        if (!$list) {
            return null;
        }
        [$s, $a] = $list[self::dayNumber($date) % count($list)];
        $p = $this->store->file("quran/surah/{$s}.json");
        $j = $p ? json_decode((string) file_get_contents($p), true) : null;
        $row = is_array($j) ? ($j['data']['ayahs'][$a - 1] ?? null) : null;
        if (!is_array($row) || ($row['a'] ?? null) !== $a || trim((string) ($row['t'] ?? '')) === '') {
            return null;
        }

        return ['s' => $s, 'a' => $a, 't' => (string) $row['t'], 'p' => isset($row['p']) ? (int) $row['p'] : null];
    }

    /** @return array<string,mixed>|null */
    public function dailyDhikr(string $date): ?array
    {
        $code = null;
        foreach ((array) ($this->store->manifestOf(DeenDomains::ADHKAR)['sources'] ?? []) as $s) {
            $k = (string) ($s['key'] ?? '');
            if ($k !== '' && $this->store->sourceServable($k)) {
                $code = (string) ($s['code'] ?? substr($k, 6));
                break;
            }
        }
        if ($code === null || !DeenDomains::validCode($code)) {
            return null;
        }
        $ver = $this->store->domainVersion(DeenDomains::ADHKAR);
        $max = max(40, (int) config('deen.daily.dhikr_max_chars', 240));
        try {
            $pool = Cache::remember("deen:daily-pool:{$code}:{$ver}:{$max}", 86400, fn () => $this->pool($code, $max));
        } catch (\Throwable $e) {
            $pool = $this->pool($code, $max);
        }
        if (!$pool) {
            return null;
        }
        $pick = $pool[self::dayNumber($date) % count($pool)];

        return $pick + ['code' => $code];
    }

    /** كل الأذكار القصيرة المؤهلة (من غير تكرار نص مكرر) بترتيب ثابت. @return list<array<string,mixed>> */
    private function pool(string $code, int $max): array
    {
        $p = $this->store->file("adhkar/{$code}/bundle.json");
        $j = $p ? json_decode((string) file_get_contents($p), true) : null;
        $out = [];
        $seen = [];
        foreach ((array) ($j['data']['categories'] ?? []) as $c) {
            foreach ((array) ($c['items'] ?? []) as $it) {
                $t = (string) ($it['text'] ?? '');
                $norm = DeenStore::normalizeArabic($t);
                if ($t === '' || mb_strlen($t) > $max || isset($seen[$norm])) {
                    continue;
                }
                $seen[$norm] = true;
                $out[] = [
                    'id' => (string) ($it['id'] ?? ''), 'text' => $t, 'count' => (int) ($it['count'] ?? 1),
                    'reference' => isset($it['reference']) ? (string) $it['reference'] : null,
                    'category' => ['id' => (string) ($c['id'] ?? ''), 'title' => (string) ($c['title'] ?? '')],
                ];
            }
        }

        return $out;
    }
}
