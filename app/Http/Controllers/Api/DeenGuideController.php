<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ServesDeenFiles;
use App\Http\Controllers\Controller;
use App\Services\Deen\DeenDomains;
use App\Services\Deen\DeenQuranKeys;
use App\Services\Deen\DeenStore;
use App\Services\Deen\HadithImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * قسم الدين — بند 10 و11: الأدلة (رمضان والمواسم، وتعلّم التجويد). أساس مشترك لـ DeenSeasonsController و DeenLearnController.
 *   GET /{domain}/catalog                    الأدلة المتاحة (المعتمدة لو require_approval شغّال) + الأعداد + المصدر والترخيص
 *   GET /{domain}/{code}/index               فهرس الدليل: الأقسام (عنوان + ملخص) من غير الفقرات
 *   GET /{domain}/{code}/data                البيانات المنظّمة (النصاب، أيام الصيام، مواقيت الحج …) — الحساب على الجهاز
 *   GET /{domain}/{code}/section/{id}[?ayahs=1]   قسم كامل (+ السابق/التالي). ayahs=1 بيضيف نص الآيات من المصحف المعتمد
 *   GET /{domain}/{code}/bundle              الدليل كله في ملف واحد (للأوفلاين)
 *   GET /{domain}/search?q=&guide=&limit=&offset=   بحث في العناوين والملخصات والفقرات (من غير تشكيل)
 * كل دليل مصدر مراجعة مستقل ({domain}-{code}). ملفات ثابتة: صفر استعلام داتا بيز.
 */
abstract class DeenGuideController extends Controller
{
    use ServesDeenFiles;

    private const SEARCH_CAP = 200;

    /** @return string seasons | learn */
    abstract protected function domain(): string;

    public function __construct(protected DeenStore $store)
    {
    }

    public function catalog(Request $request): Response
    {
        $d = $this->domain();
        $items = [];
        foreach ($this->servable() as $s) {
            $items[] = [
                'code' => $s['code'], 'key' => $s['key'], 'name_ar' => $s['name_ar'] ?? null, 'name_en' => $s['name_en'] ?? null,
                'icon' => $s['icon'] ?? null, 'order' => (int) ($s['order'] ?? 99), 'sections' => (int) ($s['items'] ?? 0),
                'has_data' => (bool) ($s['has_data'] ?? false),
                'license' => $s['license'] ?? null, 'license_url' => $s['license_url'] ?? null,
                'attribution' => $s['attribution'] ?? null, 'source_url' => $s['source_url'] ?? null,
            ];
        }
        $res = $this->apiSuccess(['ready' => $this->store->domainReady($d), 'items' => $items]);
        $res->header('Cache-Control', $this->deenCacheControl());
        $res->setEtag(md5($this->store->domainVersion($d) . '|' . $this->store->domainReviewRev($d) . '|catalog'));
        $res->isNotModified($request);

        return $res;
    }

    public function index(Request $request, string $code): Response
    {
        return $this->file($request, $code, "{$this->domain()}/{$code}/index.json");
    }

    public function bundle(Request $request, string $code): Response
    {
        return $this->file($request, $code, "{$this->domain()}/{$code}/bundle.json");
    }

    public function data(Request $request, string $code): Response
    {
        return $this->file($request, $code, "{$this->domain()}/{$code}/data.json");
    }

    public function section(Request $request, string $code, string $id): Response
    {
        $d = $this->domain();
        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,59}$/', $id)) {
            return $this->apiError('Not found.', null, 404);
        }
        if (!$request->boolean('ayahs')) {
            return $this->file($request, $code, "{$d}/{$code}/section/{$id}.json");
        }

        // مع ayahs=1: نفس الملف + نص الآيات. النص بيتاخد من المصحف المعتمد فقط (نفس بوابة قارئ المصحف) وكما هو من غير تعديل.
        if (!DeenDomains::validContentCode($code)) {
            return $this->apiError('Not found.', null, 404);
        }
        if (!$this->store->domainReady($d)) {
            return $this->apiError('This content is not available yet.', ['code' => 'deen_not_ready'], 503);
        }
        if (!$this->store->allServable([DeenDomains::guideKey($d, $code)])) {
            return $this->apiError('This content is not available.', ['code' => 'deen_source_unavailable'], 404);
        }
        $path = $this->store->file("{$d}/{$code}/section/{$id}.json");
        $j = $path ? json_decode((string) file_get_contents($path), true) : null;
        if (!is_array($j) || !isset($j['data']['section']['blocks'])) {
            return $this->apiError('Not found.', null, 404);
        }
        $quranOk = $this->store->ready() && $this->store->allServable(DeenQuranKeys::TEXT);
        $max = max(1, (int) config('deen.resolve_ayahs_max', 40));
        $cache = [];
        foreach ($j['data']['section']['blocks'] as $i => $b) {
            if (($b['type'] ?? '') !== 'ayah') {
                continue;
            }
            if (!$quranOk) {
                $j['data']['section']['blocks'][$i]['ayahs'] = null;
                continue;
            }
            $s = (int) $b['s'];
            $rows = [];
            for ($a = (int) $b['a']; $a <= (int) $b['to'] && count($rows) < $max; $a++) {
                $row = $this->ayah($cache, $s, $a);
                if ($row !== null) {
                    $rows[] = $row;
                }
            }
            $j['data']['section']['blocks'][$i]['ayahs'] = $rows ?: null;
            $j['data']['section']['blocks'][$i]['truncated'] = ((int) $b['to'] - (int) $b['a'] + 1) > count($rows);
        }
        // مثال تطبيقي (ex) ليه موضع آية: بنضيف نص الآية كاملة عشان الطالب يشوف الكلمة في سياقها.
        foreach ($j['data']['section']['blocks'] as $i => $b) {
            if (($b['type'] ?? '') !== 'ex' || !isset($b['s'])) {
                continue;
            }
            $row = $quranOk ? $this->ayah($cache, (int) $b['s'], (int) $b['a']) : null;
            $j['data']['section']['blocks'][$i]['ayah_text'] = $row['t'] ?? null;
        }
        $res = $this->apiSuccess($j['data']);
        $res->header('Cache-Control', $this->deenCacheControl());
        $res->setEtag(md5($this->store->domainVersion($d) . '|' . $this->store->domainReviewRev($d)
            . '|' . $this->store->version() . '.' . $this->store->reviewRev() . "|{$code}|{$id}|ayahs"));
        $res->isNotModified($request);

        return $res;
    }

    public function search(Request $request): JsonResponse
    {
        $sources = $this->servable();
        if (!$sources) {
            return $this->apiError('This content is not available yet.', ['code' => 'deen_not_ready'], 503);
        }
        $raw = mb_substr(trim((string) $request->query('q', '')), 0, 60);
        $q = HadithImporter::fold($raw);
        if (mb_strlen($q) < 2) {
            return $this->apiError('Query is too short.', ['q' => ['min 2 characters']], 422);
        }
        $words = array_slice(array_values(array_filter(explode(' ', $q), fn ($w) => $w !== '')), 0, 6);
        $only = (string) $request->query('guide', '');
        if ($only !== '') {
            $sources = array_values(array_filter($sources, fn ($s) => $s['code'] === $only));
            if (!$sources) {
                return $this->apiError('Guide not found.', null, 404);
            }
        }
        $limit = max(1, min(50, (int) $request->query('limit', 30)));
        $offset = max(0, min(self::SEARCH_CAP, (int) $request->query('offset', 0)));

        $items = [];
        $total = 0;
        $capped = false;
        foreach ($sources as $s) {
            $path = $this->store->file("{$this->domain()}/{$s['code']}/search.txt");
            if (!$path || !($fh = @fopen($path, 'rb'))) {
                continue;
            }
            while (($line = fgets($fh)) !== false) {
                $p = explode('|', rtrim($line, "\r\n"), 3);   // id|normalized|title
                if (count($p) < 3) {
                    continue;
                }
                foreach ($words as $w) {
                    if (strpos($p[1], $w) === false) {
                        continue 2;
                    }
                }
                $total++;
                if ($total > $offset && count($items) < $limit) {
                    $items[] = ['guide' => $s['code'], 'guide_name' => $s['name_ar'] ?? null, 'id' => $p[0], 'title' => $p[2]];
                }
                if ($total >= self::SEARCH_CAP) {
                    $capped = true;
                    break;
                }
            }
            fclose($fh);
            if ($capped) {
                break;
            }
        }

        return $this->apiSuccess(['q' => $raw, 'total' => $total, 'capped' => $capped, 'offset' => $offset, 'items' => $items])
            ->header('Cache-Control', 'private, max-age=3600');
    }

    // ------------------------------------------------------------------ internals

    /** @return list<array<string,mixed>> */
    protected function servable(): array
    {
        $d = $this->domain();
        $skip = strlen($d) + 1;
        $out = [];
        foreach ((array) ($this->store->manifestOf($d)['sources'] ?? []) as $s) {
            $key = (string) ($s['key'] ?? '');
            $code = (string) ($s['code'] ?? substr($key, $skip));
            if ($key === '' || !DeenDomains::validContentCode($code) || !$this->store->sourceServable($key)) {
                continue;
            }
            $out[] = ['code' => $code, 'key' => $key] + $s;
        }
        usort($out, fn ($a, $b) => ((int) ($a['order'] ?? 99)) <=> ((int) ($b['order'] ?? 99)));

        return $out;
    }

    /** @param array<int,array<int,mixed>> $cache @return array{a:int,t:string}|null */
    private function ayah(array &$cache, int $s, int $a): ?array
    {
        if (!isset($cache[$s])) {
            $p = $this->store->file("quran/surah/{$s}.json");
            $q = $p ? json_decode((string) file_get_contents($p), true) : null;
            $cache[$s] = is_array($q) ? (array) ($q['data']['ayahs'] ?? []) : [];
        }
        $row = $cache[$s][$a - 1] ?? null;

        return is_array($row) && ($row['a'] ?? null) === $a ? ['a' => $a, 't' => (string) ($row['t'] ?? '')] : null;
    }

    private function file(Request $request, string $code, string $relative): Response
    {
        if (!DeenDomains::validContentCode($code)) {
            return $this->apiError('Not found.', null, 404);
        }

        return $this->serveDeenFile($request, $this->store, $this->domain(), $relative, DeenDomains::guideKey($this->domain(), $code));
    }
}
