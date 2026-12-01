<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * قسم الدين — بند 12: بناء ملفات المكتبة الإسلامية (storage/app/deen/library/<shelf>) وتسجيل كل رف كمصدر مراجعة.
 *
 * books (library/books):
 *   catalog.json              كل الكتب (بيانات خفيفة) + التصنيفات — لقائمة المكتبة
 *   search.txt                فهرس بحث:  bookId|chapterId|normalized|chapterTitle|bookTitle   (سطر لكل فصل + سطر للبيانات الوصفية chapterId='-')
 *   <id>/index.json           الكتاب (بياناته كاملة + الروابط + المراجع) + فهرس الفصول من غير الفقرات
 *   <id>/chapter/<cid>.json   فصل كامل + السابق/التالي          (للكتب النصية)
 *   <id>/bundle.json          الكتاب كله في ملف واحد (للأوفلاين) (للكتب النصية)
 * audio (library/audio):
 *   catalog.json              كل السلاسل (من غير الحلقات) + التصنيفات
 *   series/<id>.json          السلسلة بحلقاتها وروابطها
 * radio (library/radio):
 *   catalog.json              كل الإذاعات (الروابط جوّاه) + التصنيفات
 *
 * التبديل ذري لكل رف (مجلد .new ثم rename). كل رف مصدر مراجعة مستقل وبصمته sha256 على محتواه الفعلي: تغيّر المحتوى ← يرجع مسودة.
 * الرف الفاضي (مفيش عناصر) مبيتسجّلش. أول ملف في files لكل مصدر هو catalog.json (المعاينة في المراجعة بتبدأ منه).
 */
class DeenLibraryBuilder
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
     * @param array{shelves?:?list<string>,files?:?list<string>,actor_id?:?int} $opt files = ملفات بديلة (لرف واحد بس)
     * @return list<array<string,mixed>> مدخلات المصادر في المانيفست
     */
    public function build(array $opt = []): array
    {
        $cfg = (array) config('deen.library', []);
        $only = ($opt['shelves'] ?? null) ?: DeenDomains::SHELVES;
        foreach ($only as $sh) {
            if (!in_array($sh, DeenDomains::SHELVES, true)) {
                throw new RuntimeException("Unknown shelf '{$sh}' (use: " . implode(', ', DeenDomains::SHELVES) . ').');
            }
        }
        $custom = ($opt['files'] ?? null) ?: null;
        if ($custom && count($only) !== 1) {
            throw new RuntimeException('--file can be used with exactly one --shelf.');
        }
        $entries = [];
        foreach ($only as $shelf) {
            $files = $custom ?: (array) ($cfg['files'][$shelf] ?? []);
            $e = $this->buildShelf($shelf, $files, $cfg);
            if ($e === null) {
                $this->say("{$shelf}: no items — shelf skipped.");
                continue;
            }
            $entries[] = $e;
        }
        if (!$entries) {
            throw new RuntimeException('Nothing to build: every selected shelf is empty.');
        }
        $m = $this->builder->publish(DeenDomains::LIBRARY, $entries, [], $opt['actor_id'] ?? null);
        $byKey = [];
        foreach ((array) $m['sources'] as $s) {
            $byKey[(string) ($s['key'] ?? '')] = $s;
        }

        return array_map(fn ($e) => $byKey[$e['key']] ?? $e, $entries);
    }

    /**
     * @param list<string> $files
     * @param array<string,mixed> $cfg
     * @return array<string,mixed>|null
     */
    private function buildShelf(string $shelf, array $files, array $cfg): ?array
    {
        $field = ['books' => 'books', 'audio' => 'series', 'radio' => 'stations'][$shelf];
        $items = [];
        $meta = [];
        foreach ($files as $f) {
            $file = $this->resolve((string) $f);
            $src = $this->loadPhp($file);
            foreach (['license', 'license_url', 'attribution', 'notice', 'source_url'] as $k) {
                if (!isset($meta[$k]) && !empty($src[$k])) {
                    $meta[$k] = (string) $src[$k];
                }
            }
            $list = $src[$field] ?? [];
            if (!is_array($list)) {
                throw new RuntimeException(basename($file) . ": '{$field}' must be a list.");
            }
            foreach ($list as $x) {
                $items[] = $x;
            }
        }
        if (!$items) {
            return null;
        }
        $cats = (array) ($cfg['categories'] ?? []);
        $limits = (array) ($cfg['limits'] ?? []);
        $root = $this->root() . '/library';
        $new = "{$root}/{$shelf}.new";
        $cur = "{$root}/{$shelf}";
        $old = "{$root}/{$shelf}.old";
        File::deleteDirectory($new);
        File::ensureDirectoryExists($new);

        [$list, $paths, $fingerprintData] = match ($shelf) {
            'books' => $this->writeBooks($new, $items, $cats, $limits, $shelf),
            'audio' => $this->writeAudio($new, $items, $cats, $limits, (array) ($cfg['audio_hosts'] ?? []), $shelf),
            default => $this->writeRadio($new, $items, $cats, $limits, (array) ($cfg['radio_hosts'] ?? []), $shelf),
        };
        $sha = DeenContentBuilder::fingerprint($fingerprintData);
        $this->swap($new, $cur, $old);
        $sh = (array) ($cfg['shelves'][$shelf] ?? []);

        return [
            'key' => DeenDomains::libraryKey($shelf),
            'domain' => DeenDomains::LIBRARY,
            'type' => 'library',
            'kind' => $shelf,
            'code' => $shelf,
            'name_ar' => (string) ($sh['name_ar'] ?? $shelf),
            'name_en' => (string) ($sh['name_en'] ?? $shelf),
            'source_url' => $meta['source_url'] ?? '',
            'license' => $meta['license'] ?? '',
            'license_url' => $meta['license_url'] ?? '',
            'attribution' => $meta['attribution'] ?? '',
            'notice' => $meta['notice'] ?? '',
            'sha256' => $sha,
            'items' => count($list),
            'fetched_at' => gmdate('c'),
            'status' => 'draft',
            'files' => $paths,
            'icon' => (string) ($sh['icon'] ?? ''),
            'order' => (int) ($sh['order'] ?? 99),
        ];
    }

    // ------------------------------------------------------------------ books

    /** @return array{0:list<array<string,mixed>>,1:list<string>,2:array<string,mixed>} */
    private function writeBooks(string $dir, array $raw, array $cats, array $limits, string $shelf): array
    {
        $books = LibraryNormalizer::books($raw, $cats, [
            'max_books' => (int) ($limits['max_books'] ?? 300), 'max_chapters' => (int) ($limits['max_chapters'] ?? 200),
            'max_blocks' => (int) ($limits['max_blocks'] ?? 80), 'max_links' => (int) ($limits['max_links'] ?? 6),
        ]);
        usort($books, fn ($a, $b) => [$a['order'], $a['title_ar']] <=> [$b['order'], $b['title_ar']]);
        $searchMax = (int) ($limits['search_chars'] ?? 8000);
        $paths = ['library/books/catalog.json', 'library/books/search.txt'];
        $catalog = [];
        $lines = [];
        foreach ($books as $b) {
            $id = $b['id'];
            $chapters = $b['chapters'] ?? [];
            $light = [];
            foreach ($chapters as $k => $c) {
                $nav = fn (?array $x) => $x ? ['id' => $x['id'], 'title_ar' => $x['title_ar']] : null;
                $head = ['book' => ['id' => $id, 'title_ar' => $b['title_ar'], 'title_en' => $b['title_en'], 'author_ar' => $b['author_ar']]];
                $this->writeIn("{$dir}/{$id}/chapter/{$c['id']}.json", $head + ['chapter' => $c, 'prev' => $nav($chapters[$k - 1] ?? null), 'next' => $nav($chapters[$k + 1] ?? null)]);
                $paths[] = "library/books/{$id}/chapter/{$c['id']}.json";
                $light[] = array_diff_key($c, ['blocks' => 1, 'sources' => 1]) + ['blocks_count' => count($c['blocks']), 'sources_count' => count($c['sources'] ?? [])];
                $lines[] = $this->line($id, $c['id'], LibraryNormalizer::searchText($c, $searchMax), $c['title_ar'], $b['title_ar']);
            }
            $lines[] = $this->line($id, '-', HadithImporter::fold(implode(' ', [$b['title_ar'], $b['title_en'], $b['author_ar'], $b['author_en'], $b['summary'], implode(' ', $b['tags'])])), $b['title_ar'], $b['title_ar']);
            $meta = array_diff_key($b, ['chapters' => 1]);
            $this->writeIn("{$dir}/{$id}/index.json", ['book' => $meta, 'count' => count($chapters), 'chapters' => $light]);
            $paths[] = "library/books/{$id}/index.json";
            if ($b['kind'] === 'text') {
                $this->writeIn("{$dir}/{$id}/bundle.json", ['book' => $meta, 'count' => count($chapters), 'chapters' => $chapters]);
                $paths[] = "library/books/{$id}/bundle.json";
            }
            $catalog[] = [
                'id' => $id, 'title_ar' => $b['title_ar'], 'title_en' => $b['title_en'], 'author_ar' => $b['author_ar'], 'author_en' => $b['author_en'],
                'category' => $b['category'], 'kind' => $b['kind'], 'lang' => $b['lang'], 'summary' => $b['summary'], 'chapters' => count($chapters),
                'links' => count($b['links']), 'license' => $b['license'], 'tags' => $b['tags'], 'order' => $b['order'],
            ] + (isset($b['year_h']) ? ['year_h' => $b['year_h']] : []);
        }
        $this->writeIn("{$dir}/catalog.json", ['shelf' => $shelf, 'count' => count($catalog), 'categories' => $this->usedCategories($cats, $catalog), 'items' => $catalog]);
        File::put("{$dir}/search.txt", implode("\n", $lines) . "\n");

        return [$books, $paths, ['shelf' => $shelf, 'books' => $books]];
    }

    private function line(string $book, string $chapter, string $norm, string $title, string $bookTitle): string
    {
        $clean = fn (string $s) => str_replace(['|', "\n", "\r"], ' ', $s);

        return implode('|', [$book, $chapter, $clean($norm), $clean($title), $clean($bookTitle)]);
    }

    // ------------------------------------------------------------------ audio

    /** @return array{0:list<array<string,mixed>>,1:list<string>,2:array<string,mixed>} */
    private function writeAudio(string $dir, array $raw, array $cats, array $limits, array $hosts, string $shelf): array
    {
        $series = LibraryNormalizer::series($raw, $cats, $hosts, ['max_series' => (int) ($limits['max_series'] ?? 300), 'max_episodes' => (int) ($limits['max_episodes'] ?? 500)]);
        usort($series, fn ($a, $b) => [$a['order'], $a['title_ar']] <=> [$b['order'], $b['title_ar']]);
        $paths = ['library/audio/catalog.json'];
        $catalog = [];
        foreach ($series as $s) {
            $this->writeIn("{$dir}/series/{$s['id']}.json", ['series' => $s]);
            $paths[] = "library/audio/series/{$s['id']}.json";
            $catalog[] = array_diff_key($s, ['episodes' => 1]);
        }
        $this->writeIn("{$dir}/catalog.json", ['shelf' => $shelf, 'count' => count($catalog), 'categories' => $this->usedCategories($cats, $catalog), 'items' => $catalog]);

        return [$series, $paths, ['shelf' => $shelf, 'series' => $series]];
    }

    // ------------------------------------------------------------------ radio

    /** @return array{0:list<array<string,mixed>>,1:list<string>,2:array<string,mixed>} */
    private function writeRadio(string $dir, array $raw, array $cats, array $limits, array $hosts, string $shelf): array
    {
        $stations = LibraryNormalizer::stations($raw, $cats, $hosts, ['max_stations' => (int) ($limits['max_stations'] ?? 200)]);
        usort($stations, fn ($a, $b) => [$a['order'], $a['name_ar']] <=> [$b['order'], $b['name_ar']]);
        $this->writeIn("{$dir}/catalog.json", ['shelf' => $shelf, 'count' => count($stations), 'categories' => $this->usedCategories($cats, $stations), 'items' => $stations]);

        return [$stations, ['library/radio/catalog.json'], ['shelf' => $shelf, 'stations' => $stations]];
    }

    // ------------------------------------------------------------------ helpers

    /** التصنيفات المستخدمة فعلًا بترتيبها، بالاسم عربي/إنجليزي. @return list<array<string,mixed>> */
    private function usedCategories(array $cats, array $items): array
    {
        $count = [];
        foreach ($items as $it) {
            $count[$it['category']] = ($count[$it['category']] ?? 0) + 1;
        }
        $out = [];
        foreach ($cats as $id => $c) {
            if (isset($count[$id])) {
                $out[] = ['id' => (string) $id, 'name_ar' => (string) ($c['name_ar'] ?? $id), 'name_en' => (string) ($c['name_en'] ?? $id), 'order' => (int) ($c['order'] ?? 99), 'count' => $count[$id]];
            }
        }
        usort($out, fn ($a, $b) => $a['order'] <=> $b['order']);

        return $out;
    }

    /** @return array<string,mixed> */
    private function loadPhp(string $file): array
    {
        $src = require $file;
        if (!is_array($src)) {
            throw new RuntimeException(basename($file) . ' must return an array.');
        }

        return $src;
    }

    private function resolve(string $f): string
    {
        $file = str_starts_with($f, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $f) ? $f : base_path($f);
        if (!is_file($file) || !is_readable($file)) {
            throw new RuntimeException("File not found: {$file}");
        }

        return $file;
    }

    private function swap(string $new, string $cur, string $old): void
    {
        File::deleteDirectory($old);
        if (is_dir($cur)) {
            rename($cur, $old);
        }
        rename($new, $cur);
        File::deleteDirectory($old);
    }

    private function writeIn(string $path, array $data): void
    {
        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode(['success' => true, 'message' => 'OK', 'data' => $data, 'errors' => null, 'meta' => (object) []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function root(): string
    {
        return rtrim((string) config('deen.path'), '/\\');
    }
}
