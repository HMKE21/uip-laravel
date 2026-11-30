<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ServesDeenFiles;
use App\Http\Controllers\Controller;
use App\Services\Deen\DeenDomains;
use App\Services\Deen\DeenStore;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * قسم الدين — بند 3: الأذكار والأدعية. /api/v1/deen/adhkar/*
 *   GET /adhkar/catalog                      مجموعات الأذكار المتاحة (المعتمدة لو require_approval شغّال) + بيانات المصدر والترخيص
 *   GET /adhkar/{code}/index                 فهرس الفئات (من غير النصوص — خفيف للقائمة)
 *   GET /adhkar/{code}/category/{id}         فئة واحدة بكل أذكارها (id زي morning / evening / c12)
 *   GET /adhkar/{code}/bundle                كل حاجة في ملف واحد (للأوفلاين)
 * الملفات ثابتة اتولّدت بأمر deen:import-adhkar، والتقديم من الملف مباشرة مع ETag. حالة الأذكار نفسها (إيه اللي خلّصته النهارده) على الجهاز
 * أو في مجموعات المزامنة بتاعته — مفيش أي تتبع للمستخدم هنا.
 */
class DeenAdhkarController extends Controller
{
    use ServesDeenFiles;

    public function __construct(private DeenStore $store)
    {
    }

    public function catalog(Request $request): Response
    {
        $items = [];
        foreach ((array) ($this->store->manifestOf(DeenDomains::ADHKAR)['sources'] ?? []) as $s) {
            $key = (string) ($s['key'] ?? '');
            if ($key === '' || !$this->store->sourceServable($key)) {
                continue;
            }
            $items[] = [
                'code' => (string) ($s['code'] ?? substr($key, 7)), 'key' => $key,
                'name_ar' => $s['name_ar'] ?? null, 'name_en' => $s['name_en'] ?? null,
                'categories' => (int) ($s['categories'] ?? 0), 'items' => (int) ($s['items'] ?? 0),
                'license' => $s['license'] ?? null, 'license_url' => $s['license_url'] ?? null,
                'attribution' => $s['attribution'] ?? null, 'source_url' => $s['source_url'] ?? null,
            ];
        }
        $res = $this->apiSuccess(['ready' => $this->store->domainReady(DeenDomains::ADHKAR), 'items' => $items]);
        $res->header('Cache-Control', $this->deenCacheControl());
        $res->setEtag(md5($this->store->domainVersion(DeenDomains::ADHKAR) . '|' . $this->store->domainReviewRev(DeenDomains::ADHKAR) . '|catalog'));
        $res->isNotModified($request);

        return $res;
    }

    public function index(Request $request, string $code): Response
    {
        return $this->file($request, $code, "adhkar/{$code}/index.json");
    }

    public function category(Request $request, string $code, string $id): Response
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $id)) {
            return $this->apiError('Category not found.', null, 404);
        }

        return $this->file($request, $code, "adhkar/{$code}/cat/{$id}.json");
    }

    public function bundle(Request $request, string $code): Response
    {
        return $this->file($request, $code, "adhkar/{$code}/bundle.json");
    }

    private function file(Request $request, string $code, string $relative): Response
    {
        if (!DeenDomains::validCode($code)) {
            return $this->apiError('Not found.', null, 404);
        }

        return $this->serveDeenFile($request, $this->store, DeenDomains::ADHKAR, $relative, DeenDomains::adhkarKey($code));
    }
}
