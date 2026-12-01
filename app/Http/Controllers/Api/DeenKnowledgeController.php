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
 * قسم الدين — بند 9: المعرفة الإسلامية (فقه، سيرة، قصص الأنبياء، تاريخ) كنظام محتوى واحد. /api/v1/deen/knowledge/*
 *   GET /knowledge/catalog                          الأقسام المتاحة (المعتمدة لو require_approval شغّال) + الأعداد + المصدر والترخيص + أسماء نطاقات الحكم والمذاهب
 *   GET /knowledge/{section}/index                  فهرس القسم: المواضيع والمواد (عنوان + ملخص + تاريخ/نطاق) من غير الفقرات
 *   GET /knowledge/{section}/entry/{id}[?ayahs=1]   مادة كاملة (+ السابق/التالي). ayahs=1 بيضيف نص الآيات (من نص المصحف المعتمد) لفقرات الآيات
 *   GET /knowledge/{section}/bundle                 القسم كله في ملف واحد (للأوفلاين)
 *   GET /knowledge/search?q=&section=&limit=&offset=   بحث في العناوين والملخصات والفقرات والوسوم (من غير تشكيل)
 * كل قسم مصدر مراجعة مستقل (knowledge-<section>) فمراجع الفقه غير مراجع التاريخ. ملفات ثابتة: صفر استعلام داتا بيز.
 * فقرات الحديث بتشاور على كتاب/رقم في مكتبة الحديث (hadith) — الفرونت بيجيب نصها من /hadith/{c}/n/{n} لو الكتاب متاح.
 */
class DeenKnowledgeController extends Controller
{
    use ServesDeenFiles;

    private const SEARCH_CAP = 200;

    public function __construct(private DeenStore $store)
    {
    }

    public function catalog(Request $request): Response
    {
        $items = [];
        foreach ($this->servable() as $s) {
            $items[] = [
                'code' => $s['code'], 'key' => $s['key'], 'name_ar' => $s['name_ar'] ?? null, 'name_en' => $s['name_en'] ?? null,
                'icon' => $s['icon'] ?? null, 'order' => (int) ($s['order'] ?? 99),
                'topics' => (int) ($s['topics'] ?? 0), 'items' => (int) ($s['items'] ?? 0),
                'license' => $s['license'] ?? null, 'license_url' => $s['license_url'] ?? null,
                'attribution' => $s['attribution'] ?? null, 'source_url' => $s['source_url'] ?? null,
            ];
        }
        $res = $this->apiSuccess([
            'ready'    => $this->store->domainReady(DeenDomains::KNOWLEDGE),
            'scopes'   => (object) (array) config('deen.knowledge.scopes', []),
            'madhhabs' => (object) (array) config('deen.knowledge.madhhabs', []),
            'items'    => $items,
        ]);
        $res->header('Cache-Control', $this->deenCacheControl());
        $res->setEtag(md5($this->store->domainVersion(DeenDomains::KNOWLEDGE) . '|' . $this->store->domainReviewRev(DeenDomains::KNOWLEDGE) . '|catalog'));
        $res->isNotModified($request);

        return $res;
    }

    public function index(Request $request, string $section): Response
    {
        return $this->file($request, $section, "knowledge/{$section}/index.json");
    }

    public function bundle(Request $request, string $section): Response
    {
        return $this->file($request, $section, "knowledge/{$section}/bundle.json");
    }

    public function entry(Request $request, string $section, string $id): Response
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,59}$/', $id)) {
            return $this->apiError('Not found.', null, 404);
        }
        if (!$request->boolean('ayahs')) {
            return $this->file($request, $section, "knowledge/{$section}/entry/{$id}.json");
        }

        // مع ayahs=1: نفس الملف + نص الآيات. النص بيتاخد من المصحف المعتمد فقط (نفس بوابة قارئ المصحف) وكما هو من غير تعديل.
        if (!DeenDomains::validCode($section)) {
            return $this->apiError('Not found.', null, 404);
        }
        if (!$this->store->domainReady(DeenDomains::KNOWLEDGE)) {
            return $this->apiError('This content is not available yet.', ['code' => 'deen_not_ready'], 503);
        }
        if (!$this->store->allServable([DeenDomains::knowledgeKey($section)])) {
            return $this->apiError('This content is not available.', ['code' => 'deen_source_unavailable'], 404);
        }
        $path = $this->store->file("knowledge/{$section}/entry/{$id}.json");
        $j = $path ? json_decode((string) file_get_contents($path), true) : null;
        if (!is_array($j) || !isset($j['data']['entry'])) {
            return $this->apiError('Not found.', null, 404);
        }
        $quranOk = $this->store->ready() && $this->store->allServable(DeenQuranKeys::TEXT);
        $max = max(1, (int) config('deen.knowledge.limits.resolve_ayahs_max', 40));
        $cache = [];
        foreach ($j['data']['entry']['blocks'] as $i => $b) {
            if (($b['type'] ?? '') !== 'ayah') {
                continue;
            }
            if (!$quranOk) {
                $j['data']['entry']['blocks'][$i]['ayahs'] = null;
                continue;
            }
            $s = (int) $b['s'];
            if (!isset($cache[$s])) {
                $p = $this->store->file("quran/surah/{$s}.json");
                $q = $p ? json_decode((string) file_get_contents($p), true) : null;
                $cache[$s] = is_array($q) ? (array) ($q['data']['ayahs'] ?? []) : [];
            }
            $rows = [];
            for ($a = (int) $b['a']; $a <= (int) $b['to'] && count($rows) < $max; $a++) {
                $row = $cache[$s][$a - 1] ?? null;
                if (is_array($row) && ($row['a'] ?? null) === $a) {
                    $rows[] = ['a' => $a, 't' => (string) ($row['t'] ?? '')];
                }
            }
            $j['data']['entry']['blocks'][$i]['ayahs'] = $rows ?: null;
            $j['data']['entry']['blocks'][$i]['truncated'] = ((int) $b['to'] - (int) $b['a'] + 1) > count($rows);
        }
        $res = $this->apiSuccess($j['data']);
        $res->header('Cache-Control', $this->deenCacheControl());
        $res->setEtag(md5($this->store->domainVersion(DeenDomains::KNOWLEDGE) . '|' . $this->store->domainReviewRev(DeenDomains::KNOWLEDGE)
            . '|' . $this->store->version() . '.' . $this->store->reviewRev() . "|{$section}|{$id}|ayahs"));
        $res->isNotModified($request);

        return $res;
    }

    public function search(Request $request): JsonResponse
    {
        $sources = $this->servable();
        if (!$sources) {
            return $this->apiError('Knowledge content is not available yet.', ['code' => 'deen_not_ready'], 503);
        }
        $raw = mb_substr(trim((string) $request->query('q', '')), 0, 60);
        $q = HadithImporter::fold($raw);
        if (mb_strlen($q) < 2) {
            return $this->apiError('Query is too short.', ['q' => ['min 2 characters']], 422);
        }
        $words = array_slice(array_values(array_filter(explode(' ', $q), fn ($w) => $w !== '')), 0, 6);
        $only = (string) $request->query('section', '');
        if ($only !== '') {
            $sources = array_values(array_filter($sources, fn ($s) => $s['code'] === $only));
            if (!$sources) {
                return $this->apiError('Section not found.', null, 404);
            }
        }
        $limit = max(1, min(50, (int) $request->query('limit', 30)));
        $offset = max(0, min(self::SEARCH_CAP, (int) $request->query('offset', 0)));

        $items = [];
        $total = 0;
        $capped = false;
        foreach ($sources as $s) {
            $path = $this->store->file("knowledge/{$s['code']}/search.txt");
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
                    $items[] = ['section' => $s['code'], 'id' => $p[0], 'title' => $p[2]];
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
    private function servable(): array
    {
        $out = [];
        foreach ((array) ($this->store->manifestOf(DeenDomains::KNOWLEDGE)['sources'] ?? []) as $s) {
            $key = (string) ($s['key'] ?? '');
            $code = (string) ($s['code'] ?? substr($key, 10));
            if ($key === '' || !DeenDomains::validCode($code) || !$this->store->sourceServable($key)) {
                continue;
            }
            $out[] = ['code' => $code, 'key' => $key] + $s;
        }
        usort($out, fn ($a, $b) => ((int) ($a['order'] ?? 99)) <=> ((int) ($b['order'] ?? 99)));

        return $out;
    }

    private function file(Request $request, string $section, string $relative): Response
    {
        if (!DeenDomains::validCode($section)) {
            return $this->apiError('Not found.', null, 404);
        }

        return $this->serveDeenFile($request, $this->store, DeenDomains::KNOWLEDGE, $relative, DeenDomains::knowledgeKey($section));
    }
}
