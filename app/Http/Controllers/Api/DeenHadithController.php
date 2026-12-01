<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ServesDeenFiles;
use App\Http\Controllers\Controller;
use App\Services\Deen\DeenDomains;
use App\Services\Deen\DeenStore;
use App\Services\Deen\HadithImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * قسم الدين — بند 8: مكتبة الحديث. /api/v1/deen/hadith/*
 *   GET /hadith/catalog                       الكتب المتاحة (المعتمدة لو require_approval شغّال) + المصدر والترخيص وأعداد الأحاديث والدرجات
 *   GET /hadith/{code}/index                  بيانات الكتاب + فهرس الكتب (الأبواب الكبرى) — خفيف
 *   GET /hadith/{code}/book/{i}               أحاديث كتاب واحد (i = ترتيبه 1..N في الفهرس)
 *   GET /hadith/{code}/n/{n}                  حديث برقمه (مع بيانات كتابه) — للمشاركة والروابط
 *   GET /hadith/search?q=&c=&grade=&limit=&offset=    بحث في نص الأحاديث (من غير تشكيل). c = كتاب واحد (أو كل الكتب المتاحة لو اتشال). q رقم بس + c = بحث برقم الحديث.
 * كله ملفات ثابتة اتولّدت بأمر deen:import-hadith: صفر استعلام داتا بيز. علامات المستخدم (المفضلة) على الجهاز وبتتزامن اختياريًا (مجموعتا hadith / hmarks).
 */
class DeenHadithController extends Controller
{
    use ServesDeenFiles;

    private const SEARCH_CAP = 300;
    private const GRADE_BY_CHAR = ['s' => 'sahih', 'h' => 'hasan', 'd' => 'daif', 'm' => 'mawdu', 'o' => 'other'];

    public function __construct(private DeenStore $store)
    {
    }

    public function catalog(Request $request): Response
    {
        $items = [];
        foreach ($this->servable() as $s) {
            $items[] = [
                'code' => $s['code'], 'key' => $s['key'],
                'name_ar' => $s['name_ar'] ?? null, 'name_en' => $s['name_en'] ?? null, 'author_ar' => $s['author_ar'] ?? null,
                'kind' => $s['kind'] ?? 'other', 'order' => (int) ($s['order'] ?? 99),
                'books' => (int) ($s['books'] ?? 0), 'items' => (int) ($s['items'] ?? 0), 'graded' => (int) ($s['graded'] ?? 0),
                'license' => $s['license'] ?? null, 'license_url' => $s['license_url'] ?? null,
                'attribution' => $s['attribution'] ?? null, 'source_url' => $s['source_url'] ?? null,
            ];
        }
        usort($items, fn ($a, $b) => $a['order'] <=> $b['order']);
        $res = $this->apiSuccess([
            'ready' => $this->store->domainReady(DeenDomains::HADITH),
            'grades' => (object) (array) config('deen.hadith.grades', []),
            'items' => $items,
        ]);
        $res->header('Cache-Control', $this->deenCacheControl());
        $res->setEtag(md5($this->store->domainVersion(DeenDomains::HADITH) . '|' . $this->store->domainReviewRev(DeenDomains::HADITH) . '|catalog'));
        $res->isNotModified($request);

        return $res;
    }

    public function index(Request $request, string $code): Response
    {
        return $this->file($request, $code, "hadith/{$code}/index.json");
    }

    public function book(Request $request, string $code, string $i): Response
    {
        return $this->file($request, $code, "hadith/{$code}/book/" . (int) $i . '.json');
    }

    /** حديث برقمه. بيدوّر في مدى أرقام الكتب أولًا، وبعدين (لو الترقيم فيه فجوات) في فهرس البحث. */
    public function number(Request $request, string $code, string $n): Response
    {
        if (!DeenDomains::validCode($code) || !preg_match('/^[0-9A-Za-z.]{1,12}$/', $n)) {
            return $this->apiError('Not found.', null, 404);
        }
        $key = DeenDomains::hadithKey($code);
        if (!$this->store->domainReady(DeenDomains::HADITH)) {
            return $this->apiError('This content is not available yet.', ['code' => 'deen_not_ready'], 503);
        }
        if (!$this->store->allServable([$key])) {
            return $this->apiError('This content is not available.', ['code' => 'deen_source_unavailable'], 404);
        }
        $found = $this->locate($code, $n);
        if ($found === null) {
            return $this->apiError('Hadith not found.', null, 404);
        }
        [$book, $hadith] = $found;
        $res = $this->apiSuccess(['code' => $code, 'book' => $book, 'hadith' => $hadith]);
        $res->header('Cache-Control', $this->deenCacheControl());
        $res->setEtag(md5($this->store->domainVersion(DeenDomains::HADITH) . '|' . $this->store->domainReviewRev(DeenDomains::HADITH) . "|{$code}|n|{$n}"));
        $res->isNotModified($request);

        return $res;
    }

    public function search(Request $request): JsonResponse
    {
        $sources = $this->servable();
        if (!$sources) {
            return $this->apiError('Hadith content is not available yet.', ['code' => 'deen_not_ready'], 503);
        }
        $raw = mb_substr(trim((string) $request->query('q', '')), 0, 60);
        $isNumber = (bool) preg_match('/^[0-9]{1,6}$/', $raw);
        $q = HadithImporter::fold($raw);
        if (!$isNumber && mb_strlen($q) < 2) {
            return $this->apiError('Query is too short.', ['q' => ['min 2 characters']], 422);
        }
        $words = $isNumber ? [] : array_slice(array_values(array_filter(explode(' ', $q), fn ($w) => $w !== '')), 0, 6);

        $c = (string) $request->query('c', '');
        if ($c !== '') {
            $sources = array_values(array_filter($sources, fn ($s) => $s['code'] === $c));
            if (!$sources) {
                return $this->apiError('Collection not found.', null, 404);
            }
        } elseif ($isNumber) {
            return $this->apiError('Searching by number needs a collection (c=).', ['c' => ['required for number search']], 422);
        }
        $grade = (string) $request->query('grade', '');
        $gradeChar = $grade === '' ? null : (array_search($grade, self::GRADE_BY_CHAR, true) ?: null);
        if ($grade !== '' && $gradeChar === null) {
            return $this->apiError('Unknown grade.', ['grade' => ['one of: ' . implode(', ', self::GRADE_BY_CHAR)]], 422);
        }
        $limit = max(1, min(50, (int) $request->query('limit', 30)));
        $offset = max(0, min(self::SEARCH_CAP, (int) $request->query('offset', 0)));

        $items = [];
        $total = 0;
        $capped = false;
        foreach ($sources as $s) {
            $path = $this->store->file("hadith/{$s['code']}/search.txt");
            if (!$path || !($fh = @fopen($path, 'rb'))) {
                continue;
            }
            while (($line = fgets($fh)) !== false) {
                $p = explode('|', rtrim($line, "\r\n"), 5);
                if (count($p) < 5) {
                    continue;
                }
                if ($gradeChar !== null && $p[2] !== $gradeChar) {
                    continue;
                }
                if ($isNumber) {
                    if ($p[1] !== $raw) {
                        continue;
                    }
                } else {
                    foreach ($words as $w) {
                        if (strpos($p[3], $w) === false) {
                            continue 2;
                        }
                    }
                }
                $total++;
                if ($total > $offset && count($items) < $limit) {
                    $items[] = [
                        'c' => $s['code'], 'b' => (int) $p[0], 'n' => $p[1],
                        'g' => self::GRADE_BY_CHAR[$p[2]] ?? null, 'x' => $p[4],
                    ];
                }
                if ($total >= self::SEARCH_CAP) {
                    $capped = true;
                    break 2;
                }
            }
            fclose($fh);
        }

        return $this->apiSuccess(['q' => $raw, 'total' => $total, 'capped' => $capped, 'offset' => $offset, 'items' => $items])
            ->header('Cache-Control', 'private, max-age=3600');
    }

    // ------------------------------------------------------------------ internals

    /** @return list<array<string,mixed>> مصادر المانيفست المتاحة (بالحقل code مضمون وصالح). */
    private function servable(): array
    {
        $out = [];
        foreach ((array) ($this->store->manifestOf(DeenDomains::HADITH)['sources'] ?? []) as $s) {
            $key = (string) ($s['key'] ?? '');
            $code = (string) ($s['code'] ?? substr($key, 7));
            if ($key === '' || !DeenDomains::validCode($code) || !$this->store->sourceServable($key)) {
                continue;
            }
            $out[] = ['code' => $code, 'key' => $key] + $s;
        }
        usort($out, fn ($a, $b) => ((int) ($a['order'] ?? 99)) <=> ((int) ($b['order'] ?? 99)));

        return $out;
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>}|null [بيانات الكتاب، الحديث] */
    private function locate(string $code, string $n): ?array
    {
        $idx = $this->json("hadith/{$code}/index.json");
        $books = (array) ($idx['data']['books'] ?? []);
        $candidates = [];
        if (is_numeric($n)) {
            foreach ($books as $b) {
                if (is_numeric($b['first'] ?? null) && is_numeric($b['last'] ?? null) && (float) $n >= (float) $b['first'] && (float) $n <= (float) $b['last']) {
                    $candidates[] = (int) $b['i'];
                }
            }
        }
        if (!$candidates) {
            $candidates = $this->booksFromSearch($code, $n);
        }
        foreach (array_slice($candidates, 0, 3) as $i) {
            $j = $this->json("hadith/{$code}/book/{$i}.json");
            foreach ((array) ($j['data']['hadiths'] ?? []) as $h) {
                if ((string) ($h['n'] ?? '') === $n) {
                    return [(array) ($j['data']['book'] ?? []), $h];
                }
            }
        }
        // مدى الأرقام ممكن يكون فيه فجوة أو تداخل: جرّب فهرس البحث لو لسه ما لقيناش.
        foreach (array_diff($this->booksFromSearch($code, $n), $candidates) as $i) {
            $j = $this->json("hadith/{$code}/book/{$i}.json");
            foreach ((array) ($j['data']['hadiths'] ?? []) as $h) {
                if ((string) ($h['n'] ?? '') === $n) {
                    return [(array) ($j['data']['book'] ?? []), $h];
                }
            }
        }

        return null;
    }

    /** @return list<int> الكتب اللي فيها حديث بالرقم ده (من فهرس البحث؛ بيقرا أول عمودين بس من كل سطر). */
    private function booksFromSearch(string $code, string $n): array
    {
        $path = $this->store->file("hadith/{$code}/search.txt");
        if (!$path || !($fh = @fopen($path, 'rb'))) {
            return [];
        }
        $out = [];
        $prefix = '|' . $n . '|';
        while (($line = fgets($fh)) !== false) {
            $p1 = strpos($line, '|');
            if ($p1 !== false && substr($line, $p1, strlen($prefix)) === $prefix) {
                $out[] = (int) substr($line, 0, $p1);
                if (count($out) >= 5) {
                    break;
                }
            }
        }
        fclose($fh);

        return array_values(array_unique($out));
    }

    /** @return array<string,mixed> */
    private function json(string $relative): array
    {
        $p = $this->store->file($relative);
        $j = $p ? json_decode((string) file_get_contents($p), true) : null;

        return is_array($j) ? $j : [];
    }

    private function file(Request $request, string $code, string $relative): Response
    {
        if (!DeenDomains::validCode($code)) {
            return $this->apiError('Not found.', null, 404);
        }

        return $this->serveDeenFile($request, $this->store, DeenDomains::HADITH, $relative, DeenDomains::hadithKey($code));
    }
}
