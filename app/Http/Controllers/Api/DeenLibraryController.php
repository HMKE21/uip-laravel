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
 * قسم الدين — بند 12: المكتبة الإسلامية (كتب + صوتيات + إذاعة). /api/v1/deen/library/*
 *   GET /library/catalog                       الرفوف المتاحة (المعتمدة لو require_approval شغّال) + الأعداد + المصدر والترخيص
 *   GET /library/search?q=&shelf=&limit=&offset=   بحث في الكتب (عناوين وفصول ونص) + عناوين السلاسل + أسماء الإذاعات
 *   GET /library/{shelf}/catalog               كتالوج الرف (books|audio|radio) + التصنيفات المستخدمة
 *   GET /library/books/{id}/index              الكتاب: بياناته + الروابط + المراجع + فهرس الفصول (من غير الفقرات)
 *   GET /library/books/{id}/chapter/{cid}      فصل كامل + السابق/التالي (للكتب النصية)
 *   GET /library/books/{id}/bundle             الكتاب كله في ملف واحد (للأوفلاين — للكتب النصية)
 *   GET /library/audio/{id}                    سلسلة صوتية بحلقاتها وروابطها المباشرة
 * كل رف مصدر مراجعة مستقل (library-books / library-audio / library-radio). مفيش ملفات صوت بتتخزّن عندنا — روابط لصاحب الحق.
 * مفيش سجل قراءة ولا استماع بيتجمّع هنا: ملفات ثابتة وصفر استعلام داتا بيز.
 */
class DeenLibraryController extends Controller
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
                'shelf' => $s['shelf'], 'key' => $s['key'], 'name_ar' => $s['name_ar'] ?? null, 'name_en' => $s['name_en'] ?? null,
                'icon' => $s['icon'] ?? null, 'order' => (int) ($s['order'] ?? 99), 'items' => (int) ($s['items'] ?? 0),
                'license' => $s['license'] ?? null, 'license_url' => $s['license_url'] ?? null,
                'attribution' => $s['attribution'] ?? null, 'notice' => $s['notice'] ?? null, 'source_url' => $s['source_url'] ?? null,
            ];
        }
        $res = $this->apiSuccess(['ready' => $this->store->domainReady(DeenDomains::LIBRARY), 'items' => $items]);
        $res->header('Cache-Control', $this->deenCacheControl());
        $res->setEtag(md5($this->store->domainVersion(DeenDomains::LIBRARY) . '|' . $this->store->domainReviewRev(DeenDomains::LIBRARY) . '|catalog'));
        $res->isNotModified($request);

        return $res;
    }

    public function shelfCatalog(Request $request, string $shelf): Response
    {
        return $this->file($request, $shelf, "library/{$shelf}/catalog.json");
    }

    public function bookIndex(Request $request, string $id): Response
    {
        return $this->file($request, 'books', "library/books/{$id}/index.json");
    }

    public function bookBundle(Request $request, string $id): Response
    {
        return $this->file($request, 'books', "library/books/{$id}/bundle.json");
    }

    public function bookChapter(Request $request, string $id, string $cid): Response
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,59}$/', $cid)) {
            return $this->apiError('Not found.', null, 404);
        }

        return $this->file($request, 'books', "library/books/{$id}/chapter/{$cid}.json");
    }

    public function series(Request $request, string $id): Response
    {
        return $this->file($request, 'audio', "library/audio/series/{$id}.json");
    }

    public function search(Request $request): JsonResponse
    {
        $sources = $this->servable();
        if (!$sources) {
            return $this->apiError('Library content is not available yet.', ['code' => 'deen_not_ready'], 503);
        }
        $raw = mb_substr(trim((string) $request->query('q', '')), 0, 60);
        $q = HadithImporter::fold($raw);
        if (mb_strlen($q) < 2) {
            return $this->apiError('Query is too short.', ['q' => ['min 2 characters']], 422);
        }
        $words = array_slice(array_values(array_filter(explode(' ', $q), fn ($w) => $w !== '')), 0, 6);
        $only = (string) $request->query('shelf', '');
        if ($only !== '') {
            $sources = array_values(array_filter($sources, fn ($s) => $s['shelf'] === $only));
            if (!$sources) {
                return $this->apiError('Shelf not found.', null, 404);
            }
        }
        $limit = max(1, min(50, (int) $request->query('limit', 30)));
        $offset = max(0, min(self::SEARCH_CAP, (int) $request->query('offset', 0)));

        $items = [];
        $total = 0;
        $capped = false;
        $hit = function (array $row) use (&$items, &$total, &$capped, $offset, $limit): void {
            $total++;
            if ($total > $offset && count($items) < $limit) {
                $items[] = $row;
            }
            if ($total >= self::SEARCH_CAP) {
                $capped = true;
            }
        };
        $match = function (string $hay) use ($words): bool {
            foreach ($words as $w) {
                if (strpos($hay, $w) === false) {
                    return false;
                }
            }

            return true;
        };

        foreach ($sources as $s) {
            if ($capped) {
                break;
            }
            if ($s['shelf'] === 'books') {
                $path = $this->store->file('library/books/search.txt');
                if (!$path || !($fh = @fopen($path, 'rb'))) {
                    continue;
                }
                // bookId|chapterId|normalized|chapterTitle|bookTitle  (chapterId='-' = بيانات الكتاب نفسه)
                while (!$capped && ($line = fgets($fh)) !== false) {
                    $p = explode('|', rtrim($line, "\r\n"), 5);
                    if (count($p) < 5 || !$match($p[2])) {
                        continue;
                    }
                    $hit($p[1] === '-'
                        ? ['shelf' => 'books', 'id' => $p[0], 'title' => $p[4]]
                        : ['shelf' => 'books', 'id' => $p[0], 'chapter' => $p[1], 'title' => $p[3], 'book_title' => $p[4]]);
                }
                fclose($fh);
                continue;
            }
            // الصوتيات والإذاعات: كتالوج صغير — بحث في العنوان/الاسم والمتحدث والملخص والوسوم.
            $path = $this->store->file("library/{$s['shelf']}/catalog.json");
            $j = $path ? json_decode((string) file_get_contents($path), true) : null;
            foreach ((array) ($j['data']['items'] ?? []) as $it) {
                if ($capped) {
                    break;
                }
                $title = (string) ($it['title_ar'] ?? $it['name_ar'] ?? '');
                $hay = HadithImporter::fold(implode(' ', [
                    $title, (string) ($it['title_en'] ?? $it['name_en'] ?? ''), (string) ($it['speaker_ar'] ?? ''),
                    (string) ($it['summary'] ?? ''), implode(' ', (array) ($it['tags'] ?? [])),
                ]));
                if ($match($hay)) {
                    $hit(['shelf' => $s['shelf'], 'id' => (string) ($it['id'] ?? ''), 'title' => $title]);
                }
            }
        }

        return $this->apiSuccess(['q' => $raw, 'total' => $total, 'capped' => $capped, 'offset' => $offset, 'items' => $items])
            ->header('Cache-Control', 'private, max-age=3600');
    }

    // ------------------------------------------------------------------ internals

    /** @return list<array<string,mixed>> الرفوف المتاحة للمستخدم */
    private function servable(): array
    {
        $out = [];
        foreach ((array) ($this->store->manifestOf(DeenDomains::LIBRARY)['sources'] ?? []) as $s) {
            $key = (string) ($s['key'] ?? '');
            $shelf = (string) ($s['code'] ?? substr($key, 8));
            if ($key === '' || !in_array($shelf, DeenDomains::SHELVES, true) || $key !== DeenDomains::libraryKey($shelf) || !$this->store->sourceServable($key)) {
                continue;
            }
            $out[] = ['shelf' => $shelf, 'key' => $key] + $s;
        }
        usort($out, fn ($a, $b) => ((int) ($a['order'] ?? 99)) <=> ((int) ($b['order'] ?? 99)));

        return $out;
    }

    private function file(Request $request, string $shelf, string $relative): Response
    {
        if (!in_array($shelf, DeenDomains::SHELVES, true)) {
            return $this->apiError('Not found.', null, 404);
        }

        return $this->serveDeenFile($request, $this->store, DeenDomains::LIBRARY, $relative, DeenDomains::libraryKey($shelf));
    }
}
