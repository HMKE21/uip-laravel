<?php

namespace App\Services\Deen;

use RuntimeException;

/**
 * قسم الدين — بند 9: المعرفة الإسلامية (فقه، سيرة، قصص الأنبياء، تاريخ) كنظام محتوى واحد.
 * بيتحقق من ملف المحتوى (JSON) ويطلّعه بشكل ثابت. من غير IO ولا لارافيل (الإعدادات بتتمرّر)، فبيتختبر لوحده.
 *
 * الشكل المقبول:
 * {
 *   "sections": [ {
 *     "id": "fiqh",                                   ← لازم يكون من الأقسام المعرّفة في config('deen.knowledge.sections')
 *     "topics": [ {
 *       "id": "taharah", "title_ar": "الطهارة", "title_en": "…"?,
 *       "entries": [ {
 *         "id": "wudu-obligations", "title_ar": "…", "title_en"?, "summary": "سطرين",
 *         "blocks": [ {"type":"p","text":".."}, {"type":"h","text":".."}, {"type":"list","items":[".."]},
 *                     {"type":"ayah","s":5,"a":6,"to":6}, {"type":"hadith","c":"bukhari","n":"8"},
 *                     {"type":"quote","text":"..","by":".."}, {"type":"note","text":".."} ],
 *         "sources": [ {"title":"..","author":"..","ref":"..","url":".."} ],
 *         "scope": "consensus|madhhab|khilaf", "madhhab": "hanafi|…"   ← الفقه
 *         "when": {"hijri": 2, "ce": 624, "label": "رمضان", "approx": false}   ← السيرة والتاريخ
 *         "prophet": {"name_ar":"..","name_en":".."}                          ← قصص الأنبياء
 *         "tags": [".."], "related": [ {"section":"seerah","id":"badr"} ], "order": 1
 *       } ]
 *     } ]
 *   } ]
 * }
 *
 * قواعد الإسناد (من config لكل قسم): require_sources = كل مادة لازم ليها مرجع واحد على الأقل؛ require_scope (فقه) = نطاق الحكم؛
 * require_when (سيرة/تاريخ) = تاريخ؛ require_ayah (قصص الأنبياء) = فقرة آية واحدة على الأقل. الهدف: مفيش محتوى شرعي من غير إسناد.
 *
 * @phpstan-type Section array{id:string,n:int,topics:list<array<string,mixed>>}
 */
final class KnowledgeNormalizer
{
    public const BLOCK_TYPES = ['p', 'h', 'list', 'ayah', 'hadith', 'quote', 'note'];

    /**
     * @param array<string,mixed> $cfg  من config('deen.knowledge') (sections, limits, scopes, madhhabs)
     * @param callable|null $ayahCount  fn(int $surah): ?int — عدد آيات السورة (افتراضي DeenAudioCache::ayahCount)
     * @param list<string>|null $only   أقسام معيّنة بس (الباقي بيتتجاهل)
     * @return array{sections:list<array<string,mixed>>,entries:int}
     * @throws RuntimeException بكل الأخطاء مجمّعة في رسالة واحدة (أول 15)
     */
    public static function normalize(mixed $raw, array $cfg, ?callable $ayahCount = null, ?array $only = null): array
    {
        if (!is_array($raw) || !isset($raw['sections']) || !is_array($raw['sections']) || !array_is_list($raw['sections'])) {
            throw new RuntimeException('The knowledge file must contain a "sections" list.');
        }
        $ayahCount ??= fn (int $s): ?int => DeenAudioCache::ayahCount($s);
        $defs = (array) ($cfg['sections'] ?? []);
        $lim = (array) ($cfg['limits'] ?? []) + ['max_topics' => 60, 'max_entries' => 600, 'max_blocks' => 60, 'max_ayah_range' => 300];
        $scopes = array_keys((array) ($cfg['scopes'] ?? ['consensus' => 1, 'madhhab' => 1, 'khilaf' => 1]));
        $madhhabs = array_keys((array) ($cfg['madhhabs'] ?? ['hanafi' => 1, 'maliki' => 1, 'shafii' => 1, 'hanbali' => 1]));

        $errors = [];
        $err = function (string $where, string $msg) use (&$errors) {
            $errors[] = "{$where}: {$msg}";
        };
        $out = [];
        $ids = [];        // كل معرّفات المواد: [section][id] = true
        $related = [];    // للتحقق في الآخر
        $count = 0;

        foreach ($raw['sections'] as $si => $sec) {
            $sid = is_array($sec) ? (string) ($sec['id'] ?? '') : '';
            if (!isset($defs[$sid])) {
                $err("sections[{$si}]", "unknown section id '{$sid}' (allowed: " . implode(', ', array_keys($defs)) . ')');
                continue;
            }
            if (isset($out[$sid])) {
                $err("sections[{$si}]", "duplicate section '{$sid}'");
                continue;
            }
            if ($only !== null && !in_array($sid, $only, true)) {
                continue;
            }
            $rule = (array) $defs[$sid];
            $topics = [];
            $tIds = [];
            $topicList = is_array($sec['topics'] ?? null) && array_is_list($sec['topics']) ? $sec['topics'] : [];
            if (!$topicList || count($topicList) > (int) $lim['max_topics']) {
                $err($sid, 'topics list is empty or too long');
                continue;
            }
            foreach ($topicList as $ti => $t) {
                $w = "{$sid}.topics[{$ti}]";
                $tid = is_array($t) ? (string) ($t['id'] ?? '') : '';
                if (!self::slug($tid) || isset($tIds[$tid])) {
                    $err($w, "invalid or duplicate topic id '{$tid}'");
                    continue;
                }
                $tIds[$tid] = true;
                $title = self::str($t['title_ar'] ?? '', 160);
                if ($title === '') {
                    $err($w, 'title_ar is required');
                    continue;
                }
                $entries = [];
                $eList = is_array($t['entries'] ?? null) && array_is_list($t['entries']) ? $t['entries'] : [];
                if (!$eList) {
                    $err($w, 'a topic needs at least one entry');
                    continue;
                }
                foreach ($eList as $ei => $e) {
                    $ew = "{$sid}/{$tid}.entries[{$ei}]";
                    if (++$count > (int) $lim['max_entries']) {
                        $err($ew, 'too many entries');
                        break 3;
                    }
                    $one = self::entry($e, $rule, $lim, $scopes, $madhhabs, $ayahCount, $ew, $err);
                    if ($one === null) {
                        continue;
                    }
                    if (isset($ids[$sid][$one['id']])) {
                        $err($ew, "duplicate entry id '{$one['id']}'");
                        continue;
                    }
                    $ids[$sid][$one['id']] = true;
                    foreach ($one['related'] ?? [] as $r) {
                        $related[] = [$ew, $r];
                    }
                    $entries[] = $one + ['topic' => $tid];
                }
                if ($entries) {
                    $topics[] = ['id' => $tid, 'title_ar' => $title, 'title_en' => self::str($t['title_en'] ?? '', 160), 'entries' => $entries];
                }
            }
            if ($topics) {
                $out[$sid] = ['id' => $sid, 'n' => (int) ($rule['order'] ?? 99), 'topics' => $topics];
            }
        }

        // الروابط بين المواد لازم تكون على مواد موجودة (في نفس الملف). لو القسم المستهدف مش مستورد دلوقتي (--section) بنتجاهل التحقق منه.
        $present = array_column((array) $raw['sections'], 'id');
        foreach ($related as [$w, $r]) {
            if (!in_array($r['section'], $present, true)) {
                $err($w, "related points to unknown section '{$r['section']}'");
            } elseif (isset($ids[$r['section']]) && !isset($ids[$r['section']][$r['id']])) {
                $err($w, "related points to unknown entry '{$r['section']}/{$r['id']}'");
            }
        }

        if ($errors) {
            $more = count($errors) > 15 ? sprintf(' … (+%d more)', count($errors) - 15) : '';
            throw new RuntimeException("Knowledge file has errors:\n- " . implode("\n- ", array_slice($errors, 0, 15)) . $more);
        }
        if (!$out) {
            throw new RuntimeException('No knowledge sections were found to import.');
        }
        uasort($out, fn ($a, $b) => $a['n'] <=> $b['n']);

        return ['sections' => array_values($out), 'entries' => $count];
    }

    /**
     * نص مبسّط للبحث (من غير تشكيل) من مادة: العنوان + الملخص + نصوص الفقرات + الوسوم + اسم النبي.
     * @param array<string,mixed> $entry
     */
    public static function searchText(array $entry): string
    {
        $parts = [(string) ($entry['title_ar'] ?? ''), (string) ($entry['title_en'] ?? ''), (string) ($entry['summary'] ?? '')];
        foreach ((array) ($entry['blocks'] ?? []) as $b) {
            foreach (['text', 'by'] as $k) {
                if (isset($b[$k])) {
                    $parts[] = (string) $b[$k];
                }
            }
            foreach ((array) ($b['items'] ?? []) as $i) {
                $parts[] = (string) $i;
            }
        }
        foreach ((array) ($entry['tags'] ?? []) as $t) {
            $parts[] = (string) $t;
        }
        if (!empty($entry['prophet']['name_ar'])) {
            $parts[] = (string) $entry['prophet']['name_ar'];
        }
        $s = DeenStore::normalizeArabic(implode(' ', $parts));
        $s = str_replace(['ء', '|', "\r", "\n", "\t"], ['', ' ', ' ', ' ', ' '], $s);

        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    // ------------------------------------------------------------------ one entry

    /** @return array<string,mixed>|null */
    private static function entry(mixed $e, array $rule, array $lim, array $scopes, array $madhhabs, callable $ayahCount, string $w, callable $err): ?array
    {
        if (!is_array($e)) {
            $err($w, 'entry must be an object');

            return null;
        }
        $before = 0;
        $bad = function (string $m) use ($err, $w, &$before) {
            $err($w, $m);
            $before++;
        };
        $id = (string) ($e['id'] ?? '');
        if (!self::slug($id)) {
            $bad("invalid entry id '{$id}' (a-z 0-9 and dashes, 2..60)");
        }
        $title = self::str($e['title_ar'] ?? '', 200);
        if ($title === '') {
            $bad('title_ar is required');
        }
        $summary = self::str($e['summary'] ?? '', 600);
        if ($summary === '') {
            $bad('summary is required');
        }

        // ---- blocks
        $blocks = [];
        $hasAyah = false;
        $bl = is_array($e['blocks'] ?? null) && array_is_list($e['blocks']) ? $e['blocks'] : [];
        if (!$bl || count($bl) > (int) $lim['max_blocks']) {
            $bad('blocks list is empty or too long');
        }
        foreach ($bl as $bi => $b) {
            $one = self::block($b, $lim, $ayahCount, "{$w}.blocks[{$bi}]", $err, $before);
            if ($one !== null) {
                $blocks[] = $one;
                $hasAyah = $hasAyah || $one['type'] === 'ayah';
            }
        }

        // ---- sources
        $sources = [];
        foreach ((array) ($e['sources'] ?? []) as $s) {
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
            $sources[] = $row;
        }
        if (!empty($rule['require_sources']) && !$sources && !(!empty($rule['require_ayah']) && $hasAyah)) {
            $bad('at least one source is required in this section');
        }
        if (!empty($rule['require_ayah']) && !$hasAyah) {
            $bad('at least one ayah block is required in this section');
        }

        $row = ['id' => $id, 'title_ar' => $title, 'title_en' => self::str($e['title_en'] ?? '', 200), 'summary' => $summary, 'blocks' => $blocks];
        if ($sources) {
            $row['sources'] = $sources;
        }

        // ---- فقه: نطاق الحكم
        $scope = (string) ($e['scope'] ?? '');
        if (!empty($rule['require_scope']) && $scope === '') {
            $bad('scope is required (' . implode('|', $scopes) . ')');
        }
        if ($scope !== '') {
            if (!in_array($scope, $scopes, true)) {
                $bad("unknown scope '{$scope}'");
            } else {
                $row['scope'] = $scope;
                if ($scope === 'madhhab') {
                    $m = (string) ($e['madhhab'] ?? '');
                    if (!in_array($m, $madhhabs, true)) {
                        $bad('madhhab is required when scope=madhhab (' . implode('|', $madhhabs) . ')');
                    } else {
                        $row['madhhab'] = $m;
                    }
                }
            }
        }

        // ---- سيرة/تاريخ: التاريخ
        $when = self::when($e['when'] ?? null);
        if (!empty($rule['require_when']) && $when === null) {
            $bad('when.hijri is required in this section');
        }
        if ($when !== null) {
            $row['when'] = $when;
        }

        // ---- قصص الأنبياء
        if (isset($e['prophet']) && is_array($e['prophet'])) {
            $pn = self::str($e['prophet']['name_ar'] ?? '', 80);
            if ($pn !== '') {
                $row['prophet'] = ['name_ar' => $pn, 'name_en' => self::str($e['prophet']['name_en'] ?? '', 80)];
            }
        }

        // ---- وسوم وروابط وترتيب
        $tags = [];
        foreach (array_slice((array) ($e['tags'] ?? []), 0, 8) as $t) {
            $t = self::str($t, 40);
            if ($t !== '') {
                $tags[] = $t;
            }
        }
        if ($tags) {
            $row['tags'] = $tags;
        }
        $rel = [];
        foreach (array_slice((array) ($e['related'] ?? []), 0, 12) as $r) {
            if (is_array($r) && self::slug((string) ($r['id'] ?? '')) && self::slug((string) ($r['section'] ?? ''))) {
                $rel[] = ['section' => (string) $r['section'], 'id' => (string) $r['id']];
            }
        }
        if ($rel) {
            $row['related'] = $rel;
        }
        $row['order'] = isset($e['order']) && is_numeric($e['order']) ? (int) $e['order'] : 0;

        return $before > 0 ? null : $row;
    }

    /** @return array<string,mixed>|null */
    private static function block(mixed $b, array $lim, callable $ayahCount, string $w, callable $err, int &$bad): ?array
    {
        $fail = function (string $m) use ($err, $w, &$bad) {
            $err($w, $m);
            $bad++;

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
            case 'quote':
                $t = self::str($b['text'] ?? '', 2000);
                if ($t === '') {
                    return $fail('text is required');
                }
                $r = ['type' => 'quote', 'text' => $t];
                $by = self::str($b['by'] ?? '', 200);
                if ($by !== '') {
                    $r['by'] = $by;
                }

                return $r;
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
                if ($max === null || $a < 1 || $a > $max || $to < $a || $to > $max) {
                    return $fail("invalid ayah reference {$s}:{$a}-{$to}");
                }
                if ($to - $a + 1 > (int) $lim['max_ayah_range']) {
                    return $fail('ayah range is too long');
                }

                return ['type' => 'ayah', 's' => $s, 'a' => $a, 'to' => $to];
        }

        return $fail('unsupported block');
    }

    /** @return array<string,mixed>|null */
    private static function when(mixed $w): ?array
    {
        if (!is_array($w) || !isset($w['hijri']) || !is_numeric($w['hijri'])) {
            return null;
        }
        $h = (int) $w['hijri'];
        if ($h < -200 || $h > 2000) {
            return null;
        }
        $row = ['hijri' => $h];
        if (isset($w['ce']) && is_numeric($w['ce']) && (int) $w['ce'] > -1000 && (int) $w['ce'] < 3000) {
            $row['ce'] = (int) $w['ce'];
        }
        $label = self::str($w['label'] ?? '', 120);
        if ($label !== '') {
            $row['label'] = $label;
        }
        if (!empty($w['approx'])) {
            $row['approx'] = true;
        }
        if (isset($w['end_hijri']) && is_numeric($w['end_hijri']) && (int) $w['end_hijri'] >= $h && (int) $w['end_hijri'] <= 2000) {
            $row['end_hijri'] = (int) $w['end_hijri'];
        }

        return $row;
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
