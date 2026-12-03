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
        $parts = [$date, $cat->enabled() ? '1' : '0', $cat->smart() ? '1' : '0', config('deen_audio.enabled') ? '1' : '0', config('deen_sync.enabled') ? '1' : '0', config('deen_recitation.enabled') ? '1' : '0', config('deen.notification_sound', true) ? '1' : '0'];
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
            'daily'   => ['ayah' => $this->dailyAyah($date), 'dhikr' => $this->dailyDhikr($date), 'hadith' => $this->dailyHadith($date), 'quiz' => (new DeenQuizService($this->store))->daily($date)],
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
        $hadith = [];
        foreach ((array) ($this->store->manifestOf(DeenDomains::HADITH)['sources'] ?? []) as $s) {
            $k = (string) ($s['key'] ?? '');
            if ($k !== '' && $this->store->sourceServable($k)) {
                $hadith[] = (string) ($s['code'] ?? substr($k, 7));
            }
        }
        $knowledge = [];
        foreach ((array) ($this->store->manifestOf(DeenDomains::KNOWLEDGE)['sources'] ?? []) as $s) {
            $k = (string) ($s['key'] ?? '');
            if ($k !== '' && $this->store->sourceServable($k)) {
                $knowledge[] = (string) ($s['code'] ?? substr($k, 10));
            }
        }
        $guides = [];
        foreach ([DeenDomains::SEASONS, DeenDomains::LEARN, DeenDomains::QUIZ] as $d) {
            $guides[$d] = [];
            foreach ((array) ($this->store->manifestOf($d)['sources'] ?? []) as $s) {
                $k = (string) ($s['key'] ?? '');
                if ($k !== '' && $this->store->sourceServable($k)) {
                    $guides[$d][] = (string) ($s['code'] ?? substr($k, strlen($d) + 1));
                }
            }
        }
        $library = [];
        foreach ((array) ($this->store->manifestOf(DeenDomains::LIBRARY)['sources'] ?? []) as $s) {
            $k = (string) ($s['key'] ?? '');
            if ($k !== '' && $this->store->sourceServable($k)) {
                $library[] = (string) ($s['code'] ?? substr($k, 8));
            }
        }
        $recitation = [];
        if (config('deen_recitation.enabled')) {
            foreach ((array) ($this->store->manifestOf(DeenDomains::RECITATION)['sources'] ?? []) as $s) {
                $k = (string) ($s['key'] ?? '');
                if ($k !== '' && $this->store->sourceServable($k)) {
                    $recitation[] = (string) ($s['code'] ?? substr($k, 11));
                }
            }
        }
        $cat = DeenReminderCatalog::fromConfig();

        return [
            'quran'     => ['ready' => $this->store->ready(), 'available' => $this->store->ready() && $this->store->allServable(DeenQuranKeys::TEXT)],
            'audio'     => ['enabled' => (bool) config('deen_audio.enabled'), 'available' => $reciters > 0, 'reciters' => $reciters],
            'adhkar'    => ['available' => $adhkar !== [], 'codes' => $adhkar],
            // بند 8 و9: كتب الحديث المتاحة وأقسام المعرفة المتاحة (كل واحد بيتراجع لوحده).
            'hadith'    => ['available' => $hadith !== [], 'codes' => $hadith],
            'knowledge' => ['available' => $knowledge !== [], 'sections' => $knowledge],
            // بند 10 و11: أدلة المواسم (زكاة/صيام/رمضان/حج) ودروس التعلم (تجويد) ومجموعات الاختبارات المتاحة.
            'seasons'   => ['available' => $guides[DeenDomains::SEASONS] !== [], 'codes' => $guides[DeenDomains::SEASONS]],
            'learn'     => ['available' => $guides[DeenDomains::LEARN] !== [], 'codes' => $guides[DeenDomains::LEARN]],
            'quiz'      => ['available' => $guides[DeenDomains::QUIZ] !== [], 'sets' => $guides[DeenDomains::QUIZ]],
            // بند 12: رفوف المكتبة المتاحة (books / audio / radio) — كل رف بيتراجع لوحده.
            'library'   => ['available' => $library !== [], 'shelves' => $library],
            // بند 13: مساعد التسميع والحفظ — متاح لما يكون فيه موديل معتمد (بيشتغل على الجهاز).
            'recitation' => ['available' => $recitation !== [] && $this->store->ready(), 'models' => $recitation],
            'tasbih'    => ['available' => $this->tool(DeenDomains::TOOLS_TASBIH)],
            'prayer'    => ['available' => $this->tool(DeenDomains::TOOLS_PRAYER)],
            'occasions' => ['available' => $this->tool(DeenDomains::TOOLS_OCCASIONS)],
            // بند 7: الكتالوج بس (متاح بعد الاعتماد). السجل نفسه على الجهاز، ومزامنته اختيارية بموافقة حساسة منفصلة (مجموعات ibadah / goals / khatma).
            'worship'   => ['available' => $this->tool(DeenDomains::TOOLS_WORSHIP), 'sync' => (bool) config('deen_sync.enabled')],
            'reminders' => ['enabled' => $cat->enabled(), 'smart' => $cat->smart()],
            'sync'      => ['available' => (bool) config('deen_sync.enabled')],
            'sounds'    => ['notifications' => (bool) config('deen.notification_sound', true)],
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
            $pool = Cache::remember("deen:daily-pool:v3:{$code}:{$ver}:{$max}", 86400, fn () => $this->pool($code, $max));
        } catch (\Throwable $e) {
            $pool = $this->pool($code, $max);
        }
        if (!$pool) {
            return null;
        }
        $pick = $pool[self::dayNumber($date) % count($pool)];

        return $pick + ['code' => $code];
    }

    /**
     * حديث اليوم: بترتيب ثابت حسب التاريخ من أول كتاب متاح في deen.hadith.daily.collections، وبس الأحاديث القصيرة اللي درجتها
     * من الدرجات المسموحة (الافتراضي صحيح). الدرجة بتتعرض زي ما هي في الكتاب (مع scope)، ومفيش حديث من غير درجة بيتختار.
     * @return array<string,mixed>|null
     */
    public function dailyHadith(string $date): ?array
    {
        $cfg = (array) config('deen.hadith.daily', []);
        $code = null;
        foreach ((array) ($cfg['collections'] ?? []) as $c) {
            $c = (string) $c;
            if (DeenDomains::validCode($c) && $this->store->sourceServable(DeenDomains::hadithKey($c)) && $this->store->file("hadith/{$c}/index.json")) {
                $code = $c;
                break;
            }
        }
        if ($code === null) {
            return null;
        }
        $ver = $this->store->domainVersion(DeenDomains::HADITH) . '.' . $this->store->domainReviewRev(DeenDomains::HADITH);
        $max = max(80, (int) ($cfg['max_chars'] ?? 400));
        $grades = array_values(array_filter((array) ($cfg['grades'] ?? ['sahih']), 'is_string'));
        try {
            $pool = Cache::remember("deen:daily-hadith:{$code}:{$ver}:{$max}:" . implode(',', $grades), 86400, fn () => $this->hadithPool($code, $max, $grades));
        } catch (\Throwable $e) {
            $pool = $this->hadithPool($code, $max, $grades);
        }
        if (!$pool) {
            return null;
        }
        [$b, $n] = $pool[self::dayNumber($date) % count($pool)];
        $p = $this->store->file("hadith/{$code}/book/{$b}.json");
        $j = $p ? json_decode((string) file_get_contents($p), true) : null;
        foreach ((array) ($j['data']['hadiths'] ?? []) as $h) {
            if ((string) ($h['n'] ?? '') === $n) {
                return ['code' => $code, 'book' => (int) $b, 'book_title' => (string) ($j['data']['book']['title'] ?? ''), 'hadith' => $h];
            }
        }

        return null;
    }

    /** @param list<string> $grades @return list<array{0:int,1:string}> [رقم الكتاب، رقم الحديث] بترتيب ثابت. */
    private function hadithPool(string $code, int $max, array $grades): array
    {
        $idx = $this->store->file("hadith/{$code}/index.json");
        $ij = $idx ? json_decode((string) file_get_contents($idx), true) : null;
        $out = [];
        foreach ((array) ($ij['data']['books'] ?? []) as $b) {
            $i = (int) ($b['i'] ?? 0);
            $p = $i > 0 ? $this->store->file("hadith/{$code}/book/{$i}.json") : null;
            $j = $p ? json_decode((string) file_get_contents($p), true) : null;
            foreach ((array) ($j['data']['hadiths'] ?? []) as $h) {
                if (in_array($h['g']['k'] ?? '', $grades, true) && mb_strlen((string) ($h['t'] ?? '')) <= $max) {
                    $out[] = [$i, (string) $h['n']];
                }
            }
            if (count($out) >= 2000) {
                break;
            }
        }

        return $out;
    }

    /** كل الأذكار القصيرة المؤهلة (من غير تكرار نص مكرر) بترتيب ثابت. @return list<array<string,mixed>> */
    private function pool(string $code, int $max): array
    {
        $p = $this->store->file("adhkar/{$code}/bundle.json");
        $j = $p ? json_decode((string) file_get_contents($p), true) : null;
        $out = [];
        $seen = [];
        $cats = array_values(array_filter((array) ($j['data']['categories'] ?? []), 'is_array'));
        // "Dhikr of the day" is taken only from the everyday adhkar (morning/evening, sleep, waking, after prayer, istighfar, tasbih, salawat…):
        // the situational duas (prostration of recitation, entering the toilet, funerals, travel…) are not a dhikr for every day.
        $prefixes = array_values(array_filter(array_map(
            static fn ($x) => DeenStore::normalizeArabic((string) $x),
            (array) config('deen.daily.dhikr_categories', []),
        )));
        if ($prefixes) {
            $picked = array_values(array_filter($cats, static function ($c) use ($prefixes) {
                $title = DeenStore::normalizeArabic((string) ($c['title'] ?? ''));
                foreach ($prefixes as $pre) {
                    if (str_starts_with($title, $pre)) {
                        return true;
                    }
                }

                return false;
            }));
            if ($picked) {
                $cats = $picked;
            }
        }
        foreach ($cats as $c) {
            foreach ((array) ($c['items'] ?? []) as $it) {
                $t = self::cleanDhikrText((string) ($it['text'] ?? ''));
                $norm = DeenStore::normalizeArabic($t);
                if ($t === '' || mb_strlen($t) > $max || isset($seen[$norm]) || !self::isRealDhikr($t, $norm, (string) ($c['title'] ?? ''))) {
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

    /**
     * Some adhkar files contain heading rows such as ((الأذان)) or a bare name of a section, and whole categories that are not adhkar
     * to recite (the call to prayer, the iqama). Those must never be shown as "dhikr of the day".
     */
    private static function isRealDhikr(string $text, string $norm, string $category): bool
    {
        $bare = trim(preg_replace('/^[\s\(\)\[\]\{\}«»"\'.،:؛\-–—]+|[\s\(\)\[\]\{\}«»"\'.،:؛\-–—]+$/u', '', $text) ?? $text);
        $words = preg_split('/\s+/u', DeenStore::normalizeArabic($bare), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($words) < 3 || mb_strlen($bare) < 14) {
            return false;
        }
        $title = DeenStore::normalizeArabic($category);
        foreach (['الاذان', 'الاقامه', 'اذان', 'اقامه'] as $bad) {
            if ($title === $bad || str_starts_with($title, $bad . ' ')) {
                return false;
            }
        }

        return true;
    }

    /** The source wraps many texts as ((...)). — drop that wrapper (only when it wraps the whole text), keep the wording as it is. */
    public static function cleanDhikrText(string $t): string
    {
        $t = trim($t);
        if (preg_match('/^\(\((.+)\)\)\s*[.،]?$/us', $t, $m) && !str_contains($m[1], '((') && !str_contains($m[1], '))')) {
            return trim($m[1]);
        }

        return $t;
    }
}
