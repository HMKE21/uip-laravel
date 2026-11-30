<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Services\Deen\DeenStore;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * قسم الدين — تقديم ملف JSON جاهز من storage/app/deen كما هو (من غير أي استعلام داتا بيز).
 * مشترك بين كونترولرز الأذكار والأدوات: بوابة الحالة (DeenStore::allServable) + ETag من نسخة المجال + Cache-Control قصير
 * عشان إيقاف مصدر يوصل للمستخدمين بسرعة. الكلاس اللي بيستخدمه لازم يكون عنده apiError (Controller).
 */
trait ServesDeenFiles
{
    /** @param string|array<int,string> $sourceKey مفتاح/مفاتيح المصدر اللي لازم تكون متاحة */
    protected function serveDeenFile(Request $request, DeenStore $store, string $domain, string $relative, string|array $sourceKey): Response
    {
        if (!$store->domainReady($domain)) {
            return $this->apiError('This content is not available yet.', ['code' => 'deen_not_ready'], 503);
        }
        if (!$store->allServable((array) $sourceKey)) {
            return $this->apiError('This content is not available.', ['code' => 'deen_source_unavailable'], 404);
        }
        $path = $store->file($relative);
        if (!$path) {
            return $this->apiError('Not found.', null, 404);
        }
        $res = new BinaryFileResponse($path, 200, [
            'Content-Type'           => 'application/json; charset=utf-8',
            'Cache-Control'          => $this->deenCacheControl(),
            'X-Content-Type-Options' => 'nosniff',
        ], false, null, false, false);
        $res->setEtag(md5($store->domainVersion($domain) . '|' . $store->domainReviewRev($domain) . '|' . $relative));
        $res->isNotModified($request);

        return $res;
    }

    protected function deenCacheControl(): string
    {
        return 'private, max-age=' . max(60, (int) config('deen.cache_ttl', 3600)) . ', stale-while-revalidate=86400';
    }
}
