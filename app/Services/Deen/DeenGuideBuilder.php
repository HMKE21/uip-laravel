<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * قسم الدين — بند 10 و11: بناء ملفات الأدلة (seasons / learn) ومجموعات الأسئلة (quiz) لملفات ثابتة + تسجيلها كمصادر مراجعة.
 *
 * دليل (storage/app/deen/<domain>/<code>):
 *   bundle.json         الدليل كله: بيانات منظّمة (data) + الأقسام بفقراتها ومراجعها (الأوفلاين + المراجعة)
 *   index.json          فهرس: الأقسام (عنوان + ملخص + أعداد) من غير الفقرات — خفيف للقائمة
 *   data.json           البيانات المنظّمة بس (الزكاة/الصيام/…): الحسابات نفسها على جهاز المستخدم
 *   section/<id>.json   قسم واحد كامل + السابق/التالي
 *   search.txt          فهرس بحث:  id|normalized|title
 * مجموعة أسئلة (storage/app/deen/quiz/<set>):
 *   questions.json      كل أسئلة المجموعة مع الإجابة والتعليل
 *
 * التبديل ذري لكل دليل/مجموعة (مجلد .new ثم rename)، ولو أي خطأ في الملف مفيش حاجة بتتغيّر. كل مصدر بصمته sha256 على محتواه الفعلي:
 * تغيير المحتوى ← المصدر يرجع مسودة ويحتاج اعتماد من جديد (نفس قاعدة F3).
 */
class DeenGuideBuilder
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

    // ------------------------------------------------------------------ guides

  /**
   * @param string $domain seasons | learn
   * @param array{files?:?list<string>,codes?:?list<string>,actor_id?:?int} $opt
   * @return list<array<string,mixed>> مدخلات المصادر في المانيفست (دليل لكل مدخل)
   */
  public function buildGuides(string $domain, array $opt = []): array
  {
    if (!in_array($domain, DeenDomains::GUIDES, true)) {
      throw new RuntimeException("Not a guide domain: {$domain}");
    }
    $cfg = (array) config("deen.{$domain}", []);
    $files = ($opt['files'] ?? null) ?: (array) ($cfg['files'] ?? []);
    if (!$files) {
      throw new RuntimeException("No content files configured for {$domain}.");
    }
    $only = ($opt['codes'] ?? null) ?: null;
    $worship = $this->worshipIds();
    $entries = [];
    $seen = [];
    foreach ($files as $f) {
      $file = $this->resolve((string) $f);
      $src = $this->loadPhp($file);
      $guides = $src['guides'] ?? null;
      if (!is_array($guides) || !$guides) {
        throw new RuntimeException(basename($file) . ": 'guides' must be a non-empty map of code => guide.");
      }
      foreach ($guides as $code => $g) {
        $code = (string) $code;
        if ($only && !in_array($code, $only, true)) {
          continue;
        }
        if (!DeenDomains::validContentCode($code) || isset($seen[$code]) || !is_array($g)) {
          throw new RuntimeException(basename($file) . ": invalid or duplicate guide code '{$code}'.");
        }
        $seen[$code] = true;
        $entries[] = $this->writeGuide($domain, $code, $g, $src, $cfg, $worship);
      }
    }
    if (!$entries) {
      throw new RuntimeException('No guide matched (check --code).');
    }
    $m = $this->builder->publish($domain, $entries, [], $opt['actor_id'] ?? null);

    return $this->merge($entries, $m);
  }

  /**
   * @param array<string,mixed> $g
   * @param array<string,mixed> $src ملف المحتوى (الترخيص والإسناد على مستوى الملف)
   * @param array<string,mixed> $cfg
   * @param list<string>|null $worship
   * @return array<string,mixed>
   */
  private function writeGuide(string $domain, string $code, array $g, array $src, array $cfg, ?array $worship): array
  {
    $limits = (array) ($cfg['limits'] ?? []);
    $sections = GuideNormalizer::sections($g['sections'] ?? null, [
      'require_sources' => true,
      'max_sections'    => (int) ($limits['max_sections'] ?? 60),
      'max_blocks'      => (int) ($limits['max_blocks'] ?? 60),
    ], null, "{$domain}/{$code}");
    $data = null;
    if (isset($g['data'])) {
      $data = $domain === DeenDomains::SEASONS
        ? SeasonsDataValidator::validate($code, $g['data'], $worship)
        : self::plainData($code, $g['data']);
    }
    usort($sections, fn($a, $b) => ($a['order'] ?? 9999) <=> ($b['order'] ?? 9999));   // usort ثابتة في PHP 8

    $name_ar = trim((string) ($g['name_ar'] ?? ''));
    if ($name_ar === '') {
      throw new RuntimeException("{$domain}/{$code}: name_ar is required.");
    }
    $head = [
      'domain' => $domain,
      'code' => $code,
      'name_ar' => $name_ar,
      'name_en' => trim((string) ($g['name_en'] ?? '')),
      'icon' => preg_match('/^[a-z0-9-]{1,30}$/', (string) ($g['icon'] ?? '')) ? (string) $g['icon'] : '',
    ];
    $order = max(0, min(999, (int) ($g['order'] ?? 99)));

    $root = $this->root() . "/{$domain}";
    $new = "{$root}/{$code}.new";
    $cur = "{$root}/{$code}";
    $old = "{$root}/{$code}.old";
    File::deleteDirectory($new);
    File::ensureDirectoryExists($new . '/section');

    $files = ["{$domain}/{$code}/bundle.json", "{$domain}/{$code}/index.json", "{$domain}/{$code}/search.txt"];
    if ($data !== null) {
      $files[] = "{$domain}/{$code}/data.json";
    }
    $light = [];
    $lines = [];
    foreach ($sections as $k => $s) {
      $prev = $sections[$k - 1] ?? null;
      $next = $sections[$k + 1] ?? null;
      $nav = fn(?array $x) => $x ? ['id' => $x['id'], 'title_ar' => $x['title_ar']] : null;
      $this->writeIn("{$new}/section/{$s['id']}.json", $head + ['section' => $s, 'prev' => $nav($prev), 'next' => $nav($next)]);
      $files[] = "{$domain}/{$code}/section/{$s['id']}.json";
      $hasAyah = false;
      foreach ($s['blocks'] as $b) {
        $hasAyah = $hasAyah || $b['type'] === 'ayah';
      }
      $light[] = array_diff_key($s, ['blocks' => 1, 'sources' => 1]) + [
        'blocks_count' => count($s['blocks']),
        'sources_count' => count($s['sources'] ?? []),
        'has_ayah' => $hasAyah,
      ];
      $lines[] = $s['id'] . '|' . self::searchText($s) . '|' . str_replace(['|', "\n", "\r"], ' ', $s['title_ar']);
    }
    $this->writeIn("{$new}/index.json", $head + ['count' => count($sections), 'has_data' => $data !== null, 'sections' => $light]);
    $this->writeIn("{$new}/bundle.json", $head + ['count' => count($sections), 'data' => $data, 'sections' => $sections]);
    if ($data !== null) {
      $this->writeIn("{$new}/data.json", $head + ['data' => $data]);
    }
    File::put("{$new}/search.txt", implode("\n", $lines) . "\n");

    $sha = DeenContentBuilder::fingerprint($head + ['data' => $data, 'sections' => $sections]);
    $this->swap($new, $cur, $old);

    return [
      'key' => DeenDomains::guideKey($domain, $code),
      'domain' => $domain,
      'type' => 'guide',
      'code' => $code,
      'name_ar' => $name_ar,
      'name_en' => $head['name_en'],
      'source_url' => (string) ($src['source_url'] ?? ''),
      'license' => (string) ($src['license'] ?? ''),
      'license_url' => (string) ($src['license_url'] ?? ''),
      'attribution' => (string) ($src['attribution'] ?? ''),
      'notice' => (string) ($src['notice'] ?? ''),
      'sha256' => $sha,
      'items' => count($sections),
      'fetched_at' => gmdate('c'),
      'status' => 'draft',
      'files' => $files,
      'icon' => $head['icon'],
      'order' => $order,
      'has_data' => $data !== null,
    ];
  }

  /** بيانات دليل مش مواسم (التعلم): بس حجم وشكل. @return array<string,mixed> */
  private static function plainData(string $code, mixed $data): array
  {
    $json = is_array($data) ? json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : false;
    if ($json === false || strlen($json) > SeasonsDataValidator::MAX_BYTES) {
      throw new RuntimeException("{$code}: data must be an object under " . SeasonsDataValidator::MAX_BYTES . ' bytes.');
    }

    return $data;
  }

    // ------------------------------------------------------------------ quiz

  /**
   * @param array{files?:?list<string>,sets?:?list<string>,actor_id?:?int} $opt
   * @return list<array<string,mixed>> مدخلات المصادر في المانيفست (مجموعة لكل مدخل)
   */
  public function buildQuiz(array $opt = []): array
  {
    $cfg = (array) config('deen.quiz', []);
    $files = ($opt['files'] ?? null) ?: (array) ($cfg['files'] ?? []);
    if (!$files) {
      throw new RuntimeException('No quiz files configured.');
    }
    $only = ($opt['sets'] ?? null) ?: null;
    $entries = [];
    $seen = [];
    foreach ($files as $f) {
      $file = $this->resolve((string) $f);
      $src = $this->loadPhp($file);
      $set = (string) ($src['set'] ?? '');
      if (!DeenDomains::validContentCode($set) || isset($seen[$set])) {
        throw new RuntimeException(basename($file) . ": invalid or duplicate set '{$set}'.");
      }
      $seen[$set] = true;
      if ($only && !in_array($set, $only, true)) {
        continue;
      }
      $entries[] = $this->writeQuizSet($set, $src, $cfg);
    }
    if (!$entries) {
      throw new RuntimeException('No quiz set matched (check --set).');
    }
    $m = $this->builder->publish(DeenDomains::QUIZ, $entries, [], $opt['actor_id'] ?? null);

    return $this->merge($entries, $m);
  }

  /** @param array<string,mixed> $src @param array<string,mixed> $cfg @return array<string,mixed> */
  private function writeQuizSet(string $set, array $src, array $cfg): array
  {
    $name_ar = trim((string) ($src['name_ar'] ?? ''));
    if ($name_ar === '') {
      throw new RuntimeException("quiz/{$set}: name_ar is required.");
    }
    $questions = GuideNormalizer::questions($src['questions'] ?? null, [$set => $name_ar]);
    $min = (int) ($cfg['min_questions'] ?? 10);
    if (count($questions) < $min) {
      throw new RuntimeException("quiz/{$set}: needs at least {$min} questions (has " . count($questions) . ').');
    }
    $head = [
      'domain' => DeenDomains::QUIZ,
      'set' => $set,
      'name_ar' => $name_ar,
      'name_en' => trim((string) ($src['name_en'] ?? '')),
      'icon' => preg_match('/^[a-z0-9-]{1,30}$/', (string) ($src['icon'] ?? '')) ? (string) $src['icon'] : '',
      'guide' => preg_match('/^[a-z0-9-]{2,40}$/', (string) ($src['guide'] ?? '')) ? (string) $src['guide'] : null,   // دليل التعلم المرتبط (للمراجعة بعد الغلط)
    ];
    $levels = [1 => 0, 2 => 0, 3 => 0];
    foreach ($questions as $q) {
      $levels[$q['level']]++;
    }
    $root = $this->root() . '/quiz';
    $new = "{$root}/{$set}.new";
    $cur = "{$root}/{$set}";
    $old = "{$root}/{$set}.old";
    File::deleteDirectory($new);
    File::ensureDirectoryExists($new);
    $this->writeIn("{$new}/questions.json", $head + ['count' => count($questions), 'levels' => $levels, 'questions' => $questions]);
    $sha = DeenContentBuilder::fingerprint($head + ['questions' => $questions]);
    $this->swap($new, $cur, $old);

    return [
      'key' => DeenDomains::quizKey($set),
      'domain' => DeenDomains::QUIZ,
      'type' => 'quiz',
      'code' => $set,
      'name_ar' => $name_ar,
      'name_en' => $head['name_en'],
      'source_url' => (string) ($src['source_url'] ?? ''),
      'license' => (string) ($src['license'] ?? ''),
      'license_url' => (string) ($src['license_url'] ?? ''),
      'attribution' => (string) ($src['attribution'] ?? ''),
      'notice' => (string) ($src['notice'] ?? ''),
      'sha256' => $sha,
      'items' => count($questions),
      'fetched_at' => gmdate('c'),
      'status' => 'draft',
      'files' => ["quiz/{$set}/questions.json"],
      'icon' => $head['icon'],
      'order' => max(0, min(999, (int) ($src['order'] ?? 99))),
      'guide' => $head['guide'],
    ];
  }

    // ------------------------------------------------------------------ helpers

  /** نص البحث لقسم دليل (عنوان + ملخص + فقرات نصية)، من غير تشكيل. */
  public static function searchText(array $s): string
  {
    $parts = [(string) ($s['title_ar'] ?? ''), (string) ($s['title_en'] ?? ''), (string) ($s['summary'] ?? '')];
    foreach ((array) ($s['blocks'] ?? []) as $b) {
      foreach (['text', 'rule'] as $k) {
        if (isset($b[$k])) {
          $parts[] = (string) $b[$k];
        }
      }
      foreach ((array) ($b['items'] ?? []) as $i) {
        $parts[] = (string) $i;
      }
      foreach ((array) ($b['rows'] ?? []) as $row) {
        $parts[] = implode(' ', array_map('strval', (array) $row));
      }
    }

    return HadithImporter::fold(implode(' ', $parts));
  }

  /** @return list<string>|null معرّفات كتالوج العبادات (للتحقق من خطة رمضان)؛ null لو الكتالوج مش موجود. */
  private function worshipIds(): ?array
  {
    $items = (array) config('deen_content.worship.items', []);
    $ids = [];
    foreach ($items as $it) {
      if (is_array($it) && isset($it['id'])) {
        $ids[] = (string) $it['id'];
      }
    }

    return $ids ?: null;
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

  /**
   * @param list<array<string,mixed>> $entries
   * @param array<string,mixed> $manifest
   * @return list<array<string,mixed>> نفس المدخلات بعد ما حالتها اتحدّثت من المراجعة
   */
  private function merge(array $entries, array $manifest): array
  {
    $byKey = [];
    foreach ((array) $manifest['sources'] as $s) {
      $byKey[(string) ($s['key'] ?? '')] = $s;
    }

    return array_map(fn($e) => $byKey[$e['key']] ?? $e, $entries);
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
