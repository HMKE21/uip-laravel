<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * قسم الدين — بند 3: استيراد الأذكار والأدعية لملفات ثابتة (storage/app/deen/adhkar/<code>) + تسجيلها في المراجعة الشرعية.
 *
 *   adhkar/manifest.json            مصادر المجال (مع الحالة والبصمة)
 *   adhkar/<code>/index.json        فهرس الفئات (من غير نص الأذكار) — خفيف للقائمة
 *   adhkar/<code>/cat/<id>.json     فئة واحدة بكل أذكارها
 *   adhkar/<code>/bundle.json       كل حاجة في ملف واحد (الأوفلاين + المراجعة)
 * التبديل ذري (نفس أسلوب QuranImporter): مجلد جديد ثم rename، ولو أي شرط فشل الموجود مبيتغيّرش.
 */
class AdhkarImporter
{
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
     * @param array{code?:string,file?:?string,actor_id?:?int,min_categories?:int,min_items?:int} $opt
     * @return array<string,mixed> مدخل المصدر في المانيفست
     */
    public function run(array $opt = []): array
    {
        $code = (string) ($opt['code'] ?? 'hisn');
        $cfg = (array) config("deen.adhkar.{$code}", []);
        if (!DeenDomains::validCode($code) || !$cfg) {
            throw new RuntimeException("Unknown adhkar source: {$code}");
        }

        $raw = $this->fetch($opt['file'] ?? null, (string) ($cfg['url'] ?? ''));
        $json = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('The adhkar file is not valid JSON: ' . json_last_error_msg());
        }
        $cats = AdhkarNormalizer::normalize($json);

        $minCats = (int) ($opt['min_categories'] ?? $cfg['min_categories'] ?? 10);
        $minItems = (int) ($opt['min_items'] ?? $cfg['min_items'] ?? 50);
        $total = array_sum(array_map(fn ($c) => count($c['items']), $cats));
        if (count($cats) < $minCats || $total < $minItems) {
            throw new RuntimeException(sprintf('Too little content (%d categories, %d adhkar; expected at least %d / %d). Nothing was changed.', count($cats), $total, $minCats, $minItems));
        }
        $this->say(sprintf('parsed OK: %d categories / %d adhkar', count($cats), $total));

        $root = $this->builder_root();
        $dir = $root . '/adhkar';
        $new = $dir . "/{$code}.new";
        $cur = $dir . "/{$code}";
        $old = $dir . "/{$code}.old";
        File::deleteDirectory($new);
        File::ensureDirectoryExists($new . '/cat');

        $head = ['code' => $code, 'name_ar' => (string) $cfg['name_ar'], 'name_en' => (string) $cfg['name_en']];
        $index = [];
        foreach ($cats as $c) {
            $this->writeIn($new . '/cat/' . $c['id'] . '.json', ['code' => $code, 'category' => $c]);
            $index[] = ['id' => $c['id'], 'n' => $c['n'], 'title' => $c['title'], 'kind' => $c['kind'], 'count' => count($c['items'])];
        }
        $this->writeIn($new . '/index.json', $head + ['categories' => $index]);
        $this->writeIn($new . '/bundle.json', $head + ['categories' => $cats]);

        // البصمة على المحتوى المنظّم (مش على الملف الخام): نفس الأذكار بتنسيق مختلف ما يلغيش الاعتماد.
        $sha = DeenContentBuilder::fingerprint($head + ['categories' => $cats]);
        $entry = [
            'key' => DeenDomains::adhkarKey($code), 'domain' => DeenDomains::ADHKAR, 'type' => 'adhkar',
            'name_ar' => (string) $cfg['name_ar'], 'name_en' => (string) $cfg['name_en'],
            'source_url' => (string) ($cfg['source_url'] ?? ''), 'license' => (string) ($cfg['license'] ?? ''), 'license_url' => (string) ($cfg['license_url'] ?? ''),
            'attribution' => (string) ($cfg['attribution'] ?? ''), 'notice' => (string) ($cfg['notice'] ?? ''),
            'sha256' => $sha, 'items' => $total, 'fetched_at' => gmdate('c'), 'status' => 'draft',
            'files' => ["adhkar/{$code}/bundle.json"], 'code' => $code, 'categories' => count($cats),
        ];

        // تبديل ذري للمجلد، وبعدها تسجيل المصدر والمانيفست.
        File::deleteDirectory($old);
        if (is_dir($cur)) {
            rename($cur, $old);
        }
        rename($new, $cur);
        File::deleteDirectory($old);

        $m = $this->builder->publish(DeenDomains::ADHKAR, [$entry], [], $opt['actor_id'] ?? null);
        foreach ((array) $m['sources'] as $s) {
            if (($s['key'] ?? null) === $entry['key']) {
                return $s;
            }
        }

        return $entry;
    }

    private function builder_root(): string
    {
        return rtrim((string) config('deen.path'), '/\\');
    }

    private function writeIn(string $path, array $data): void
    {
        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode(['success' => true, 'message' => 'OK', 'data' => $data, 'errors' => null, 'meta' => (object) []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function fetch(?string $file, string $url): string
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
            $res = Http::timeout((int) config('deen.http_timeout', 90))->withHeaders(['User-Agent' => 'UIPE-Deen-Importer'])->get($url);
            if (!$res->successful()) {
                throw new RuntimeException("Download failed (HTTP {$res->status()}). Download the file yourself and pass --file=.");
            }
            $raw = (string) $res->body();
        }
        // BOM
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        if (strlen($raw) < 100) {
            throw new RuntimeException('The adhkar file is too small to be valid.');
        }

        return $raw;
    }
}
