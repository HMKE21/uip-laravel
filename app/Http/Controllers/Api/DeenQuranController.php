<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenQuranKeys;
use App\Services\Deen\DeenStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
     * بحث في نص المصحف (من غير تشكيل). بيقرا search.txt سطر بسطر (≈1.5MB، من غير داتا بيز) ويقف عند أول SEARCH_CAP نتيجة.
     * ?q=...&limit=30&offset=0 — كل الكلمات لازم تكون موجودة في الآية.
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
        $limit = max(1, min(50, (int) $request->query('limit', 30)));
        $offset = max(0, min(self::SEARCH_CAP, (int) $request->query('offset', 0)));

        $path = $this->store->file('quran/search.txt');
        if (!$path || !($fh = @fopen($path, 'rb'))) {
            return $this->apiError('Quran search index is missing.', ['code' => 'deen_not_ready'], 503);
        }
        $items = [];
        $total = 0;
        $capped = false;
        while (($line = fgets($fh)) !== false) {
            // السطر: surah|ayah|normalized|original
            $p1 = strpos($line, '|');
            $p2 = $p1 === false ? false : strpos($line, '|', $p1 + 1);
            $p3 = $p2 === false ? false : strpos($line, '|', $p2 + 1);
            if ($p3 === false) {
                continue;
            }
            // نفس الطي على النص المخزّن، فالبحث ما يعتمدش على شكل الهمزة (القرءان = القرآن = القران)
            $norm = self::searchFold(substr($line, $p2 + 1, $p3 - $p2 - 1));
            foreach ($words as $w) {
                if (strpos($norm, $w) === false) {
                    continue 2;
                }
            }
            $total++;
            if ($total > $offset && count($items) < $limit) {
                $items[] = ['s' => (int) substr($line, 0, $p1), 'a' => (int) substr($line, $p1 + 1, $p2 - $p1 - 1), 't' => rtrim(substr($line, $p3 + 1), "\r\n")];
            }
            if ($total >= self::SEARCH_CAP) {
                $capped = true;
                break;
            }
        }
        fclose($fh);

        return $this->apiSuccess(['q' => $raw, 'total' => $total, 'capped' => $capped, 'offset' => $offset, 'items' => $items])
            ->header('Cache-Control', 'private, max-age=3600');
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
