<?php

namespace App\Services\Deen;

use RuntimeException;

/**
 * قسم الدين — بند 12: التحقق من محتوى المكتبة الإسلامية (كتب / صوتيات / إذاعات). من غير IO ولا لارافيل، فبيتختبر لوحده.
 *
 * كتاب:   {id, title_ar, author_ar, category, summary, kind: text|link, license?, sources?, links?, chapters?, lang?, year_h?, tags?, order?}
 *           text = نص كامل بفصول (نفس فقرات الأدلة: p h list note ayah hadith table ex) — لازم license + مرجع/طبعة واحد على الأقل.
 *           link = كتاب مرجعي بروابط خارجية فقط (https) — لازم رابط واحد على الأقل، ومفيش نص بيتخزّن عندنا.
 * سلسلة:  {id, title_ar, speaker_ar, category, summary, license, source_url, episodes:[{title_ar, url, seconds?, format?}], downloadable?}
 * إذاعة:  {id, name_ar, category, operator, stream_url, format?, country?, lang?, website?}
 *
 * قاعدة الروابط: https فقط، من غير بيانات دخول، والمضيف لازم يكون اسم نطاق عام (مش IP ولا localhost ولا .local/.internal).
 * قاعدة الإسناد: مفيش كتاب نصي من غير ترخيص ومرجع، ومفيش صوتية من غير ترخيص ورابط مصدرها.
 */
final class LibraryNormalizer
{
    public const BOOK_KINDS = ['text', 'link'];
    public const LINK_FORMATS = ['pdf', 'html', 'epub', 'doc', 'audio', 'other'];
    public const AUDIO_FORMATS = ['mp3', 'm4a', 'ogg'];
    public const RADIO_FORMATS = ['mp3', 'aac', 'hls', 'ogg'];

    /**
     * @param mixed $raw قائمة كتب
     * @param array<string,mixed> $cats تصنيفات مسموحة [id => …]
     * @param array{max_books?:int,max_chapters?:int,max_blocks?:int,max_links?:int} $opt
     * @param callable|null $ayahCount fn(int $surah): ?int
     * @return list<array<string,mixed>> كل كتاب فيه chapters (للنصي) — الفهرس الخفيف بيتعمل في الـ builder
     */
    public static function books(mixed $raw, array $cats, array $opt = [], ?callable $ayahCount = null): array
    {
        $max = (int) ($opt['max_books'] ?? 300);
        $items = self::list($raw, $max, 'books');
        $errors = [];
        $out = [];
        $seen = [];
        foreach ($items as $i => $b) {
            $w = "books[{$i}]";
            $err = function (string $m) use (&$errors, $w) {
                $errors[] = "{$w}: {$m}";
            };
            if (!is_array($b)) {
                $err('must be an object');
                continue;
            }
            $before = count($errors);
            $id = self::id($b['id'] ?? '', $seen, $err);
            $title = self::str($b['title_ar'] ?? '', 200);
            $author = self::str($b['author_ar'] ?? '', 200);
            $summary = self::str($b['summary'] ?? '', 600);
            $cat = (string) ($b['category'] ?? '');
            $kind = (string) ($b['kind'] ?? 'text');
            foreach (['title_ar' => $title, 'author_ar' => $author, 'summary' => $summary] as $k => $v) {
                if ($v === '') {
                    $err("{$k} is required");
                }
            }
            if (!isset($cats[$cat])) {
                $err("unknown category '{$cat}'");
            }
            if (!in_array($kind, self::BOOK_KINDS, true)) {
                $err("kind must be one of " . implode('|', self::BOOK_KINDS));
            }
            $links = self::links($b['links'] ?? [], (int) ($opt['max_links'] ?? 6), $w, $errors);
            $sources = GuideNormalizer::sourceList($b['sources'] ?? []);
            $license = self::str($b['license'] ?? '', 190);
            $chapters = [];
            if ($kind === 'text') {
                if ($license === '') {
                    $err('license is required for a text book');
                }
                if (!$sources) {
                    $err('at least one source/edition is required for a text book');
                }
                try {
                    $chapters = GuideNormalizer::sections($b['chapters'] ?? null, [
                        'require_sources' => false,
                        'max_sections'    => (int) ($opt['max_chapters'] ?? 200),
                        'max_blocks'      => (int) ($opt['max_blocks'] ?? 80),
                    ], $ayahCount, "{$w}.chapters");
                } catch (RuntimeException $e) {
                    $err(str_replace("\n", ' ', $e->getMessage()));
                }
                usort($chapters, fn ($x, $y) => ($x['order'] ?? 9999) <=> ($y['order'] ?? 9999));
            } elseif ($kind === 'link' && !$links) {
                $err('a link book needs at least one valid https link');
            }
            if (count($errors) > $before) {
                continue;
            }
            $row = [
                'id' => $id, 'title_ar' => $title, 'title_en' => self::str($b['title_en'] ?? '', 200),
                'author_ar' => $author, 'author_en' => self::str($b['author_en'] ?? '', 200),
                'category' => $cat, 'kind' => $kind, 'summary' => $summary,
                'lang' => preg_match('/^[a-z]{2}$/', (string) ($b['lang'] ?? 'ar')) ? (string) ($b['lang'] ?? 'ar') : 'ar',
                'license' => $license, 'links' => $links, 'sources' => $sources,
                'tags' => self::tags($b['tags'] ?? []),
                'order' => max(0, min(9999, (int) ($b['order'] ?? 99))),
            ];
            if (isset($b['year_h']) && is_numeric($b['year_h']) && (int) $b['year_h'] >= 1 && (int) $b['year_h'] <= 1600) {
                $row['year_h'] = (int) $b['year_h'];
            }
            if ($kind === 'text') {
                $row['chapters'] = $chapters;
            }
            $out[] = $row;
        }
        self::fail($errors, 'Library books have errors');

        return $out;
    }

    /**
     * @param array<string,mixed> $cats
     * @param array{max_series?:int,max_episodes?:int} $opt
     * @param list<string> $hosts المضيفات المسموحة (فاضية = أي مضيف عام)
     * @return list<array<string,mixed>>
     */
    public static function series(mixed $raw, array $cats, array $hosts, array $opt = []): array
    {
        $items = self::list($raw, (int) ($opt['max_series'] ?? 300), 'series');
        $maxEp = (int) ($opt['max_episodes'] ?? 500);
        $errors = [];
        $out = [];
        $seen = [];
        foreach ($items as $i => $s) {
            $w = "series[{$i}]";
            $err = function (string $m) use (&$errors, $w) {
                $errors[] = "{$w}: {$m}";
            };
            if (!is_array($s)) {
                $err('must be an object');
                continue;
            }
            $before = count($errors);
            $id = self::id($s['id'] ?? '', $seen, $err);
            $title = self::str($s['title_ar'] ?? '', 200);
            $speaker = self::str($s['speaker_ar'] ?? '', 200);
            $summary = self::str($s['summary'] ?? '', 600);
            $license = self::str($s['license'] ?? '', 190);
            $cat = (string) ($s['category'] ?? '');
            foreach (['title_ar' => $title, 'speaker_ar' => $speaker, 'summary' => $summary, 'license' => $license] as $k => $v) {
                if ($v === '') {
                    $err("{$k} is required");
                }
            }
            if (!isset($cats[$cat])) {
                $err("unknown category '{$cat}'");
            }
            $srcUrl = self::url($s['source_url'] ?? '', []);
            if ($srcUrl === null) {
                $err('source_url must be a valid https link to the page the audio is published on');
            }
            $eps = [];
            $rawEps = $s['episodes'] ?? null;
            if (!is_array($rawEps) || !array_is_list($rawEps) || !$rawEps || count($rawEps) > $maxEp) {
                $err("episodes must be a non-empty list (max {$maxEp})");
                $rawEps = [];
            }
            $total = 0;
            foreach ($rawEps as $k => $e) {
                $ew = 'episodes[' . $k . ']';
                if (!is_array($e)) {
                    $err("{$ew} must be an object");
                    continue;
                }
                $et = self::str($e['title_ar'] ?? '', 200);
                $url = self::url($e['url'] ?? '', $hosts);
                $fmt = (string) ($e['format'] ?? self::guessAudioFormat((string) ($e['url'] ?? '')));
                if ($et === '') {
                    $err("{$ew}.title_ar is required");
                }
                if ($url === null) {
                    $err("{$ew}.url must be an https link" . ($hosts ? ' on: ' . implode(', ', $hosts) : ''));
                }
                if (!in_array($fmt, self::AUDIO_FORMATS, true)) {
                    $err("{$ew}.format must be one of " . implode('|', self::AUDIO_FORMATS));
                }
                if ($et === '' || $url === null || !in_array($fmt, self::AUDIO_FORMATS, true)) {
                    continue;
                }
                $sec = isset($e['seconds']) && is_numeric($e['seconds']) ? max(0, min(86400, (int) $e['seconds'])) : 0;
                $total += $sec;
                $eps[] = ['n' => $k + 1, 'title_ar' => $et, 'url' => $url, 'format' => $fmt, 'seconds' => $sec];
            }
            if (count($errors) > $before) {
                continue;
            }
            $out[] = [
                'id' => $id, 'title_ar' => $title, 'title_en' => self::str($s['title_en'] ?? '', 200),
                'speaker_ar' => $speaker, 'speaker_en' => self::str($s['speaker_en'] ?? '', 200),
                'category' => $cat, 'summary' => $summary,
                'lang' => preg_match('/^[a-z]{2}$/', (string) ($s['lang'] ?? 'ar')) ? (string) ($s['lang'] ?? 'ar') : 'ar',
                'license' => $license, 'attribution' => self::str($s['attribution'] ?? '', 300), 'source_url' => $srcUrl,
                'downloadable' => !empty($s['downloadable']),   // true بس لو الترخيص بيسمح بالتحميل للأوفلاين
                'episodes' => $eps, 'episodes_count' => count($eps), 'total_seconds' => $total,
                'order' => max(0, min(9999, (int) ($s['order'] ?? 99))),
            ];
        }
        self::fail($errors, 'Library audio has errors');

        return $out;
    }

    /**
     * @param array<string,mixed> $cats
     * @param list<string> $hosts
     * @return list<array<string,mixed>>
     */
    public static function stations(mixed $raw, array $cats, array $hosts, array $opt = []): array
    {
        $items = self::list($raw, (int) ($opt['max_stations'] ?? 200), 'stations');
        $errors = [];
        $out = [];
        $seen = [];
        foreach ($items as $i => $s) {
            $w = "stations[{$i}]";
            $err = function (string $m) use (&$errors, $w) {
                $errors[] = "{$w}: {$m}";
            };
            if (!is_array($s)) {
                $err('must be an object');
                continue;
            }
            $before = count($errors);
            $id = self::id($s['id'] ?? '', $seen, $err);
            $name = self::str($s['name_ar'] ?? '', 160);
            $operator = self::str($s['operator'] ?? '', 200);
            $cat = (string) ($s['category'] ?? 'general');
            $fmt = (string) ($s['format'] ?? 'mp3');
            $stream = self::url($s['stream_url'] ?? '', $hosts);
            $site = ($s['website'] ?? '') === '' ? '' : self::url($s['website'], []);
            if ($name === '') {
                $err('name_ar is required');
            }
            if ($operator === '') {
                $err('operator (who runs the station) is required');
            }
            if (!isset($cats[$cat])) {
                $err("unknown category '{$cat}'");
            }
            if (!in_array($fmt, self::RADIO_FORMATS, true)) {
                $err('format must be one of ' . implode('|', self::RADIO_FORMATS));
            }
            if ($stream === null) {
                $err('stream_url must be a public https link' . ($hosts ? ' on: ' . implode(', ', $hosts) : ''));
            }
            if ($site === null) {
                $err('website must be a valid https link');
            }
            if (count($errors) > $before) {
                continue;
            }
            $country = strtoupper(substr((string) ($s['country'] ?? ''), 0, 2));
            $out[] = [
                'id' => $id, 'name_ar' => $name, 'name_en' => self::str($s['name_en'] ?? '', 160),
                'operator' => $operator, 'category' => $cat, 'format' => $fmt, 'stream_url' => $stream,
                'website' => $site ?: null, 'country' => preg_match('/^[A-Z]{2}$/', $country) ? $country : '',
                'lang' => preg_match('/^[a-z]{2}$/', (string) ($s['lang'] ?? 'ar')) ? (string) ($s['lang'] ?? 'ar') : 'ar',
                'description' => self::str($s['description'] ?? '', 300),
                'order' => max(0, min(9999, (int) ($s['order'] ?? 99))),
            ];
        }
        self::fail($errors, 'Library radio has errors');

        return $out;
    }

    // ------------------------------------------------------------------ helpers

    /**
     * رابط آمن للتخزين: https فقط، من غير بيانات دخول، والمضيف اسم نطاق عام. $hosts = قائمة بيضا (المضيف نفسه أو نطاق فرعي منه)؛ فاضية = أي مضيف عام.
     * @param list<string> $hosts
     */
    public static function url(mixed $v, array $hosts): ?string
    {
        $u = trim((string) $v);
        if ($u === '' || strlen($u) > 500 || preg_match('/[\s<>"\'\\\\]/', $u) || !preg_match('#^https://#i', $u)) {
            return null;
        }
        $p = parse_url($u);
        if (!is_array($p) || empty($p['host']) || isset($p['user']) || isset($p['pass'])) {
            return null;
        }
        $host = strtolower(rtrim((string) $p['host'], '.'));
        if (isset($p['port']) && !in_array((int) $p['port'], [443, 8443], true)) {
            return null;
        }
        if (!self::publicHost($host)) {
            return null;
        }
        if ($hosts) {
            $ok = false;
            foreach ($hosts as $h) {
                $h = strtolower(trim((string) $h));
                if ($h !== '' && ($host === $h || str_ends_with($host, '.' . $h))) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                return null;
            }
        }

        return $u;
    }

    /** اسم نطاق عام: مش IP ولا localhost ولا نطاق داخلي، وفيه نقطة وحروف TLD. */
    public static function publicHost(string $host): bool
    {
        if ($host === '' || strlen($host) > 253 || filter_var($host, FILTER_VALIDATE_IP) !== false || str_starts_with($host, '[')) {
            return false;
        }
        if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $host)) {
            return false;
        }
        foreach (['.local', '.localhost', '.internal', '.lan', '.home', '.corp', '.intranet'] as $bad) {
            if (str_ends_with($host, $bad)) {
                return false;
            }
        }

        return $host !== 'localhost';
    }

    /** نص بحث لفصل كتاب (عنوان + ملخص + فقرات نصية) من غير تشكيل، بحد أقصى للطول. */
    public static function searchText(array $c, int $max = 8000): string
    {
        return mb_substr(DeenGuideBuilder::searchText($c), 0, max(200, $max));
    }

    /** @return list<array<string,string>> */
    private static function links(mixed $raw, int $max, string $w, array &$errors): array
    {
        $out = [];
        if (!is_array($raw)) {
            return $out;
        }
        foreach (array_slice($raw, 0, $max) as $k => $l) {
            if (!is_array($l)) {
                $errors[] = "{$w}.links[{$k}]: must be an object";
                continue;
            }
            $url = self::url($l['url'] ?? '', []);
            $label = self::str($l['label'] ?? '', 120);
            $fmt = (string) ($l['format'] ?? 'other');
            if ($url === null || $label === '') {
                $errors[] = "{$w}.links[{$k}]: needs label and a valid https url";
                continue;
            }
            $out[] = ['label' => $label, 'url' => $url, 'format' => in_array($fmt, self::LINK_FORMATS, true) ? $fmt : 'other'];
        }

        return $out;
    }

    /** @return list<string> */
    private static function tags(mixed $raw): array
    {
        $out = [];
        foreach (array_slice((array) $raw, 0, 8) as $t) {
            $t = self::str($t, 30);
            if ($t !== '') {
                $out[] = $t;
            }
        }

        return array_values(array_unique($out));
    }

    private static function guessAudioFormat(string $url): string
    {
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));

        return match (true) {
            str_ends_with($path, '.m4a'), str_ends_with($path, '.mp4') => 'm4a',
            str_ends_with($path, '.ogg'), str_ends_with($path, '.oga') => 'ogg',
            default => 'mp3',
        };
    }

    /** @param array<string,bool> $seen */
    private static function id(mixed $v, array &$seen, callable $err): string
    {
        $id = is_string($v) ? $v : '';
        if (!DeenDomains::validContentCode($id) || $id === 'catalog' || isset($seen[$id])) {
            $err("invalid or duplicate id '{$id}' (a-z 0-9 and dashes, 2-39 chars, not 'catalog')");
        }
        $seen[$id] = true;

        return $id;
    }

    /** @return list<mixed> */
    private static function list(mixed $raw, int $max, string $what): array
    {
        if (!is_array($raw) || !array_is_list($raw) || !$raw || count($raw) > $max) {
            throw new RuntimeException("{$what}: must be a non-empty list (max {$max}).");
        }

        return $raw;
    }

    private static function str(mixed $v, int $max): string
    {
        if (!is_string($v) && !is_int($v)) {
            return '';
        }

        return mb_substr(AdhkarNormalizer::clean((string) $v), 0, $max);
    }

    private static function fail(array $errors, string $title): void
    {
        if ($errors) {
            $more = count($errors) > 15 ? sprintf(' … (+%d more)', count($errors) - 15) : '';
            throw new RuntimeException($title . ":\n- " . implode("\n- ", array_slice($errors, 0, 15)) . $more);
        }
    }
}
