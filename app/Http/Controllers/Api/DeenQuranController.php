<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenQuranKeys;
use App\Services\Deen\DeenStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * قسم الدين — قارئ المصحف (F1 + F2 + بند 1). /api/v1/deen/*
 * القراءة كلها من ملفات JSON جاهزة (مكتوبة بنفس شكل apiSuccess) → بتتقدّم كما هي مع ETag و Cache-Control، من غير أي استعلام داتا بيز.
 */
class DeenQuranController extends Controller
{
    private const MAX_PAGE = 604;
    private const MAX_SURAH = 114;
    private const SEARCH_CAP = 400;
    /** لو التطابق التام أقل من كده بنضيف نتايج قريبة (أخطاء إملائية / أغلب الكلمات). */
    private const NEAR_BELOW = 8;

    public function __construct(private DeenStore $store)
    {
    }

    /** حالة المحتوى + بيانات المصادر والتراخيص (للشاشة "عن المحتوى" وسطر الإسناد). */
    public function meta(Request $request): JsonResponse
    {
        $m = $this->store->manifest();
        if (!$m) {
            return $this->apiSuccess(['ready' => false, 'version' => null, 'sources' => []]);
        }
        $sources = [];
        foreach ((array) ($m['sources'] ?? []) as $s) {
            if (!$this->store->sourceServable((string) ($s['key'] ?? ''))) {
                continue;
            }
            $sources[] = [
                'key' => $s['key'], 'type' => $s['type'] ?? null, 'name_ar' => $s['name_ar'] ?? null, 'name_en' => $s['name_en'] ?? null,
                'license' => $s['license'] ?? null, 'license_url' => $s['license_url'] ?? null,
                'attribution' => $s['attribution'] ?? null, 'source_url' => $s['source_url'] ?? null,
            ];
        }
        return $this->apiSuccess(['ready' => $this->store->ready(), 'version' => $m['version'] ?? null, 'sources' => $sources])
            ->header('Cache-Control', 'private, max-age=300');
    }

    public function index(Request $request): Response
    {
        return $this->serve($request, 'quran/index.json', DeenQuranKeys::TEXT);
    }

    public function surah(Request $request, int $n): Response
    {
        if ($n < 1 || $n > self::MAX_SURAH) {
            return $this->apiError('Surah not found.', null, 404);
        }
        return $this->serve($request, "quran/surah/{$n}.json", DeenQuranKeys::TEXT);
    }

    public function page(Request $request, int $p): Response
    {
        if ($p < 1 || $p > self::MAX_PAGE) {
            return $this->apiError('Page not found.', null, 404);
        }
        return $this->serve($request, "quran/page/{$p}.json", DeenQuranKeys::TEXT);
    }

    /** كتالوج الترجمات والتفاسير: بيعرض بس المصادر المتاحة للمستخدم (المعتمدة لو require_approval شغّال). */
    public function catalog(Request $request): Response
    {
        if (!$this->store->ready()) {
            return $this->apiError('Quran content is not available yet.', ['code' => 'deen_not_ready'], 503);
        }
        $path = $this->store->file('quran/catalog.json');
        $j = $path ? json_decode((string) file_get_contents($path), true) : null;
        $items = [];
        foreach ((array) ($j['data']['items'] ?? []) as $it) {
            $key = ($it['type'] ?? '') === 'tafsir' ? DeenQuranKeys::tafsir((string) ($it['code'] ?? '')) : DeenQuranKeys::translation((string) ($it['code'] ?? ''));
            if ($this->store->sourceServable($key)) {
                $items[] = $it;
            }
        }
        $res = $this->apiSuccess(['items' => $items]);
        $res->header('Cache-Control', $this->cacheControl());
        $res->setEtag(md5($this->store->version() . '|' . $this->store->reviewRev() . '|catalog'));
        $res->isNotModified($request);

        return $res;
    }

    public function translation(Request $request, string $code, int $n): Response
    {
        if ($n < 1 || $n > self::MAX_SURAH) {
            return $this->apiError('Surah not found.', null, 404);
        }
        return $this->serve($request, "quran/tr/{$code}/{$n}.json", DeenQuranKeys::translation($code));
    }

    public function tafsir(Request $request, string $slug, int $n): Response
    {
        if ($n < 1 || $n > self::MAX_SURAH) {
            return $this->apiError('Surah not found.', null, 404);
        }
        return $this->serve($request, "quran/tafsir/{$slug}/{$n}.json", DeenQuranKeys::tafsir($slug));
    }

    /** النص الكامل مضغوط (للتحميل أوفلاين — F5): { version, surahs: [[ayah1, ayah2...] ...] }. */
    public function bundle(Request $request): Response
    {
        return $this->serve($request, 'quran/bundle.json', DeenQuranKeys::TEXT);
    }

    /**
     * بحث في نص المصحف (من غير تشكيل). بيقرا search.txt (≈1.5MB، من غير داتا بيز) ويرتّب النتائج بالأقرب:
     *   1) تطابق تام: كل الكلمات موجودة في الآية (عبارة متتالية > كلمات مقطّعة "ال قران" > كلمات متفرقة، ومعاها بونص للكلمة الكاملة)
     *   2) لو النتايج التامة قليلة (< NEAR_BELOW) بنضيف "نتائج قريبة": أخطاء إملائية (حرف أو حرفين)، رسم عثماني مختلف عن الإملاء
     *      (الصلاة/الصلوة، إبراهيم/ابرهيم)، وآيات فيها أغلب الكلمات بس (٦٠٪ على الأقل).
     * ?q=...&limit=30&offset=0 — الرد: { q, total, capped, near (عدد القريبة), hw (كلمات للتظليل), items:[{s,a,t,x}] }  (x=1 تام / x=0 قريب).
     */
    public function search(Request $request): JsonResponse
    {
        if (!$this->store->ready() || !$this->store->allServable(DeenQuranKeys::TEXT)) {
            return $this->apiError('Quran content is not available yet.', ['code' => 'deen_not_ready'], 503);
        }
        $raw = mb_substr(trim((string) $request->query('q', '')), 0, 60);
        $q = self::searchFold(DeenStore::normalizeArabic($raw));
        if (mb_strlen($q) < 2) {
            return $this->apiError('Query is too short.', ['q' => ['min 2 characters']], 422);
        }
        $words = array_values(array_filter(explode(' ', $q), fn ($w) => $w !== ''));
        $words = array_slice($words, 0, 6);
        $q = implode(' ', $words);
        $compactQ = implode('', $words);
        $limit = max(1, min(50, (int) $request->query('limit', 30)));
        $offset = max(0, min(self::SEARCH_CAP, (int) $request->query('offset', 0)));

        $path = $this->store->file('quran/search.txt');
        if (!$path || !($fh = @fopen($path, 'rb'))) {
            return $this->apiError('Quran search index is missing.', ['code' => 'deen_not_ready'], 503);
        }

        // 1) نقرا الفهرس مرة واحدة: [s, a, normalized(مطوي), original]
        $lines = [];
        while (($line = fgets($fh)) !== false) {
            // السطر: surah|ayah|normalized|original
            $p1 = strpos($line, '|');
            $p2 = $p1 === false ? false : strpos($line, '|', $p1 + 1);
            $p3 = $p2 === false ? false : strpos($line, '|', $p2 + 1);
            if ($p3 === false) {
                continue;
            }
            $lines[] = [
                (int) substr($line, 0, $p1),
                (int) substr($line, $p1 + 1, $p2 - $p1 - 1),
                // نفس الطي على النص المخزّن، فالبحث ما يعتمدش على شكل الهمزة (القرءان = القرآن = القران)
                self::searchFold(substr($line, $p2 + 1, $p3 - $p2 - 1)),
                rtrim(substr($line, $p3 + 1), "\r\n"),
            ];
        }
        fclose($fh);

        // 2) التطابق التام
        $exact = [];
        $seen = [];
        $multi = count($words) > 1;
        foreach ($lines as $i => [$s, $a, $norm]) {
            foreach ($words as $w) {
                if (strpos($norm, $w) === false) {
                    continue 2;
                }
            }
            $score = 200;
            if ($multi && strpos($norm, $q) !== false) {
                $score = 300;
            } elseif ($multi && strpos(str_replace(' ', '', $norm), $compactQ) !== false) {
                $score = 250;
            }
            $padded = ' ' . $norm . ' ';
            foreach ($words as $w) {
                if (strpos($padded, ' ' . $w . ' ') !== false) {
                    $score += 5;
                }
            }
            $exact[] = [$score, $i];
            $seen[$i] = true;
        }
        usort($exact, fn ($x, $y) => $y[0] <=> $x[0] ?: $x[1] <=> $y[1]);

        // 3) النتايج القريبة (بس لو التامة قليلة)
        $near = [];
        $hw = $words;
        if (count($exact) < self::NEAR_BELOW) {
            $vocab = $this->vocabulary($lines);
            $variants = [];
            foreach ($words as $w) {
                $variants[$w] = $this->wordVariants($w, $vocab);
                foreach (array_keys($variants[$w]) as $v) {
                    $hw[] = $v;
                }
            }
            $n = count($words);
            $need = max(1, (int) ceil($n * 0.6));
            foreach ($lines as $i => [$s, $a, $norm]) {
                if (isset($seen[$i])) {
                    continue;
                }
                $aw = array_flip(explode(' ', $norm));
                $hit = 0;
                foreach ($words as $w) {
                    foreach ($variants[$w] as $v => $_) {
                        if (isset($aw[$v])) {
                            $hit++;
                            break;
                        }
                    }
                }
                if ($hit >= $need) {
                    $near[] = [100 + $hit * 10 - ($n - $hit), $i];
                }
            }
            usort($near, fn ($x, $y) => $y[0] <=> $x[0] ?: $x[1] <=> $y[1]);
            $near = array_slice($near, 0, 100);
        }

        $all = [];
        foreach ($exact as [$sc, $i]) {
            $all[] = [$i, 1];
        }
        foreach ($near as [$sc, $i]) {
            $all[] = [$i, 0];
        }
        $total = count($all);
        $capped = $total > self::SEARCH_CAP;
        if ($capped) {
            $all = array_slice($all, 0, self::SEARCH_CAP);
            $total = self::SEARCH_CAP;
        }
        $items = [];
        foreach (array_slice($all, $offset, $limit) as [$i, $x]) {
            $items[] = ['s' => $lines[$i][0], 'a' => $lines[$i][1], 't' => $lines[$i][3], 'x' => $x];
        }
        $nearShown = count(array_filter($all, fn ($r) => $r[1] === 0));

        return $this->apiSuccess([
            'q' => $raw, 'total' => $total, 'capped' => $capped, 'offset' => $offset, 'near' => $nearShown,
            'hw' => array_slice(array_values(array_unique($hw)), 0, 40), 'items' => $items,
        ])->header('Cache-Control', 'private, max-age=3600');
    }

    /** كل كلمات المصحف (مطوية، من غير تكرار) — بتتحسب مرة وتتخزّن في الكاش مربوطة بنسخة المحتوى. */
    private function vocabulary(array $lines): array
    {
        $build = function () use ($lines): array {
            $set = [];
            foreach ($lines as [$s, $a, $norm]) {
                foreach (explode(' ', $norm) as $w) {
                    if ($w !== '') {
                        $set[$w] = true;
                    }
                }
            }
            return array_keys($set);
        };
        try {
            return Cache::remember('deen:quran:vocab:' . $this->store->version(), 86400, $build);
        } catch (\Throwable) {
            return $build();
        }
    }

    /**
     * كل كلمة في المصحف تعتبر "نفس الكلمة" المكتوبة: بتحتويها، أو هي بتحتوي الكلمة (بدون السوابق)، أو قريبة منها بحرف/حرفين
     * (بعد إسقاط الألف، لأن الرسم العثماني بيحذفها: الصلاة→الصلوه، إبراهيم→ابرهيم، الكتاب→الكتب).
     * @return array<string,true>
     */
    private function wordVariants(string $w, array $vocab): array
    {
        $out = [$w => true];
        $len = mb_strlen($w);
        $skW = str_replace('ا', '', $w);
        $skLen = mb_strlen($skW);
        $tol = $skLen <= 3 ? 0 : ($skLen <= 6 ? 1 : 2);
        $pw = self::packAr($skW);
        foreach ($vocab as $v) {
            if (isset($out[$v])) {
                continue;
            }
            $vl = mb_strlen($v);
            if (($len >= 3 && strpos($v, $w) !== false) || ($vl >= 3 && $vl >= $len - 2 && $len > $vl && strpos($w, $v) !== false)) {
                $out[$v] = true;
                continue;
            }
            if ($tol === 0) {
                continue;
            }
            $skV = str_replace('ا', '', $v);
            $d = mb_strlen($skV) - $skLen;
            if ($d > $tol || $d < -$tol) {
                continue;
            }
            if ($skV === $skW || levenshtein($pw, self::packAr($skV)) <= $tol) {
                $out[$v] = true;
            }
        }
        return $out;
    }

    /** يحوّل الحروف العربية لبايت واحد عشان levenshtein المدمجة (بتشتغل على البايتات) تحسبها صح وبسرعة. */
    private static function packAr(string $s): string
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            for ($cp = 0x0621; $cp <= 0x064A; $cp++) {
                $map[mb_chr($cp, 'UTF-8')] = chr(0x41 + ($cp - 0x0621));
            }
        }
        return strtr($s, $map);
    }

    /**
     * طي إضافي للبحث فقط: الرسم العثماني بيكتب «القرآن» كـ «القرءان» (همزة + ألف)، والناس بتكتب «القران». بنشيل الهمزة المستقلة (ء)
     * من الطرفين فالكلمتين يتطابقوا. الطي بيتعمل وقت البحث على النص المخزّن، فمفيش حاجة لازم تتعاد استيرادها.
     */
    private static function searchFold(string $s): string
    {
        return str_replace('ء', '', $s);
    }

    /** يقدّم ملف JSON جاهز كما هو (BinaryFileResponse) مع ETag من نسخة المحتوى ← 304 من غير أي قراءة. */
    private function serve(Request $request, string $relative, string|array $sourceKey): Response
    {
        if (!$this->store->ready()) {
            return $this->apiError('Quran content is not available yet.', ['code' => 'deen_not_ready'], 503);
        }
        if (!$this->store->allServable((array) $sourceKey)) {
            return $this->apiError('This content is not available.', ['code' => 'deen_source_unavailable'], 404);
        }
        $path = $this->store->file($relative);
        if (!$path) {
            return $this->apiError('Not found.', null, 404);
        }
        $res = new BinaryFileResponse($path, 200, [
            'Content-Type'  => 'application/json; charset=utf-8',
            'Cache-Control' => $this->cacheControl(),
            'X-Content-Type-Options' => 'nosniff',
        ], false, null, false, false);
        $res->setEtag(md5($this->store->version() . '|' . $this->store->reviewRev() . '|' . $relative));
        $res->isNotModified($request);
        return $res;
    }

    /** الكاش قصير نسبيًا (deen.cache_ttl) عشان إيقاف مصدر يوصل للمستخدمين بسرعة؛ بعدها 304 من غير قراءة الملف. */
    private function cacheControl(): string
    {
        return 'private, max-age=' . max(60, (int) config('deen.cache_ttl', 3600)) . ', stale-while-revalidate=86400';
    }
}
