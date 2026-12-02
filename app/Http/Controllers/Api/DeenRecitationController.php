<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ServesDeenFiles;
use App\Http\Controllers\Controller;
use App\Services\Deen\DeenDomains;
use App\Services\Deen\DeenStore;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * قسم الدين — بند 13: موديلات التعرف على التلاوة (بتشتغل على جهاز المستخدم).
 *
 *   GET /api/v1/deen/recitation/catalog                  الموديلات المتاحة (المعتمدة) + ترخيصها وإسنادها وملفاتها وبصماتها
 *   GET /api/v1/deen/recitation/{code}                   بطاقة الموديل (model-card.json)
 *   GET /api/v1/deen/recitation/{code}/files/{name}      ملف من ملفات الموديل (بيدعم Range عشان التحميل يتكمّل لو اتقطع)
 *
 * السيرفر هنا بيقدّم الموديل بس. مفيش أي endpoint بيستقبل صوت أو نتيجة تعرّف، ومفيش تسجيل لمين نزّل إيه
 * (المسار تحت /deen/ مستبعد من سجل النشاط). الملف بيتقدّم بنفس بوابة المراجعة (DeenStore::sourceServable):
 * الموقوف أو غير المعتمد (لو require_approval شغّال) بيرجع 404، والفرونت بيمسحه من الجهاز لما يختفي من الكتالوج.
 * الأسماء المسموحة هي اللي اتسجّلت في المانيفست وقت البناء بس (مفيش path من المستخدم بيوصل للدسك).
 */
class DeenRecitationController extends Controller
{
    use ServesDeenFiles;

    public function __construct(private DeenStore $store)
    {
    }

    public function catalog(Request $request): Response
    {
        $items = [];
        foreach ($this->servable() as $s) {
            $items[] = $this->publicEntry($s);
        }
        // الافتراضي هو الوحيد اللي بيظهر. لو مش متاح دلوقتي (مش معتمد / موقوف / ملفاته ناقصة) بيتقدّم الباقي كاحتياطي.
        $default = array_values(array_filter($items, fn ($i) => $i['default']));
        if ($default) {
            $items = $default;
        }
        usort($items, fn ($a, $b) => [$b['default'] ? 1 : 0, $a['bytes']] <=> [$a['default'] ? 1 : 0, $b['bytes']]);
        $etag = md5($this->store->domainVersion(DeenDomains::RECITATION) . '|' . $this->store->domainReviewRev(DeenDomains::RECITATION) . '|catalog|' . (string) config('deen_recitation.default_model', '') . '|' . (config('deen_recitation.enabled') ? '1' : '0'));
        $probe = response('')->setEtag($etag);
        $probe->headers->set('Cache-Control', $this->deenCacheControl());
        if ($probe->isNotModified($request)) {
            return $probe;
        }
        $res = $this->apiSuccess(['ready' => $this->store->domainReady(DeenDomains::RECITATION), 'items' => $items]);
        $res->header('Cache-Control', $this->deenCacheControl());
        $res->setEtag($etag);

        return $res;
    }

    public function card(Request $request, string $code): Response
    {
        if (!config('deen_recitation.enabled')) {
            return $this->apiError('This content is not available.', ['code' => 'deen_source_unavailable'], 404);
        }

        return $this->serveDeenFile($request, $this->store, DeenDomains::RECITATION, "recitation/{$code}/model-card.json", DeenDomains::recitationKey($code));
    }

    public function file(Request $request, string $code, string $name): Response
    {
        if (!config('deen_recitation.enabled')) {
            return $this->apiError('This content is not available.', ['code' => 'deen_source_unavailable'], 404);
        }
        $key = DeenDomains::recitationKey($code);
        if (!$this->store->domainReady(DeenDomains::RECITATION)) {
            return $this->apiError('This content is not available yet.', ['code' => 'deen_not_ready'], 503);
        }
        if (!$this->store->sourceServable($key)) {
            return $this->apiError('This content is not available.', ['code' => 'deen_source_unavailable'], 404);
        }
        $registered = null;
        foreach ((array) ($this->store->sourceEntry($key)['meta']['files'] ?? []) as $f) {
            if (($f['name'] ?? null) === $name) {
                $registered = $f;
                break;
            }
        }
        $path = $registered ? $this->store->file("recitation/{$code}/files/{$name}") : null;
        if (!$registered || !$path) {
            return $this->apiError('Not found.', null, 404);
        }
        $types = (array) config('deen_recitation.allowed_extensions', []);
        $type = (string) ($types[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? 'application/octet-stream');
        $res = new BinaryFileResponse($path, 200, [
            'Content-Type'           => $type,
            'Cache-Control'          => $this->deenCacheControl(),
            'X-Content-Type-Options' => 'nosniff',
            'Accept-Ranges'          => 'bytes',
        ], false, null, false, false);
        // ETag = بصمة الملف نفسها: الفرونت يقدر يتحقق منها بعد التحميل (sha256) ويقارنها بالكتالوج.
        $res->setEtag((string) ($registered['sha256'] ?? md5($path)));
        $res->isNotModified($request);

        return $res;
    }

    /** @return list<array<string,mixed>> مصادر الموديلات المتاحة للتقديم. */
    private function servable(): array
    {
        if (!config('deen_recitation.enabled')) {
            return [];
        }
        $out = [];
        foreach ((array) ($this->store->manifestOf(DeenDomains::RECITATION)['sources'] ?? []) as $s) {
            $k = (string) ($s['key'] ?? '');
            $code = (string) ($s['code'] ?? substr($k, 11));
            if ($k !== '' && DeenDomains::validCode($code) && $this->store->sourceServable($k)) {
                $out[] = $s;
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $s @return array<string,mixed> */
    private function publicEntry(array $s): array
    {
        $code = (string) $s['code'];
        $meta = (array) ($s['meta'] ?? []);
        $files = [];
        foreach ((array) ($meta['files'] ?? []) as $f) {
            $files[] = ['name' => (string) $f['name'], 'bytes' => (int) $f['bytes'], 'sha256' => (string) $f['sha256'], 'path' => "recitation/{$code}/files/{$f['name']}"];
        }

        return [
            'id'            => $code,
            'name_ar'       => (string) ($s['name_ar'] ?? $code),
            'name_en'       => (string) ($s['name_en'] ?? $code),
            'version'       => substr((string) ($s['sha256'] ?? ''), 0, 12),
            'bytes'         => (int) ($meta['bytes'] ?? 0),
            'files'         => $files,
            'runtime'       => (array) ($meta['runtime'] ?? []),
            'license'       => (string) ($s['license'] ?? ''),
            'license_url'   => (string) ($s['license_url'] ?? ''),
            'attribution'   => (string) ($s['attribution'] ?? ''),
            'source_url'    => (string) ($s['source_url'] ?? ''),
            'notice'        => (string) ($s['notice'] ?? ''),
            // رقم الناشر نفسه، مش قياس مستقل.
            'published_wer' => $meta['published_wer'] ?? null,
            'wer_source'    => 'publisher',
            'on_device'     => true,
            'default'       => $code === (string) config('deen_recitation.default_model', ''),
        ];
    }
}
