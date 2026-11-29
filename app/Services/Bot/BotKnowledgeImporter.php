<?php

namespace App\Services\Bot;

use App\Models\BotKnowledge;
use Illuminate\Support\Facades\Log;

/**
 * بيبني قاعدة معرفة البوت (bot_knowledge) من مصدرين:
 *   1) ملفات JSON مكتوبة يدويًا (عربي + إنجليزي) في database/seeders/data/kb/*.json
 *   2) أدلة البوابات الموجودة في المنصة (database/data/guides/*.php) — كل عنصر دليل بيتحوّل لموضوع في القاعدة،
 *      فالبوت بيفضل متزامن مع الأدلة الفعلية للمنصة من غير تكرار كتابة.
 * آمن للتشغيل أكتر من مرة (upsert بالـ slug). الـ is_active وعدادات الاستخدام بتتحفظ، ومفيش حذف إلا بـ --prune للأدلة بس.
 */
class BotKnowledgeImporter
{
    /** بوابة => [audience (null = للكل), اسمها عربي، اسمها إنجليزي، كلمات مفتاحية] */
    private const PORTALS = [
        'student'        => [null, 'بوابة الطالب', 'Student portal', ['student', 'طالب', 'الطالب', 'talib']],
        'university'     => [null, 'بوابة الجامعة', 'University portal', ['university', 'جامعه', 'الجامعه']],
        'faculty'        => [null, 'بوابة الكلية', 'Faculty portal', ['faculty', 'كليه', 'الكليه']],
        'academic-staff' => [null, 'بوابة هيئة التدريس', 'Academic Staff portal', ['academic staff', 'دكتور', 'مدرس', 'هيئه التدريس', 'امتحانات']],
        'supervisor'     => [null, 'بوابة المشرف', 'Supervisor portal', ['supervisor', 'مشرف', 'المشرف']],
        'admin'          => ['admin', 'لوحة أدمن المنصة', 'Platform Admin dashboard', ['admin', 'ادمن', 'مسؤول المنصه']],
        'security'       => ['security_admin,security_officer,admin', 'بوابة الأمن السيبراني', 'Security portal', ['security', 'امن', 'الامن السيبراني']],
        'data-analysis'  => ['data_analyst,admin', 'بوابة تحليل البيانات', 'Data Analysis portal', ['data analysis', 'تحليل البيانات', 'analyst', 'محلل']],
    ];

    /**
     * @return array{curated:int,guides:int,created:int,updated:int,skipped:int,invalid:int,pruned:int}
     */
    public function sync(bool $onlyNew = false, bool $withGuides = true, bool $prune = false, ?string $kbDir = null, ?string $guidesDir = null): array
    {
        $stats = ['curated' => 0, 'guides' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'invalid' => 0, 'pruned' => 0];
        $rows = [];

        foreach ($this->curated($kbDir ?? database_path('seeders/data/kb'), $stats) as $row) {
            $rows[$row['slug']] = ['src' => 'curated', 'row' => $row];
        }
        if ($withGuides) {
            foreach ($this->guides($guidesDir ?? database_path('data/guides'), $stats) as $row) {
                // المكتوب يدويًا ليه الأولوية لو الـ slug اتكرر.
                if (!isset($rows[$row['slug']])) {
                    $rows[$row['slug']] = ['src' => 'guide', 'row' => $row];
                }
            }
        }

        foreach ($rows as $slug => $item) {
            $existing = BotKnowledge::where('slug', $slug)->first();
            if ($existing) {
                if ($onlyNew) {
                    $stats['skipped']++;
                    continue;
                }
                $existing->fill($item['row'])->save(); // is_active بيفضل زي ما الأدمن ظبطه
                $stats['updated']++;
            } else {
                BotKnowledge::create($item['row'] + ['is_active' => true]);
                $stats['created']++;
            }
            $stats[$item['src'] === 'guide' ? 'guides' : 'curated']++;
        }

        if ($prune && $withGuides) {
            $stale = BotKnowledge::where('slug', 'like', 'guide-%')->whereNotIn('slug', array_keys($rows))->get();
            foreach ($stale as $s) {
                $s->delete();
                $stats['pruned']++;
            }
        }

        KnowledgeRetriever::forget();

        return $stats;
    }

    // ───────────────────────── curated JSON ─────────────────────────

    /** @return list<array<string,mixed>> */
    private function curated(string $dir, array &$stats): array
    {
        $out = [];
        $files = glob(rtrim($dir, '/\\') . '/*.json') ?: [];
        sort($files);
        foreach ($files as $file) {
            $data = json_decode((string) file_get_contents($file), true);
            if (!is_array($data)) {
                Log::warning('bot kb: invalid json file', ['file' => basename($file)]);
                $stats['invalid']++;
                continue;
            }
            foreach ($data as $e) {
                $row = is_array($e) ? $this->normalize($e) : null;
                if ($row === null) {
                    $stats['invalid']++;
                    continue;
                }
                $out[] = $row;
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $e @return array<string,mixed>|null */
    private function normalize(array $e): ?array
    {
        $slug = trim((string) ($e['slug'] ?? ''));
        $titleAr = trim((string) ($e['title_ar'] ?? ''));
        $titleEn = trim((string) ($e['title_en'] ?? ''));
        $ansAr = $this->fill(trim((string) ($e['answer_ar'] ?? '')));
        $ansEn = $this->fill(trim((string) ($e['answer_en'] ?? '')));
        if ($slug === '' || $titleAr === '' || $titleEn === '' || $ansAr === '' || $ansEn === '') {
            return null;
        }
        $list = fn ($v) => ($a = array_values(array_unique(array_filter(array_map(fn ($x) => trim((string) $x), (array) $v), fn ($x) => $x !== '')))) ? $a : null;
        $aud = $e['audience'] ?? null;
        if (is_array($aud)) {
            $aud = implode(',', $aud);
        }
        $links = [];
        foreach ((array) ($e['links'] ?? []) as $l) {
            if (is_array($l) && str_starts_with((string) ($l['path'] ?? ''), '/')) {
                $links[] = ['path' => (string) $l['path'], 'label_ar' => (string) ($l['label_ar'] ?? ''), 'label_en' => (string) ($l['label_en'] ?? '')];
            }
        }

        return [
            'slug' => mb_substr($slug, 0, 120),
            'category' => mb_substr((string) ($e['category'] ?? 'general'), 0, 60),
            'audience' => ($aud !== null && trim((string) $aud) !== '') ? mb_substr(trim((string) $aud), 0, 120) : null,
            'title_ar' => mb_substr($titleAr, 0, 200),
            'title_en' => mb_substr($titleEn, 0, 200),
            'answer_ar' => $this->fill($ansAr),
            'answer_en' => $this->fill($ansEn),
            'questions_ar' => $list($e['questions_ar'] ?? []),
            'questions_en' => $list($e['questions_en'] ?? []),
            'keywords' => $list($e['keywords'] ?? []),
            'links' => $links ?: null,
            'related' => $list($e['related'] ?? []),
            'priority' => max(0, min(100, (int) ($e['priority'] ?? 50))),
        ];
    }

    /** بيستبدل {{founder.email}} وأخواتها و{{site}} بالقيم الحالية من الإعدادات (.env) وقت الاستيراد. */
    private function fill(string $text): string
    {
        static $map = null;
        if ($map === null) {
            $f = (array) config('ai.founder', []);
            $map = [
                '{{founder.name_ar}}' => (string) ($f['name_ar'] ?? 'هيثم محمد'),
                '{{founder.name_en}}' => (string) ($f['name_en'] ?? 'Haitham Mohamed'),
                '{{founder.email}}' => (string) ($f['email'] ?? ''),
                '{{founder.phone}}' => (string) ($f['phone'] ?? ''),
                '{{founder.linkedin}}' => (string) ($f['linkedin'] ?? ''),
                '{{site}}' => (string) config('bot.site_url', ''),
            ];
        }

        return strtr($text, $map);
    }

    /** بيستبدل {{founder.email}} وأخواتها و{{site}} من الـ config وقت الاستيراد (أعد التشغيل بعد تغيير .env). */
    private function fill(string $s): string
    {
        if (!str_contains($s, '{{')) {
            return $s;
        }
        $f = (array) config('ai.founder', []);
        $map = [
            '{{founder.name_ar}}' => (string) ($f['name_ar'] ?? 'هيثم محمد'),
            '{{founder.name_en}}' => (string) ($f['name_en'] ?? 'Haitham Mohamed'),
            '{{founder.email}}' => (string) ($f['email'] ?? ''),
            '{{founder.phone}}' => (string) ($f['phone'] ?? ''),
            '{{founder.linkedin}}' => (string) ($f['linkedin'] ?? ''),
            '{{site}}' => (string) config('bot.site_url', ''),
        ];

        return strtr($s, $map);
    }

    // ───────────────────────── portal guides ─────────────────────────

    /** @return list<array<string,mixed>> */
    private function guides(string $dir, array &$stats): array
    {
        $out = [];
        foreach (self::PORTALS as $portal => [$aud, $nameAr, $nameEn, $kw]) {
            $file = rtrim($dir, '/\\') . '/' . $portal . '.php';
            if (!is_file($file)) {
                continue;
            }
            try {
                $g = require $file;
            } catch (\Throwable $e) {
                Log::warning('bot kb: guide load failed', ['portal' => $portal, 'e' => $e->getMessage()]);
                $stats['invalid']++;
                continue;
            }
            if (!is_array($g)) {
                continue;
            }
            foreach ((array) ($g['sections'] ?? []) as $sec) {
                $kind = (string) ($sec['kind'] ?? 'group');
                $secAud = $aud;
                if (!empty($sec['audience_roles']) && is_array($sec['audience_roles'])) {
                    $secAud = implode(',', $sec['audience_roles']);
                }
                foreach ((array) ($sec['items'] ?? []) as $it) {
                    $row = $this->guideItem($portal, $nameAr, $nameEn, $kw, $secAud, $kind, $sec, (array) $it);
                    if ($row) {
                        $out[] = $row;
                    }
                }
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $sec @param array<string,mixed> $it @return array<string,mixed>|null */
    private function guideItem(string $portal, string $nameAr, string $nameEn, array $kw, ?string $aud, string $kind, array $sec, array $it): ?array
    {
        $key = trim((string) ($it['key'] ?? ''));
        $tAr = trim((string) ($it['title_ar'] ?? ''));
        $tEn = trim((string) ($it['title_en'] ?? ''));
        if ($key === '' || $tAr === '' || $tEn === '') {
            return null;
        }
        $ansAr = $this->compose($it, 'ar', $kind, (string) ($sec['title_ar'] ?? ''));
        $ansEn = $this->compose($it, 'en', $kind, (string) ($sec['title_en'] ?? ''));
        if ($ansAr === '' && $ansEn === '') {
            return null;
        }
        $ansAr = $ansAr !== '' ? $ansAr : $ansEn;
        $ansEn = $ansEn !== '' ? $ansEn : $ansAr;

        $slug = 'guide-' . $portal . '-' . $key;
        if (strlen($slug) > 120) {
            $slug = substr($slug, 0, 100) . '-' . dechex(crc32($slug));
        }

        // أسئلة بتحسّن المطابقة (عناوين FAQ/المهام أصلاً أسئلة).
        $qAr = [$tAr];
        $qEn = [$tEn];
        if ($kind === 'group' || $kind === 'overview') {
            $qAr = array_merge($qAr, ["ايه هي صفحة {$tAr}", "ازاي استخدم {$tAr}", "فين {$tAr}", "{$tAr} {$nameAr}"]);
            $qEn = array_merge($qEn, ["What is {$tEn}?", "How do I use {$tEn}?", "Where is {$tEn}?", "{$tEn} {$nameEn}"]);
        }

        $keywords = $kw;
        $route = trim((string) ($it['route'] ?? ''));
        $links = null;
        if ($route !== '' && str_starts_with($route, '/') && !str_contains($route, ':')) {
            $links = [['path' => $route, 'label_ar' => 'فتح: ' . $tAr, 'label_en' => 'Open: ' . $tEn]];
            $last = trim((string) preg_replace('#.*/#', '', $route));
            if ($last !== '') {
                $keywords[] = str_replace(['-', '_'], ' ', $last);
            }
        }

        return [
            'slug' => $slug,
            'category' => 'guide-' . $portal,
            'audience' => $aud,
            'title_ar' => mb_substr($tAr . ' — ' . $nameAr, 0, 200),
            'title_en' => mb_substr($tEn . ' — ' . $nameEn, 0, 200),
            'answer_ar' => $ansAr,
            'answer_en' => $ansEn,
            'questions_ar' => array_values(array_unique($qAr)),
            'questions_en' => array_values(array_unique($qEn)),
            'keywords' => array_values(array_unique($keywords)),
            'links' => $links,
            'related' => null,
            'priority' => match ($kind) {'faq' => 55, 'overview' => 60, 'tasks' => 45, default => 40},
        ];
    }

    /** @param array<string,mixed> $it */
    private function compose(array $it, string $l, string $kind, string $sectionTitle): string
    {
        $summary = trim((string) ($it["summary_{$l}"] ?? ''));
        $body = trim((string) ($it["body_{$l}"] ?? ''));
        $parts = [];
        if ($summary !== '' && $summary !== $body) {
            $parts[] = $summary;
        }
        if ($body !== '') {
            $parts[] = $body;
        }
        $steps = [];
        foreach ((array) ($it['steps'] ?? []) as $i => $s) {
            $line = trim((string) (is_array($s) ? ($s[$l] ?? '') : $s));
            if ($line !== '') {
                $steps[] = ($i + 1) . '. ' . $line;
            }
        }
        if ($steps) {
            $parts[] = ($l === 'ar' ? "الخطوات:\n" : "Steps:\n") . implode("\n", $steps);
        }
        $tips = [];
        foreach ((array) ($it['tips'] ?? []) as $s) {
            $line = trim((string) (is_array($s) ? ($s[$l] ?? '') : $s));
            if ($line !== '') {
                $tips[] = '- ' . $line;
            }
        }
        if ($tips) {
            $parts[] = ($l === 'ar' ? "نصائح:\n" : "Tips:\n") . implode("\n", $tips);
        }
        if ($parts && $kind === 'group' && $sectionTitle !== '') {
            $parts[] = ($l === 'ar' ? '📂 المكان في القائمة الجانبية: ' : '📂 Where in the sidebar: ') . $sectionTitle;
        }

        return trim(implode("\n\n", $parts));
    }
}
