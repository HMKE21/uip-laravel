<?php

namespace App\Services\Bot;

use App\Models\BotKnowledge;
use Illuminate\Support\Facades\Cache;

/**
 * استرجاع من قاعدة المعرفة (bot_knowledge) بمطابقة هجينة عربي/إنجليزي/فرانكو:
 *   1) تغطية كلمات الاستعلام موزونة بـ IDF على (العنوان / الكلمات المفتاحية / أسئلة الأمثلة / نص الإجابة)
 *   2) مطابقة عبارات كاملة (سؤال/عنوان/كلمة مفتاحية جوّه الرسالة)
 *   3) تشابه الجملة مع أسئلة الأمثلة (similar_text)
 *   4) تسامح مع الأخطاء الإملائية (Levenshtein)
 * الفهرس بيتبني مرة ويتخزّن في الكاش (BOT_INDEX_TTL) ويتمسح تلقائيًا عند أي تعديل من لوحة الأدمن (forget()).
 * مفيش embeddings/vector DB في المشروع — ده مطابق لفلسفة FAQ الموجودة، وبيشتغل من غير أي خدمة خارجية.
 */
class KnowledgeRetriever
{
    private const CACHE_KEY = 'uipe_bot:kb_index:v2';
    private const VER_KEY = 'uipe_bot:kb_ver';
    /** فهرس القاعدة جوّه نفس العملية (worker طويل العمر): بيتجدد لو النسخة اتغيّرت أو عدّت ثواني. */
    private static ?array $memo = null;
    private static string $memoVer = '';
    private static int $memoAt = 0;
    private const W = ['title' => 3.0, 'kw' => 3.0, 'q' => 2.5, 'ans' => 1.0];
    /** دور المستخدم => بوابته (بنفضّل أدلة بوابته بنسبة بسيطة عند التعادل). */
    private const ROLE_PORTAL = [
        'student' => 'student', 'university' => 'university', 'faculty' => 'faculty', 'academic_staff' => 'academic-staff',
        'supervisor' => 'supervisor', 'admin' => 'admin', 'security_admin' => 'security', 'security_officer' => 'security', 'data_analyst' => 'data-analysis',
    ];

    public function __construct(private BotText $text, private QueryUnderstanding $nlu)
    {
    }

    /** هل الموضوع ده مسموح لدور المستخدم؟ (محتوى الأمان/الأدمن/التحليل محصور على أدواره). */
    public static function visibleTo(BotKnowledge $e, ?string $role): bool
    {
        $aud = array_values(array_filter(array_map('trim', explode(',', (string) $e->audience))));

        return !$aud || ($role !== null && in_array($role, $aud, true));
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
        // نسخة جديدة = كل كاش نتايج البحث وإجابات الـ LLM القديمة بيتنسي تلقائيًا (مفاتيحه فيها النسخة).
        Cache::put(self::VER_KEY, (string) microtime(true), 60 * 60 * 24 * 30);
        self::$memo = null;
    }

    /** نسخة قاعدة المعرفة (بتتغيّر مع أي تعديل من لوحة الأدمن). بتتستخدم في مفاتيح الكاش. */
    public static function version(): string
    {
        try {
            return (string) Cache::get(self::VER_KEY, '1');
        } catch (\Throwable $e) {
            return '1';
        }
    }

    /** @return array{entries:array<int,array<string,mixed>>,df:array<string,int>,inv:array<string,array<int,bool>>,n:int} */
    private function index(): array
    {
        $ver = self::version();
        if (self::$memo !== null && self::$memoVer === $ver && (time() - self::$memoAt) < 20) {
            return self::$memo;
        }
        $idx = Cache::remember(self::CACHE_KEY . ':' . $ver, max(30, (int) config('bot.index_ttl', 300)), function () {
            $entries = [];
            $df = [];
            $inv = [];
            foreach (BotKnowledge::query()->where('is_active', true)->get() as $e) {
                $qs = array_merge((array) ($e->questions_ar ?? []), (array) ($e->questions_en ?? []));
                $kws = (array) ($e->keywords ?? []);
                $f = [
                    'title' => $this->text->tokens($e->title_ar . ' ' . $e->title_en),
                    'kw'    => $this->text->tokens(implode(' ', $kws)),
                    'q'     => $this->text->tokens(implode(' ', $qs)),
                    'ans'   => $this->text->tokens(mb_substr($e->answer_ar . ' ' . $e->answer_en, 0, 2500), false),
                ];
                $phrases = [];
                foreach (array_merge($qs, [$e->title_ar, $e->title_en]) as $p) {
                    $np = $this->text->normalize((string) $p);
                    if (mb_strlen($np) >= 3) {
                        $phrases[$np] = true;
                    }
                }
                $kwPhrases = [];
                foreach ($kws as $k) {
                    $nk = $this->text->normalize((string) $k);
                    if (mb_strlen($nk) >= 3) {
                        $kwPhrases[$nk] = true;
                    }
                }
                $seen = [];
                foreach ($f as $list) {
                    foreach ($list as $t) {
                        $seen[$t] = true;
                    }
                }
                foreach (array_keys($seen) as $t) {
                    $df[$t] = ($df[$t] ?? 0) + 1;
                    $inv[$t][(int) $e->id] = true; // inverted index: كلمة -> المواضيع اللي فيها
                }
                // الحقول كـ sets (isset بدل in_array) — أسرع بكتير في حلقة التقييم.
                foreach ($f as $k => $list) {
                    $f[$k] = array_fill_keys($list, true);
                }
                $aud = array_values(array_filter(array_map('trim', explode(',', (string) $e->audience))));
                $entries[$e->id] = [
                    'id' => (int) $e->id, 'slug' => $e->slug, 'category' => $e->category, 'prio' => (int) $e->priority,
                    'aud' => $aud, 'f' => $f, 'phrases' => array_keys($phrases), 'kwp' => array_keys($kwPhrases),
                ];
            }

            return ['entries' => $entries, 'df' => $df, 'inv' => $inv, 'n' => max(1, count($entries))];
        });
        self::$memo = $idx;
        self::$memoVer = $ver;
        self::$memoAt = time();

        return $idx;
    }

    /**
     * @return list<array{id:int,slug:string,score:float}> مرتبة تنازليًا.
     */
    public function search(string $query, ?string $role = null, int $limit = 5): array
    {
        $qNorm = $this->text->normalize($query);
        if ($qNorm === '') {
            return [];
        }
        // نفس السؤال بنفس الدور بيتكرر كتير (أزرار الاقتراحات، أسئلة شائعة): النتيجة بتتخزّن دقايق، ومفتاحها فيه نسخة القاعدة.
        $ttl = (int) config('bot.search_cache_ttl', 600);
        if ($ttl > 0 && mb_strlen($qNorm) <= 300) {
            $key = 'uipe_bot:q:' . self::version() . ':' . ($role ?? 'guest') . ':' . $limit . ':' . md5($qNorm);
            try {
                $hit = Cache::get($key);
                if (is_array($hit)) {
                    return $hit;
                }
            } catch (\Throwable $e) {
                // نكمّل من غير كاش
            }
            $res = $this->searchUncached($query, $qNorm, $role, $limit);
            try {
                Cache::put($key, $res, $ttl);
            } catch (\Throwable $e) {
                // مش مهم
            }

            return $res;
        }

        return $this->searchUncached($query, $qNorm, $role, $limit);
    }

    /** @return list<array{id:int,slug:string,score:float}> */
    private function searchUncached(string $query, string $qNorm, ?string $role, int $limit): array
    {
        $idx = $this->index();
        $qTokens = $this->text->tokens($query);
        // فرانكو ("mashro3 a3mel ezay") -> كلمات عربية/إنجليزية مكافئة، بتتضاف للاستعلام.
        foreach ($this->nlu->francoTokens($qNorm) as $ft) {
            if (!in_array($ft, $qTokens, true)) {
                $qTokens[] = $ft;
            }
        }
        $qNormAlt = preg_match('/[a-z]+[2356789]|[2356789][a-z]+/u', $qNorm) ? $this->text->arabiziVariant($qNorm) : null;
        if (!$qTokens && mb_strlen($qNorm) < 3) {
            return [];
        }

        $idf = [];
        $idfSum = 0.0;
        foreach ($qTokens as $t) {
            $idf[$t] = log(1 + $idx['n'] / (1 + ($idx['df'][$t] ?? 0))) + 0.15;
            $idfSum += $idf[$t];
        }

        $syn = $this->nlu->synonymsFor($qTokens);
        $ctx = [
            'qTokens' => $qTokens, 'qNorm' => $qNorm, 'qNormAlt' => $qNormAlt, 'idf' => $idf, 'idfSum' => $idfSum, 'syn' => $syn,
            'boostCat' => ($role !== null && isset(self::ROLE_PORTAL[$role])) ? 'guide-' . self::ROLE_PORTAL[$role] : null, 'role' => $role,
        ];

        // مرحلة 1: المرشّحين بس (المواضيع اللي فيها كلمة من الاستعلام أو مرادفها) — أسرع بكتير من مسح القاعدة كلها.
        $cand = [];
        $words = $qTokens;
        foreach ($syn as $alts) {
            foreach ($alts as $a) {
                $words[] = $a;
            }
        }
        foreach ($words as $w) {
            foreach ($idx['inv'][$w] ?? [] as $id => $_) {
                $cand[$id] = true;
            }
        }
        $results = [];
        if ($cand) {
            $pool = [];
            foreach (array_keys($cand) as $id) {
                if (isset($idx['entries'][$id])) {
                    $pool[] = $idx['entries'][$id];
                }
            }
            $results = $this->scorePool($pool, $ctx);
        }
        // مرحلة 2 (احتياطي): لو مفيش نتيجة قوية، مسح كامل — بيمسك الأخطاء الإملائية وتطابق العبارات من غير كلمات مشتركة.
        if (!$results || $results[0]['score'] < (float) config('bot.full_scan_below', 0.5)) {
            $full = $this->scorePool(array_values($idx['entries']), $ctx);
            if ($full && (!$results || $full[0]['score'] > $results[0]['score'])) {
                $results = $full;
            }
        }

        return array_slice($results, 0, max(1, $limit));
    }

    /**
     * @param list<array<string,mixed>> $pool
     * @param array<string,mixed> $c
     * @return list<array{id:int,slug:string,score:float}> مرتبة تنازليًا
     */
    private function scorePool(array $pool, array $c): array
    {
        $qTokens = $c['qTokens'];
        $qNorm = $c['qNorm'];
        $qNormAlt = $c['qNormAlt'];
        $idf = $c['idf'];
        $idfSum = $c['idfSum'];
        $syn = $c['syn'];
        $role = $c['role'];
        $boostCat = $c['boostCat'];
        $results = [];
        foreach ($pool as $e) {
            if ($e['aud'] && ($role === null || !in_array($role, $e['aud'], true))) {
                continue; // محتوى داخلي (أمان/أدمن): للأدوار المسموحة بس
            }

            // 1) تغطية الكلمات (مع المرادفات بوزن 0.85)
            $tokenScore = 0.0;
            if ($idfSum > 0) {
                $acc = 0.0;
                foreach ($qTokens as $t) {
                    $best = $this->tokenBest($t, $e);
                    foreach ($syn[$t] ?? [] as $alt) {
                        if ($best >= 3.0) {
                            break;
                        }
                        $best = max($best, 0.85 * $this->tokenBest($alt, $e, false));
                    }
                    $acc += $idf[$t] * ($best / 3.0);
                }
                $tokenScore = $acc / $idfSum;
            }

            // 2) عبارات كاملة + 3) تشابه الجملة
            $phrase = 0.0;
            $sim = 0.0;
            foreach ([$qNorm, $qNormAlt] as $variant) {
                if ($variant === null) {
                    continue;
                }
                $vl = mb_strlen($variant);
                foreach ($e['phrases'] as $p) {
                    if ($p === $variant) {
                        $phrase = 1.0;
                        break 2;
                    }
                    $pl = mb_strlen($p);
                    if ($pl >= 5 && $vl >= 5 && str_contains($variant, $p) && $pl >= 0.6 * $vl) {
                        $phrase = max($phrase, 0.9);
                    }
                    // similar_text غالي (O(n^3)): بنتخطّاه لو الطولين مختلفين جدًا (مستحيل يعدّي 0.55).
                    if ($pl >= 5 && $vl >= 5 && $pl <= 160 && min($pl, $vl) / max($pl, $vl) >= 0.35) {
                        similar_text($variant, $p, $pct);
                        $sim = max($sim, $pct / 100);
                    }
                }
                foreach ($e['kwp'] as $k) {
                    if ($k === $variant) {
                        $phrase = max($phrase, 0.88);
                    } elseif (mb_strlen($k) >= 4 && str_contains(' ' . $variant . ' ', ' ' . $k . ' ')) {
                        $phrase = max($phrase, mb_substr_count($k, ' ') >= 1 ? 0.72 : 0.5);
                    }
                }
            }

            $score = max($phrase, 0.58 * $tokenScore + 0.42 * ($sim >= 0.55 ? $sim : $sim * 0.5));
            $score = min(1.0, $score * (0.94 + 0.06 * min(100, $e['prio']) / 100));
            if ($boostCat !== null && $e['category'] === $boostCat) {
                $score = min(1.0, $score * 1.07);
            }
            if ($score >= 0.12) {
                $results[] = ['id' => $e['id'], 'slug' => $e['slug'], 'score' => round($score, 4)];
            }
        }

        usort($results, fn ($a, $b) => $b['score'] <=> $a['score']);

        return $results;
    }

    /** أحسن وزن حقل (عنوان/كلمة مفتاحية/سؤال/إجابة) بيطابق الكلمة دي في الموضوع، مع تسامح إملائي. */
    private function tokenBest(string $t, array $e, bool $fuzzy = true): float
    {
        $best = 0.0;
        foreach (self::W as $field => $w) {
            $list = $e['f'][$field];
            if (isset($list[$t])) {
                $best = max($best, $w);
                if ($best >= 3.0) {
                    break;
                }
            } elseif ($fuzzy && mb_strlen($t) >= 4 && $best < $w * 0.7) {
                foreach ($list as $cand => $_) {
                    $cand = (string) $cand;
                    if (abs(mb_strlen($cand) - mb_strlen($t)) > 2 || mb_substr($cand, 0, 1) !== mb_substr($t, 0, 1)) {
                        continue;
                    }
                    $max = mb_strlen($t) <= 6 ? 1 : 2;
                    if (levenshtein($this->ascii($t), $this->ascii($cand)) <= $max) {
                        $best = max($best, $w * 0.7);
                        break;
                    }
                }
            }
        }

        return $best;
    }

    /** levenshtein() بيشتغل على بايتات — بنحوّل العربي لحروف لاتينية بديلة بنفس الطول عشان المسافة تفضل منطقية. */
    private function ascii(string $s): string
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            $i = 0;
            foreach (preg_split('//u', 'ابتثجحخدذرزسشصضطظعغفقكلمنهوي', -1, PREG_SPLIT_NO_EMPTY) as $ch) {
                $map[$ch] = chr(97 + ($i++ % 26));
            }
        }

        return strtr($s, $map);
    }
}
