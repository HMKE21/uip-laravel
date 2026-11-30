<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * F2 — خط استيراد المصحف: بيحمّل (أو بيقرا من ملف محلي) نص Tanzil + بيانات الفهرسة، يتحقق، ويولّد ملفات JSON ثابتة
 * في storage/app/deen/quran (بتتبدّل ذريًا) + manifest.json فيه المصادر والتراخيص وبصمة sha256 لكل مصدر.
 * بيتشغّل يدويًا مرة (وعند تحديث المحتوى) — مش جزء من أي طلب مستخدم.
 */
class QuranImporter
{
    public const TOTAL_AYAHS = 6236;
    private const BISMILLAH = 'بسم الله الرحمن الرحيم';

    /** @var callable|null */
    private $log;

    public function __construct(?callable $log = null)
    {
        $this->log = $log;
    }

    private function say(string $m): void
    {
        if ($this->log) {
            ($this->log)($m);
        }
    }

    /**
     * @param array{quran_file?:?string, meta_file?:?string, translations?:array<string,?string>, tafsir?:array<string>, no_tafsir?:bool} $opt
     */
    public function run(array $opt = []): array
    {
        $cfg = (array) config('deen.quran');
        $textRaw = $this->fetch($opt['quran_file'] ?? null, $cfg['text']['url'], 'Quran text');
        $metaRaw = $this->fetch($opt['meta_file'] ?? null, $cfg['meta']['url'], 'Quran metadata');

        $ayahs = $this->parsePipe($textRaw);
        $meta = $this->parseMeta($metaRaw);
        $this->validate($ayahs, $meta);
        $this->say(sprintf('text OK: %d ayahs / %d surahs', $this->countAyahs($ayahs), count($ayahs)));

        $out = rtrim((string) config('deen.path'), '/\\');
        $new = $out . '/quran.new';
        $old = $out . '/quran.old';
        File::deleteDirectory($new);
        File::ensureDirectoryExists($new . '/surah');
        File::ensureDirectoryExists($new . '/page');

        $sources = [];
        $sources[] = $this->sourceEntry('text', $cfg['text'], $textRaw, $this->countAyahs($ayahs));
        $sources[] = $this->sourceEntry('metadata', $cfg['meta'], $metaRaw, count($meta['suras']));

        // 1) النص + الفهرس + الصفحات + البحث + الباندل
        [$stripped] = $this->writeText($new, $ayahs, $meta);
        $this->say("text files written (bismillah prefix stripped from {$stripped} ayahs)");

        // 2) الترجمات
        $catalog = [];
        foreach ((array) $cfg['translations'] as $code => $t) {
            $file = $opt['translations'][$code] ?? null;
            try {
                $raw = $this->fetch($file, $t['url'], "translation {$code}");
                $tr = $this->parsePipe($raw);
                if ($this->countAyahs($tr) !== self::TOTAL_AYAHS) {
                    throw new RuntimeException("translation {$code} has " . $this->countAyahs($tr) . ' ayahs');
                }
                foreach ($tr as $s => $list) {
                    $this->writeEnvelope("{$new}/tr/{$code}/{$s}.json", ['code' => $code, 'n' => $s, 'ayahs' => array_values($list)]);
                }
                $src = $this->sourceEntry('translation', $t + ['key' => "quran-translation-{$code}"], $raw, self::TOTAL_AYAHS);
                $sources[] = $src;
                $catalog[] = ['type' => 'translation', 'code' => $code, 'name_ar' => $t['name_ar'], 'name_en' => $t['name_en'], 'lang' => $t['lang']];
                $this->say("translation {$code} OK");
            } catch (\Throwable $e) {
                $this->say("translation {$code} SKIPPED: " . $e->getMessage());
            }
        }

        // 3) التفاسير (ملف لكل سورة)
        if (empty($opt['no_tafsir'])) {
            $want = $opt['tafsir'] ?? [];
            foreach ((array) $cfg['tafsir'] as $slug => $t) {
                if ($want && !in_array($slug, $want, true)) {
                    continue;
                }
                try {
                    $hashes = [];
                    $n = 0;
                    for ($s = 1; $s <= 114; $s++) {
                        $raw = $this->fetch(null, str_replace('{surah}', (string) $s, $t['url']), "tafsir {$slug} {$s}");
                        $hashes[] = hash('sha256', $raw);
                        $list = $this->parseTafsir($raw, count($ayahs[$s]));
                        $n += count($list);
                        $this->writeEnvelope("{$new}/tafsir/{$slug}/{$s}.json", ['slug' => $slug, 'n' => $s, 'ayahs' => $list]);
                    }
                    $sources[] = $this->sourceEntry('tafsir', $t + ['key' => "quran-tafsir-{$slug}"], implode('', $hashes), $n);
                    $catalog[] = ['type' => 'tafsir', 'code' => $slug, 'name_ar' => $t['name_ar'], 'name_en' => $t['name_en'], 'lang' => $t['lang']];
                    $this->say("tafsir {$slug} OK");
                } catch (\Throwable $e) {
                    File::deleteDirectory("{$new}/tafsir/{$slug}");
                    $this->say("tafsir {$slug} SKIPPED: " . $e->getMessage());
                }
            }
        }

        $this->writeEnvelope($new . '/catalog.json', ['items' => $catalog]);

        // F3: تسجيل المصادر في سجل المراجعة. المحتوى اللي بصمته ما اتغيّرتش بيحتفظ بحالته (معتمد يفضل معتمد)، والمتغيّر بيرجع مسودة.
        if (DeenReviewService::tablesReady()) {
            $map = app(DeenReviewService::class)->reconcile($sources, 'import', $opt['actor_id'] ?? null);
            foreach ($sources as $i => $src) {
                $sources[$i]['status'] = $map[$src['key']] ?? 'draft';
            }
        } else {
            $this->say('NOTE: review tables are missing (run php artisan migrate) — all sources stay draft.');
        }
        $version = substr(sha1(implode('|', array_map(fn ($s) => $s['sha256'], $sources))), 0, 12);
        $manifest = ['version' => $version, 'generated_at' => gmdate('c'), 'ayah_count' => self::TOTAL_AYAHS, 'bismillah_stripped' => $stripped, 'review_rev' => (string) ((int) (microtime(true) * 1000)), 'sources' => $sources];
        File::put($new . '/manifest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

        // تبديل ذري: القديم يتنقل، الجديد ياخد مكانه، وبعدين القديم يتمسح.
        File::deleteDirectory($old);
        $cur = $out . '/quran';
        if (is_dir($cur)) {
            rename($cur, $old);
        }
        rename($new, $cur);
        File::deleteDirectory($old);

        return $manifest;
    }

    // ------------------------------------------------------------ input

    private function fetch(?string $localFile, string $url, string $label): string
    {
        if ($localFile) {
            if (!is_file($localFile)) {
                throw new RuntimeException("{$label}: file not found: {$localFile}");
            }
            $this->say("reading {$label} from {$localFile}");
            return (string) file_get_contents($localFile);
        }
        $this->say("downloading {$label}");
        $res = Http::timeout((int) config('deen.http_timeout', 90))->retry(2, 800, throw: false)->withHeaders(['User-Agent' => 'UIPE-Deen-Importer/1.0'])->get($url);
        if (!$res->successful() || trim($res->body()) === '') {
            throw new RuntimeException("{$label}: download failed (HTTP {$res->status()}) — use the --*-file option with a manually downloaded file.");
        }
        return $res->body();
    }

    /** صيغة Tanzil: sura|aya|text (سطور # تعليقات). يرجّع [sura => [aya => text]]. */
    private function parsePipe(string $raw): array
    {
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $parts = explode('|', $line, 3);
            if (count($parts) !== 3 || !ctype_digit($parts[0]) || !ctype_digit($parts[1])) {
                continue;
            }
            $out[(int) $parts[0]][(int) $parts[1]] = trim($parts[2]);
        }
        ksort($out);
        foreach ($out as &$list) {
            ksort($list);
        }
        return $out;
    }

    private function countAyahs(array $d): int
    {
        return array_sum(array_map('count', $d));
    }

    private function parseMeta(string $xml): array
    {
        $prev = libxml_use_internal_errors(true);
        $x = simplexml_load_string($xml);
        libxml_use_internal_errors($prev);
        if (!$x) {
            throw new RuntimeException('metadata XML is not valid.');
        }
        $pick = function (string $tag, array $attrs) use ($x): array {
            $rows = [];
            foreach ($x->xpath('//' . $tag) ?: [] as $e) {
                $r = [];
                foreach ($attrs as $a) {
                    $r[$a] = (string) ($e[$a] ?? '');
                }
                $rows[] = $r;
            }
            return $rows;
        };
        $pos = fn (array $r) => [(int) $r['sura'], (int) $r['aya'], (int) $r['index']];
        return [
            'suras'    => $pick('sura', ['index', 'ayas', 'name', 'tname', 'ename', 'type', 'order', 'rukus']),
            'juz'      => array_map($pos, $pick('juz', ['index', 'sura', 'aya'])),
            'quarters' => array_map($pos, $pick('quarter', ['index', 'sura', 'aya'])),
            'pages'    => array_map($pos, $pick('page', ['index', 'sura', 'aya'])),
            'sajdas'   => array_map(fn ($r) => ['s' => (int) $r['sura'], 'a' => (int) $r['aya'], 'type' => $r['type']], $pick('sajda', ['index', 'sura', 'aya', 'type'])),
        ];
    }

    private function validate(array $ayahs, array $meta): void
    {
        if (count($ayahs) !== 114 || $this->countAyahs($ayahs) !== self::TOTAL_AYAHS) {
            throw new RuntimeException('Quran text check failed: expected 114 surahs / ' . self::TOTAL_AYAHS . ' ayahs, got ' . count($ayahs) . ' / ' . $this->countAyahs($ayahs));
        }
        if (count($meta['suras']) !== 114 || count($meta['pages']) !== 604 || count($meta['juz']) !== 30) {
            throw new RuntimeException('Metadata check failed: expected 114 surahs / 604 pages / 30 juz.');
        }
        foreach ($meta['suras'] as $r) {
            $s = (int) $r['index'];
            if (!isset($ayahs[$s]) || count($ayahs[$s]) !== (int) $r['ayas']) {
                throw new RuntimeException("Surah {$s}: ayah count differs between text and metadata.");
            }
            for ($a = 1; $a <= (int) $r['ayas']; $a++) {
                if (!isset($ayahs[$s][$a]) || $ayahs[$s][$a] === '') {
                    throw new RuntimeException("Surah {$s} ayah {$a} is missing.");
                }
            }
        }
    }

    private function parseTafsir(string $raw, int $expected): array
    {
        $j = json_decode($raw, true);
        $rows = is_array($j) ? ($j['ayahs'] ?? $j['verses'] ?? $j['data'] ?? $j) : [];
        $list = array_fill(1, $expected, '');
        foreach ((array) $rows as $r) {
            if (!is_array($r)) {
                continue;
            }
            $a = (int) ($r['ayah'] ?? $r['verse'] ?? $r['aya'] ?? 0);
            if ($a >= 1 && $a <= $expected) {
                $list[$a] = trim((string) ($r['text'] ?? ''));
            }
        }
        if (count(array_filter($list, fn ($t) => $t !== '')) < max(1, (int) floor($expected * 0.6))) {
            throw new RuntimeException('tafsir file has too few entries for this surah');
        }
        return array_values($list);
    }

    // ------------------------------------------------------------ output

    private function writeEnvelope(string $path, array $data): void
    {
        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode(['success' => true, 'message' => 'OK', 'data' => $data, 'errors' => null, 'meta' => (object) []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @return array{0:int} عدد الآيات اللي اتشال منها بادئة البسملة (لو المصدر كان حاطّها في أول آية). */
    private function writeText(string $dir, array $ayahs, array $meta): array
    {
        // مواقع البداية → ترتيب خطي (s*1000+a) للمقارنة.
        $starts = fn (array $rows) => array_map(fn ($r) => [$r[0] * 1000 + $r[1], $r[2], $r[0], $r[1]], $rows);
        $pages = $starts($meta['pages']);
        $juzs = $starts($meta['juz']);
        $quarters = $starts($meta['quarters']);
        $sajda = [];
        foreach ($meta['sajdas'] as $sj) {
            $sajda[$sj['s'] * 1000 + $sj['a']] = $sj['type'] === 'obligatory' ? 2 : 1;
        }

        $stripped = 0;
        $pi = $ji = $qi = 0;
        $bundle = [];
        $searchFh = fopen($dir . '/search.txt', 'wb');
        $perPage = [];
        $perSurah = [];

        foreach ($ayahs as $s => $list) {
            foreach ($list as $a => $t) {
                if ($a === 1 && $s !== 1 && $s !== 9) {
                    $t2 = $this->stripBismillah($t);
                    if ($t2 !== $t) {
                        $stripped++;
                        $t = $t2;
                    }
                }
                $k = $s * 1000 + $a;
                while (isset($pages[$pi + 1]) && $pages[$pi + 1][0] <= $k) { $pi++; }
                while (isset($juzs[$ji + 1]) && $juzs[$ji + 1][0] <= $k) { $ji++; }
                while (isset($quarters[$qi + 1]) && $quarters[$qi + 1][0] <= $k) { $qi++; }
                $p = $pages[$pi][1];
                $row = ['a' => $a, 't' => $t, 'p' => $p, 'j' => $juzs[$ji][1], 'h' => $quarters[$qi][1]];
                if (isset($sajda[$k])) {
                    $row['sj'] = $sajda[$k];
                }
                $perSurah[$s][] = $row;
                $perPage[$p][$s][] = ['a' => $a, 't' => $t];
                $bundle[$s - 1][] = $t;
                fwrite($searchFh, $s . '|' . $a . '|' . DeenStore::normalizeArabic($t) . '|' . $t . "\n");
            }
        }
        fclose($searchFh);

        foreach ($perSurah as $s => $rows) {
            $this->writeEnvelope("{$dir}/surah/{$s}.json", ['n' => $s, 'bismillah' => $s !== 1 && $s !== 9, 'ayahs' => $rows]);
        }
        foreach ($perPage as $p => $bySurah) {
            $blocks = [];
            foreach ($bySurah as $s => $rows) {
                $blocks[] = ['s' => $s, 'header' => $rows[0]['a'] === 1, 'bismillah' => $rows[0]['a'] === 1 && $s !== 1 && $s !== 9, 'ayahs' => $rows];
            }
            $first = $blocks[0];
            $this->writeEnvelope("{$dir}/page/{$p}.json", ['p' => $p, 'juz' => $perSurah[$first['s']][$first['ayahs'][0]['a'] - 1]['j'], 'blocks' => $blocks]);
        }

        // الفهرس
        $firstPage = [];
        $firstJuz = [];
        foreach ($perSurah as $s => $rows) {
            $firstPage[$s] = $rows[0]['p'];
            $firstJuz[$s] = $rows[0]['j'];
        }
        $surahs = array_map(fn ($r) => [
            'n' => (int) $r['index'], 'name' => $r['name'], 'tname' => $r['tname'], 'ename' => $r['ename'],
            'type' => $r['type'], 'ayas' => (int) $r['ayas'], 'order' => (int) $r['order'], 'rukus' => (int) $r['rukus'],
            'page' => $firstPage[(int) $r['index']], 'juz' => $firstJuz[(int) $r['index']],
            'bismillah' => (int) $r['index'] !== 1 && (int) $r['index'] !== 9,
        ], $meta['suras']);
        $pageOf = fn (int $s, int $a) => $perSurah[$s][$a - 1]['p'];
        $this->writeEnvelope($dir . '/index.json', [
            'surahs'  => $surahs,
            'juz'     => array_map(fn ($r) => ['n' => $r[2], 's' => $r[0], 'a' => $r[1], 'page' => $pageOf($r[0], $r[1])], $meta['juz']),
            'hizb'    => array_map(fn ($r) => ['n' => $r[2], 's' => $r[0], 'a' => $r[1], 'page' => $pageOf($r[0], $r[1])], $meta['quarters']),
            'pages'   => array_map(fn ($r) => ['n' => $r[2], 's' => $r[0], 'a' => $r[1]], $meta['pages']),
            'sajdas'  => array_map(fn ($r) => $r + ['page' => $pageOf($r['s'], $r['a'])], $meta['sajdas']),
            'counts'  => ['surahs' => 114, 'ayahs' => self::TOTAL_AYAHS, 'pages' => 604, 'juz' => 30],
        ]);
        $this->writeEnvelope($dir . '/bundle.json', ['surahs' => $bundle]);

        return [$stripped];
    }

    private function stripBismillah(string $t): string
    {
        $words = preg_split('/\s+/u', trim($t)) ?: [];
        if (count($words) <= 4) {
            return $t;
        }
        $head = DeenStore::normalizeArabic(implode(' ', array_slice($words, 0, 4)));
        return $head === self::BISMILLAH ? implode(' ', array_slice($words, 4)) : $t;
    }

    private function sourceEntry(string $type, array $c, string $raw, int $count): array
    {
        return [
            'key' => $c['key'], 'type' => $type, 'name_ar' => $c['name_ar'], 'name_en' => $c['name_en'],
            'source_url' => $c['source_url'] ?? '', 'license' => $c['license'] ?? '', 'license_url' => $c['license_url'] ?? '',
            'attribution' => $c['attribution'] ?? '', 'notice' => $c['notice'] ?? '',
            'sha256' => hash('sha256', $raw), 'items' => $count, 'fetched_at' => gmdate('c'),
            // الحالة الفعلية بتتحدد من سجل المراجعة (DeenReviewService) قبل كتابة المانيفست.
            'status' => 'draft',
        ];
    }
}
