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
    private const CACHE_KEY = 'uipe_bot:kb_index:v1';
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
    }

    /** @return array{entries:array<int,array<string,mixed>>,df:array<string,int>,n:int} */
    private function index(): array
    {
        return Cache::remember(self::CACHE_KEY, max(30, (int) config('bot.index_ttl', 300)), function () {
            $entries = [];
            $df = [];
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
                }
                $aud = array_values(array_filter(array_map('trim', explode(',', (string) $e->audience))));
                $entries[$e->id] = [
                    'id' => (int) $e->id, 'slug' => $e->slug, 'category' => $e->category, 'prio' => (int) $e->priority,
                    'aud' => $aud, 'f' => $f, 'phrases' => array_keys($phrases), 'kwp' => array_keys($kwPhrases),
                ];
            }

            return ['entries' => $entries, 'df' => $df, 'n' => max(1, count($entries))];
        });
    }

    /**
     * @return list<array{id:int,slug:string,score:float}> مرتبة تنازليًا.
     */
    public function search(string $query, ?string $role = null, int $limit = 5): array
    {
        $idx = $this->index();
        $qTokens = $this->text->tokens($query);
        $qNorm = $this->text->normalize($query);
        $qNormAlt = preg_match('/[a-z]+[2356789]|[2356789][a-z]+/u', $qNorm) ? $this->text->arabiziVariant($qNorm) : null;
        if ($qNorm === '' || (!$qTokens && mb_strlen($qNorm) < 3)) {
            return [];
        }

        $idf = [];
        $idfSum = 0.0;
        foreach ($qTokens as $t) {
            $idf[$t] = log(1 + $idx['n'] / (1 + ($idx['df'][$t] ?? 0))) + 0.15;
            $idfSum += $idf[$t];
        }

        $syn = $this->nlu->synonymsFor($qTokens);
        $boostCat = ($role !== null && isset(self::ROLE_PORTAL[$role])) ? 'guide-' . self::ROLE_PORTAL[$role] : null;
        $results = [];
        foreach ($idx['entries'] as $e) {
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
                foreach ($e['phrases'] as $p) {
                    if ($p === $variant) {
                        $phrase = 1.0;
                        break 2;
                    }
                    if (mb_strlen($p) >= 5 && mb_strlen($variant) >= 5 && str_contains($variant, $p) && mb_strlen($p) >= 0.6 * mb_strlen($variant)) {
                        $phrase = max($phrase, 0.9);
                    }
                    if (mb_strlen($p) >= 5 && mb_strlen($variant) >= 5 && mb_strlen($p) <= 160) {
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

        return array_slice($results, 0, max(1, $limit));
    }

    /** أحسن وزن حقل (عنوان/كلمة مفتاحية/سؤال/إجابة) بيطابق الكلمة دي في الموضوع، مع تسامح إملائي. */
    private function tokenBest(string $t, array $e, bool $fuzzy = true): float
    {
        $best = 0.0;
        foreach (self::W as $field => $w) {
            $list = $e['f'][$field];
            if (in_array($t, $list, true)) {
                $best = max($best, $w);
                if ($best >= 3.0) {
                    break;
                }
            } elseif ($fuzzy && mb_strlen($t) >= 4 && $best < $w * 0.7) {
                foreach ($list as $cand) {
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
