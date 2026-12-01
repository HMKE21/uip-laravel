<?php

namespace App\Services\Deen;

use RuntimeException;

/**
 * قسم الدين — بند 10 و11: التحقق من محتوى الأدلة (المواسم: زكاة/صيام/رمضان/حج، والتعلم: دروس التجويد) والاختبارات.
 * من غير IO ولا لارافيل (عدد آيات السورة بيتمرّر)، فبيتختبر لوحده.
 *
 * فقرات الدليل (blocks): p | h | list | note | ayah {s,a,to?} | hadith {c,n} | table {head,rows} | ex {text,rule?,s?,a?}
 *   ex = مثال تطبيقي (كلمة/عبارة + اسم الحكم + موضع الآية اختياري) — لدروس التجويد.
 *
 * قاعدة الإسناد: require_sources = كل قسم لازم يكون ليه مرجع واحد على الأقل (أو فقرة آية). مفيش محتوى شرعي من غير إسناد.
 */
final class GuideNormalizer
{
    public const BLOCK_TYPES = ['p', 'h', 'list', 'note', 'ayah', 'hadith', 'table', 'ex'];

    /**
     * @param mixed $raw قائمة أقسام
     * @param array{require_sources?:bool,max_sections?:int,max_blocks?:int} $opt
     * @param callable|null $ayahCount fn(int $surah): ?int
     * @return list<array<string,mixed>>
     * @throws RuntimeException بكل الأخطاء مجمّعة (أول 15)
     */
    public static function sections(mixed $raw, array $opt = [], ?callable $ayahCount = null, string $where = 'sections'): array
    {
        $ayahCount ??= fn (int $s): ?int => DeenAudioCache::ayahCount($s);
        $maxSections = (int) ($opt['max_sections'] ?? 60);
        $maxBlocks = (int) ($opt['max_blocks'] ?? 60);
        if (!is_array($raw) || !array_is_list($raw) || !$raw || count($raw) > $maxSections) {
            throw new RuntimeException("{$where}: must be a non-empty list (max {$maxSections}).");
        }
        $errors = [];
        $err = function (string $w, string $m) use (&$errors) {
            $errors[] = "{$w}: {$m}";
        };
        $out = [];
        $seen = [];
        foreach ($raw as $i => $s) {
            $w = "{$where}[{$i}]";
            if (!is_array($s)) {
                $err($w, 'must be an object');
                continue;
            }
            $id = (string) ($s['id'] ?? '');
            if (!self::slug($id) || isset($seen[$id])) {
                $err($w, "invalid or duplicate id '{$id}'");
                continue;
            }
            $seen[$id] = true;
            $before = count($errors);
            $title = self::str($s['title_ar'] ?? '', 200);
            $summary = self::str($s['summary'] ?? '', 600);
            if ($title === '') {
                $err($w, 'title_ar is required');
            }
            if ($summary === '') {
                $err($w, 'summary is required');
            }
            $bl = is_array($s['blocks'] ?? null) && array_is_list($s['blocks']) ? $s['blocks'] : [];
            if (!$bl || count($bl) > $maxBlocks) {
                $err($w, 'blocks list is empty or too long');
            }
            $blocks = [];
            $hasAyah = false;
            foreach ($bl as $bi => $b) {
                $one = self::block($b, $ayahCount, "{$w}.blocks[{$bi}]", $err);
                if ($one !== null) {
                    $blocks[] = $one;
                    $hasAyah = $hasAyah || $one['type'] === 'ayah';
                }
            }
            $sources = self::sourceList($s['sources'] ?? []);
            if (!empty($opt['require_sources']) && !$sources && !$hasAyah) {
                $err($w, 'at least one source is required');
            }
            if (count($errors) > $before) {
                continue;
            }
            $row = ['id' => $id, 'title_ar' => $title, 'title_en' => self::str($s['title_en'] ?? '', 200), 'summary' => $summary, 'blocks' => $blocks];
            if ($sources) {
                $row['sources'] = $sources;
            }
            foreach (['level' => 3, 'order' => 9999] as $k => $max) {
                if (isset($s[$k]) && is_numeric($s[$k])) {
                    $row[$k] = max(0, min($max, (int) $s[$k]));
                }
            }
            $out[] = $row;
        }
        self::fail($errors, 'Guide content has errors');

        return $out;
    }

    /**
     * أسئلة الاختيار من متعدد.
     * سؤال: {id, set, q, options:[..2-5], a:<index>, explain, level?, ref?:{s,a}|"نص", tags?}
     *
     * @param array<string,string> $sets  [set id => اسم عربي] المسموح بها
     * @return list<array<string,mixed>>
     */
    public static function questions(mixed $raw, array $sets, ?callable $ayahCount = null): array
    {
        $ayahCount ??= fn (int $s): ?int => DeenAudioCache::ayahCount($s);
        if (!is_array($raw) || !array_is_list($raw) || !$raw || count($raw) > 2000) {
            throw new RuntimeException('questions: must be a non-empty list (max 2000).');
        }
        $errors = [];
        $out = [];
        $seen = [];
        foreach ($raw as $i => $q) {
            $w = "questions[{$i}]";
            $bad = function (string $m) use (&$errors, $w) {
                $errors[] = "{$w}: {$m}";
            };
            if (!is_array($q)) {
                $bad('must be an object');
                continue;
            }
            $before = count($errors);
            $id = (string) ($q['id'] ?? '');
            if (!self::slug($id) || isset($seen[$id])) {
                $bad("invalid or duplicate id '{$id}'");
            }
            $seen[$id] = true;
            $set = (string) ($q['set'] ?? '');
            if (!isset($sets[$set])) {
                $bad("unknown set '{$set}'");
            }
            $text = self::str($q['q'] ?? '', 400);
            if ($text === '') {
                $bad('q is required');
            }
            $opts = [];
            foreach ((array) ($q['options'] ?? []) as $o) {
                $o = self::str($o, 200);
                if ($o !== '') {
                    $opts[] = $o;
                }
            }
            if (count($opts) < 2 || count($opts) > 5 || count(array_unique($opts)) !== count($opts)) {
                $bad('options must be 2..5 distinct non-empty choices');
            }
            $a = $q['a'] ?? null;
            if (!is_int($a) || $a < 0 || $a >= count($opts)) {
                $bad('a must be the index of the correct option');
            }
            $explain = self::str($q['explain'] ?? '', 800);
            if ($explain === '') {
                $bad('explain is required (every answer needs a reason)');
            }
            $row = ['id' => $id, 'set' => $set, 'q' => $text, 'options' => $opts, 'a' => $a, 'explain' => $explain,
                'level' => max(1, min(3, (int) ($q['level'] ?? 1)))];
            $ref = $q['ref'] ?? null;
            if (is_array($ref)) {
                $s = (int) ($ref['s'] ?? 0);
                $ay = (int) ($ref['a'] ?? 0);
                $max = $ayahCount($s);
                if ($max === null || $ay < 1 || $ay > $max) {
                    $bad("invalid ayah ref {$s}:{$ay}");
                } else {
                    $row['ref'] = ['s' => $s, 'a' => $ay];
                }
            } elseif (is_string($ref) && trim($ref) !== '') {
                $row['ref'] = self::str($ref, 200);
            }
            if (count($errors) === $before) {
                $out[] = $row;
            }
        }
        self::fail($errors, 'Quiz file has errors');

        return $out;
    }

    // ------------------------------------------------------------------ internals

    /** @return list<array<string,string>> */
    public static function sourceList(mixed $raw): array
    {
        $out = [];
        foreach ((array) $raw as $s) {
            if (!is_array($s)) {
                continue;
            }
            $t = self::str($s['title'] ?? '', 200);
            if ($t === '') {
                continue;
            }
            $row = ['title' => $t];
            foreach (['author' => 160, 'ref' => 200] as $k => $max) {
                $v = self::str($s[$k] ?? '', $max);
                if ($v !== '') {
                    $row[$k] = $v;
                }
            }
            $url = trim((string) ($s['url'] ?? ''));
            if ($url !== '' && preg_match('#^https?://[^\s<>"]{3,400}$#i', $url)) {
                $row['url'] = $url;
            }
            $out[] = $row;
        }

        return $out;
    }

    /** @return array<string,mixed>|null */
    private static function block(mixed $b, callable $ayahCount, string $w, callable $err): ?array
    {
        $fail = function (string $m) use ($err, $w) {
            $err($w, $m);

            return null;
        };
        if (!is_array($b)) {
            return $fail('block must be an object');
        }
        $type = (string) ($b['type'] ?? '');
        if (!in_array($type, self::BLOCK_TYPES, true)) {
            return $fail("unknown block type '{$type}'");
        }
        switch ($type) {
            case 'p':
            case 'note':
                $t = self::str($b['text'] ?? '', 4000);

                return $t === '' ? $fail('text is required') : ['type' => $type, 'text' => $t];
            case 'h':
                $t = self::str($b['text'] ?? '', 200);

                return $t === '' ? $fail('text is required') : ['type' => 'h', 'text' => $t];
            case 'list':
                $items = [];
                foreach (array_slice((array) ($b['items'] ?? []), 0, 40) as $i) {
                    $i = self::str($i, 1000);
                    if ($i !== '') {
                        $items[] = $i;
                    }
                }

                return $items ? ['type' => 'list', 'items' => $items] : $fail('items are required');
            case 'hadith':
                $c = (string) ($b['c'] ?? '');
                $n = trim((string) ($b['n'] ?? ''));
                if (!DeenDomains::validCode($c) || !preg_match('/^[0-9A-Za-z.]{1,12}$/', $n)) {
                    return $fail('hadith block needs c (collection code) and n (number)');
                }

                return ['type' => 'hadith', 'c' => $c, 'n' => $n];
            case 'ayah':
                $s = (int) ($b['s'] ?? 0);
                $a = (int) ($b['a'] ?? 0);
                $to = (int) ($b['to'] ?? $a);
                $max = $ayahCount($s);
                if ($max === null || $a < 1 || $a > $max || $to < $a || $to > $max || $to - $a + 1 > 40) {
                    return $fail("invalid ayah reference {$s}:{$a}-{$to}");
                }

                return ['type' => 'ayah', 's' => $s, 'a' => $a, 'to' => $to];
            case 'table':
                $head = array_values(array_filter(array_map(fn ($h) => self::str($h, 120), (array) ($b['head'] ?? [])), fn ($h) => $h !== ''));
                $rows = [];
                foreach (array_slice((array) ($b['rows'] ?? []), 0, 60) as $r) {
                    $r = array_values(array_map(fn ($c) => self::str($c, 400), (array) $r));
                    if (count($r) !== count($head)) {
                        return $fail('every table row must match the head columns');
                    }
                    $rows[] = $r;
                }
                if (count($head) < 2 || count($head) > 8 || !$rows) {
                    return $fail('table needs 2..8 columns and at least one row');
                }

                return ['type' => 'table', 'head' => $head, 'rows' => $rows];
            case 'ex':
                $t = self::str($b['text'] ?? '', 300);
                if ($t === '') {
                    return $fail('text is required');
                }
                $r = ['type' => 'ex', 'text' => $t];
                $rule = self::str($b['rule'] ?? '', 200);
                if ($rule !== '') {
                    $r['rule'] = $rule;
                }
                if (isset($b['s'])) {
                    $s = (int) $b['s'];
                    $a = (int) ($b['a'] ?? 0);
                    $max = $ayahCount($s);
                    if ($max === null || $a < 1 || $a > $max) {
                        return $fail("invalid ayah reference {$s}:{$a}");
                    }
                    $r['s'] = $s;
                    $r['a'] = $a;
                }

                return $r;
        }

        return $fail('unsupported block');
    }

    /** @param list<string> $errors */
    private static function fail(array $errors, string $title): void
    {
        if ($errors) {
            $more = count($errors) > 15 ? sprintf(' … (+%d more)', count($errors) - 15) : '';
            throw new RuntimeException($title . ":\n- " . implode("\n- ", array_slice($errors, 0, 15)) . $more);
        }
    }

    public static function slug(string $s): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9-]{1,59}$/', $s);
    }

    private static function str(mixed $v, int $max): string
    {
        if (!is_string($v) && !is_int($v)) {
            return '';
        }

        return mb_substr(AdhkarNormalizer::clean((string) $v), 0, $max);
    }
}
