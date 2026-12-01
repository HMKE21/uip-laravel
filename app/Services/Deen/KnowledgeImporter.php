<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * قسم الدين — بند 9: استيراد المعرفة الإسلامية لملفات ثابتة (storage/app/deen/knowledge/<section>) + تسجيل كل قسم كمصدر مراجعة مستقل.
 *
 *   knowledge/manifest.json                مصادر المجال (مصدر لكل قسم: knowledge-fiqh / -seerah / -prophets / -history)
 *   knowledge/<section>/index.json         فهرس القسم: المواضيع والمواد (عنوان + ملخص + تاريخ/نطاق) من غير الفقرات — خفيف للقائمة
 *   knowledge/<section>/entry/<id>.json    مادة واحدة كاملة + السابق/التالي في موضوعها
 *   knowledge/<section>/bundle.json        القسم كله في ملف واحد (الأوفلاين + المراجعة)
 *   knowledge/<section>/search.txt         فهرس بحث:  id|normalized|title
 * التحقق كله في KnowledgeNormalizer (إسناد إجباري، مراجع آيات صحيحة، تواريخ…). التبديل ذري لكل قسم، ولو أي خطأ في الملف مفيش حاجة بتتغيّر.
 */
class KnowledgeImporter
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
     * @param array{file?:?string,sections?:?list<string>,actor_id?:?int} $opt
     * @return list<array<string,mixed>> مدخلات المصادر في المانيفست (قسم لكل مدخل)
     */
    public function run(array $opt = []): array
    {
        $cfg = (array) config('deen.knowledge', []);
        $file = (string) ($opt['file'] ?? '');
        if ($file === '') {
            $file = base_path((string) ($cfg['seed_file'] ?? ''));
        }
        if (!is_file($file) || !is_readable($file)) {
            throw new RuntimeException("File not found: {$file}");
        }
        $raw = (string) file_get_contents($file);
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        $json = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('The knowledge file is not valid JSON: ' . json_last_error_msg());
        }
        $only = ($opt['sections'] ?? null) ?: null;
        $res = KnowledgeNormalizer::normalize($json, $cfg, null, $only);
        $this->say(sprintf('parsed OK: %d sections, %d entries', count($res['sections']), $res['entries']));

        $root = rtrim((string) config('deen.path'), '/\\');
        $entries = [];
        foreach ($res['sections'] as $sec) {
            $entries[] = $this->writeSection($root, $sec, $cfg);
        }
        $m = $this->builder->publish(DeenDomains::KNOWLEDGE, $entries, [], $opt['actor_id'] ?? null);
        $byKey = [];
        foreach ((array) $m['sources'] as $s) {
            $byKey[(string) ($s['key'] ?? '')] = $s;
        }

        return array_map(fn ($e) => $byKey[$e['key']] ?? $e, $entries);
    }

    /** @param array<string,mixed> $sec @param array<string,mixed> $cfg @return array<string,mixed> */
    private function writeSection(string $root, array $sec, array $cfg): array
    {
        $id = (string) $sec['id'];
        $def = (array) ($cfg['sections'][$id] ?? []);
        $dir = $root . '/knowledge';
        $new = $dir . "/{$id}.new";
        $cur = $dir . "/{$id}";
        $old = $dir . "/{$id}.old";
        File::deleteDirectory($new);
        File::ensureDirectoryExists($new . '/entry');

        $head = ['section' => $id, 'name_ar' => (string) ($def['name_ar'] ?? $id), 'name_en' => (string) ($def['name_en'] ?? $id), 'icon' => (string) ($def['icon'] ?? '')];
        $topicsIndex = [];
        $files = ["knowledge/{$id}/bundle.json", "knowledge/{$id}/index.json", "knowledge/{$id}/search.txt"];
        $searchLines = [];
        $total = 0;
        foreach ($sec['topics'] as $ti => $t) {
            usort($sec['topics'][$ti]['entries'], fn ($a, $b) => $a['order'] <=> $b['order']);   // usort ثابتة في PHP 8: نفس الترتيب لو الأرقام متساوية
        }
        foreach ($sec['topics'] as $t) {
            $list = $t['entries'];
            $light = [];
            foreach ($list as $k => $e) {
                $prev = $list[$k - 1] ?? null;
                $next = $list[$k + 1] ?? null;
                $nav = fn (?array $x) => $x ? ['id' => $x['id'], 'title_ar' => $x['title_ar']] : null;
                $this->writeIn($new . '/entry/' . $e['id'] . '.json', $head + [
                    'topic' => ['id' => $t['id'], 'title_ar' => $t['title_ar'], 'title_en' => $t['title_en']],
                    'entry' => $e, 'prev' => $nav($prev), 'next' => $nav($next),
                ]);
                $files[] = "knowledge/{$id}/entry/{$e['id']}.json";
                $light[] = array_diff_key($e, ['blocks' => 1, 'sources' => 1]) + ['sources_count' => count($e['sources'] ?? []), 'blocks_count' => count($e['blocks'])];
                $searchLines[] = $e['id'] . '|' . KnowledgeNormalizer::searchText($e) . '|' . str_replace(['|', "\n", "\r"], ' ', $e['title_ar']);
                $total++;
            }
            $topicsIndex[] = ['id' => $t['id'], 'title_ar' => $t['title_ar'], 'title_en' => $t['title_en'], 'entries' => $light];
        }
        $topicsFull = $sec['topics'];
        $this->writeIn($new . '/index.json', $head + ['count' => $total, 'topics' => $topicsIndex]);
        $this->writeIn($new . '/bundle.json', $head + ['count' => $total, 'topics' => $topicsFull]);
        File::put($new . '/search.txt', implode("\n", $searchLines) . "\n");

        $sha = DeenContentBuilder::fingerprint($head + ['topics' => $topicsFull]);
        File::deleteDirectory($old);
        if (is_dir($cur)) {
            rename($cur, $old);
        }
        rename($new, $cur);
        File::deleteDirectory($old);

        return [
            'key' => DeenDomains::knowledgeKey($id), 'domain' => DeenDomains::KNOWLEDGE, 'type' => 'knowledge', 'code' => $id,
            'name_ar' => $head['name_ar'], 'name_en' => $head['name_en'],
            'source_url' => (string) ($cfg['source_url'] ?? ''), 'license' => (string) ($cfg['license'] ?? ''), 'license_url' => (string) ($cfg['license_url'] ?? ''),
            'attribution' => (string) ($cfg['attribution'] ?? ''), 'notice' => (string) ($cfg['notice'] ?? ''),
            'sha256' => $sha, 'items' => $total, 'fetched_at' => gmdate('c'), 'status' => 'draft', 'files' => $files,
            'topics' => count($sec['topics']), 'icon' => $head['icon'], 'order' => (int) ($def['order'] ?? 99),
        ];
    }

    private function writeIn(string $path, array $data): void
    {
        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode(['success' => true, 'message' => 'OK', 'data' => $data, 'errors' => null, 'meta' => (object) []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
