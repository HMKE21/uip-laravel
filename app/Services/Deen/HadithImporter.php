<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * قسم الدين — بند 8: استيراد كتاب حديث لملفات ثابتة (storage/app/deen/hadith/<code>) + تسجيله في المراجعة الشرعية.
 *
 *   hadith/manifest.json              مصادر المجال (مع الحالة والبصمة)
 *   hadith/<code>/index.json          بيانات الكتاب + فهرس الكتب (الأبواب الكبرى) بعدد أحاديث كل كتاب ومدى أرقامها — خفيف للقائمة
 *   hadith/<code>/book/<i>.json       أحاديث كتاب واحد (i = ترتيبه 1..N)
 *   hadith/<code>/search.txt          فهرس بحث سطر لكل حديث:  i|n|g|normalized|excerpt   (g = s h d m o أو -)
 * التبديل ذري (مجلد جديد ثم rename) ولو أي شرط فشل الموجود مبيتغيّرش. البصمة على المحتوى المنظّم: نفس الأحاديث بتنسيق ملف مختلف ما يلغيش الاعتماد.
 */
class HadithImporter
{
    /** حرف الدرجة في فهرس البحث. */
    private const GRADE_CHAR = ['sahih' => 's', 'hasan' => 'h', 'daif' => 'd', 'mawdu' => 'm', 'other' => 'o'];
    public const EXCERPT_CHARS = 160;

    /** @var callable|null */
    private $log;

    public function __construct(private DeenContentBuilder $builder, ?callable $log = null)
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
     * @param array{code?:string,file?:?string,edition?:?string,actor_id?:?int,min_hadith?:?int} $opt
     * @return array<string,mixed> مدخل المصدر في المانيفست
     */
    public function run(array $opt = []): array
    {
        @ini_set('memory_limit', '1024M');
        $code = (string) ($opt['code'] ?? '');
        $all = (array) config('deen.hadith', []);
        $cfg = (array) (($all['collections'] ?? [])[$code] ?? []);
        if (!DeenDomains::validCode($code) || !$cfg) {
            throw new RuntimeException("Unknown hadith collection: {$code}");
        }

        $edition = (string) ($opt['edition'] ?? $cfg['edition'] ?? '');
        $url = $edition !== '' ? str_replace('{edition}', $edition, (string) ($all['url_template'] ?? '')) : '';
        $raw = $this->fetch($opt['file'] ?? null, $url, (int) ($all['timeout'] ?? 300));
        $json = json_decode($raw, true);
        unset($raw);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('The hadith file is not valid JSON: ' . json_last_error_msg());
        }
        $res = HadithNormalizer::normalize($json, [
            'grade_default'   => $cfg['grade_default'] ?? null,
            'grades'          => $all['grades'] ?? [],
            'grader_priority' => $all['grader_priority'] ?? [],
        ]);
        unset($json);

        $min = (int) ($opt['min_hadith'] ?? $cfg['min_hadith'] ?? $all['default_min_hadith'] ?? 30);
        if ($res['total'] < $min) {
            throw new RuntimeException(sprintf('Too few hadiths (%d; expected at least %d). Nothing was changed.', $res['total'], $min));
        }
        $this->say(sprintf('parsed OK: %d hadiths in %d books (%d graded, %d skipped)', $res['total'], count($res['books']), $res['graded'], $res['skipped']));

        $root = rtrim((string) config('deen.path'), '/\\');
        $dir = $root . '/hadith';
        $new = $dir . "/{$code}.new";
        $cur = $dir . "/{$code}";
        $old = $dir . "/{$code}.old";
        File::deleteDirectory($new);
        File::ensureDirectoryExists($new . '/book');

        $head = [
            'code' => $code, 'name_ar' => (string) $cfg['name_ar'], 'name_en' => (string) ($cfg['name_en'] ?? $code),
            'author_ar' => (string) ($cfg['author_ar'] ?? ''), 'kind' => (string) ($cfg['kind'] ?? 'other'),
        ];
        $hash = hash_init('sha256');
        hash_update($hash, json_encode($head, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $books = [];
        $gradeCounts = ['sahih' => 0, 'hasan' => 0, 'daif' => 0, 'mawdu' => 0, 'other' => 0, 'none' => 0];
        $files = ["hadith/{$code}/index.json", "hadith/{$code}/search.txt"];
        $search = fopen($new . '/search.txt', 'wb');
        if (!$search) {
            throw new RuntimeException('Cannot write the search index.');
        }
        foreach ($res['books'] as $b) {
            $list = $b['hadiths'];
            $first = $list[0];
            $last = $list[count($list) - 1];
            $books[] = [
                'i' => $b['i'], 'no' => $b['no'], 'title' => $b['title'], 'count' => count($list),
                'first' => $first['n'], 'last' => $last['n'], 'from_i' => $first['i'], 'to_i' => $last['i'],
            ];
            $payload = $head + ['book' => ['i' => $b['i'], 'no' => $b['no'], 'title' => $b['title'], 'count' => count($list)], 'hadiths' => $list];
            $this->writeIn($new . '/book/' . $b['i'] . '.json', $payload);
            $files[] = "hadith/{$code}/book/{$b['i']}.json";
            hash_update($hash, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            foreach ($list as $h) {
                $k = $h['g']['k'] ?? null;
                $gradeCounts[$k !== null && isset($gradeCounts[$k]) ? $k : 'none']++;
                fwrite($search, self::searchLine($b['i'], $h));
            }
        }
        fclose($search);

        $index = $head + ['total' => $res['total'], 'graded' => $res['graded'], 'grades' => $gradeCounts, 'books' => $books];
        $this->writeIn($new . '/index.json', $index);
        hash_update($hash, json_encode($index, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $entry = [
            'key' => DeenDomains::hadithKey($code), 'domain' => DeenDomains::HADITH, 'type' => 'hadith', 'code' => $code,
            'name_ar' => (string) $cfg['name_ar'], 'name_en' => (string) ($cfg['name_en'] ?? $code),
            'source_url' => (string) ($all['source_url'] ?? ''), 'license' => (string) ($all['license'] ?? ''), 'license_url' => (string) ($all['license_url'] ?? ''),
            'attribution' => (string) ($all['attribution'] ?? ''), 'notice' => (string) ($all['notice'] ?? ''),
            'sha256' => hash_final($hash), 'items' => $res['total'], 'fetched_at' => gmdate('c'), 'status' => 'draft',
            'files' => $files, 'books' => count($books), 'graded' => $res['graded'], 'kind' => (string) ($cfg['kind'] ?? 'other'),
            'order' => (int) ($cfg['order'] ?? 99), 'author_ar' => (string) ($cfg['author_ar'] ?? ''),
        ];

        // تبديل ذري للمجلد، وبعدها تسجيل المصدر والمانيفست.
        File::deleteDirectory($old);
        if (is_dir($cur)) {
            rename($cur, $old);
        }
        rename($new, $cur);
        File::deleteDirectory($old);

        $m = $this->builder->publish(DeenDomains::HADITH, [$entry], [], $opt['actor_id'] ?? null);
        foreach ((array) $m['sources'] as $s) {
            if (($s['key'] ?? null) === $entry['key']) {
                return $s;
            }
        }

        return $entry;
    }

    /** سطر فهرس البحث: i|n|g|normalized|excerpt — من غير أي | أو سطر جديد جوّه الحقول. */
    public static function searchLine(int $book, array $h): string
    {
        $text = (string) $h['t'];
        $norm = self::fold($text);
        $ex = self::oneLine(mb_substr($text, 0, self::EXCERPT_CHARS));
        $g = self::GRADE_CHAR[$h['g']['k'] ?? ''] ?? '-';
        $n = preg_replace('/[^0-9A-Za-z.]/', '', (string) $h['n']) ?: '0';

        return $book . '|' . $n . '|' . $g . '|' . $norm . '|' . $ex . "\n";
    }

    /** نفس طي بحث المصحف: من غير تشكيل، وحدة همزات/ياءات/هاء، من غير ء مستقلة. */
    public static function fold(string $s): string
    {
        return self::oneLine(str_replace('ء', '', DeenStore::normalizeArabic($s)));
    }

    private static function oneLine(string $s): string
    {
        $s = str_replace(['|', "\r", "\n", "\t"], ' ', $s);

        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    private function writeIn(string $path, array $data): void
    {
        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode(['success' => true, 'message' => 'OK', 'data' => $data, 'errors' => null, 'meta' => (object) []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function fetch(?string $file, string $url, int $timeout): string
    {
        if ($file) {
            if (!is_file($file) || !is_readable($file)) {
                throw new RuntimeException("File not found: {$file}");
            }
            $raw = (string) file_get_contents($file);
        } else {
            if ($url === '') {
                throw new RuntimeException('No download URL is configured; pass --file=.');
            }
            $this->say("downloading {$url}");
            $res = Http::timeout(max(30, $timeout))->withHeaders(['User-Agent' => 'UIPE-Deen-Importer'])->get($url);
            if (!$res->successful()) {
                throw new RuntimeException("Download failed (HTTP {$res->status()}). Download the file yourself and pass --file=.");
            }
            $raw = (string) $res->body();
        }
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        if (strlen($raw) < 200) {
            throw new RuntimeException('The hadith file is too small to be valid.');
        }

        return $raw;
    }
}
