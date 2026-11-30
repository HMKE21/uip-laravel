<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenAudioCache;
use App\Services\Deen\DeenDomains;
use App\Services\Deen\DeenStore;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * قسم الدين — بند 2: التلاوات الصوتية.
 *   GET /api/v1/deen/audio/catalog              القرّاء المتاحين (المعتمدين لو require_approval) + السرعات وخيارات التكرار
 *   GET /api/v1/deen/audio/{reciter}/{s}/{a}    ملف الآية (mp3، بيدعم Range) — من كاش السيرفر، وأول مرة بيتجاب من المصدر
 * الملف بيتقدّم من عندنا (مش من المصدر الخارجي) عشان المصادقة والتحميل أوفلاين والـ CSP تفضل زي باقي القسم.
 */
class DeenAudioController extends Controller
{
    public function __construct(private DeenStore $store, private DeenAudioCache $cache)
    {
    }

    public function catalog(Request $request): Response
    {
        $cfg = (array) config('deen_audio', []);
        $items = [];
        if (!empty($cfg['enabled'])) {
            foreach ((array) ($this->store->manifestOf(DeenDomains::AUDIO)['sources'] ?? []) as $s) {
                $meta = (array) ($s['meta'] ?? []);
                if ($meta && $this->store->sourceServable((string) ($s['key'] ?? ''))) {
                    $items[] = $meta;
                }
            }
        }
        $src = (array) ($cfg['source'] ?? []);
        $res = $this->apiSuccess([
            'enabled'  => !empty($cfg['enabled']),
            'reciters' => $items,
            'speeds'   => array_values((array) ($cfg['speeds'] ?? [1])),
            'repeat'   => (array) ($cfg['repeat'] ?? []),
            'source'   => ['attribution' => (string) ($src['attribution'] ?? ''), 'source_url' => (string) ($src['source_url'] ?? '')],
            'path'     => 'audio/{reciter}/{s}/{a}',
        ]);
        $res->header('Cache-Control', $this->cacheControl());
        $res->setEtag(md5($this->store->domainVersion(DeenDomains::AUDIO) . '|' . $this->store->domainReviewRev(DeenDomains::AUDIO) . '|catalog'));
        $res->isNotModified($request);

        return $res;
    }

    public function ayah(Request $request, string $reciter, int $s, int $a): Response
    {
        if (!config('deen_audio.enabled')) {
            return $this->apiError('Recitations are not available.', ['code' => 'deen_audio_disabled'], 404);
        }
        $key = DeenDomains::validCode($reciter) ? DeenDomains::audioKey($reciter) : '';
        if ($key === '' || !$this->store->sourceServable($key)) {
            return $this->apiError('This recitation is not available.', ['code' => 'deen_source_unavailable'], 404);
        }
        $max = DeenAudioCache::ayahCount($s);
        if ($max === null || $a < 1 || $a > $max) {
            return $this->apiError('Ayah not found.', null, 404);
        }
        // المجلد من المانيفست (اللي اتراجع واتعتمد) مش من الإعدادات الحالية.
        $folder = (string) ($this->store->sourceEntry($key)['folder'] ?? '');
        $status = null;
        $path = $this->cache->ensure($reciter, $folder, $s, $a, $status);
        if ($path === null) {
            return $this->apiError('The recitation file is not available right now.', ['code' => 'deen_audio_unavailable'], $status === 404 ? 404 : 502);
        }
        // آخر استخدام (للتنضيف): مرة في اليوم بالكتير.
        if (time() - (int) @filemtime($path) > 86400) {
            @touch($path);
        }

        $res = new BinaryFileResponse($path, 200, [
            'Content-Type'           => 'audio/mpeg',
            'Cache-Control'          => $this->cacheControl(),
            'X-Content-Type-Options' => 'nosniff',
            'Accept-Ranges'          => 'bytes',
        ], false, null, false, false);
        $res->setEtag(md5($reciter . '|' . $s . '|' . $a . '|' . (int) @filesize($path) . '|' . $this->store->domainReviewRev(DeenDomains::AUDIO)));
        $res->isNotModified($request);

        return $res;
    }

    private function cacheControl(): string
    {
        return 'private, max-age=' . max(60, (int) config('deen.cache_ttl', 3600)) . ', stale-while-revalidate=86400';
    }
}
