<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenAudioCache;
use App\Services\Deen\DeenDomains;
use App\Services\Deen\DeenStore;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * قسم الدين — بند 2: التلاوات الصوتية.
 *   GET /api/v1/deen/audio/catalog              القرّاء المتاحين (المعتمدين لو require_approval) + السرعات وخيارات التكرار
 *   GET /api/v1/deen/audio/{reciter}/{s}/timeline  مدة كل آية في السورة (تقدير من حجم الملف ÷ معدل البت) لشريط التقديم
 *   GET /api/v1/deen/audio/{reciter}/{s}/surah     رابط السورة كملف واحد متصل (موقّع) + بداية ومدة كل آية؛ لو لسه بتتجهّز: ready=false
 *   GET /api/v1/deen/audio-stream/{reciter}/{s}    السورة كلها كملف mp3 واحد (Range) — بالرابط الموقّع، من غير توكن (عنصر الصوت ما بيبعتش هيدر)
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

    /** مدة كل آية في السورة بالثواني — بتتقدّر من حجم الملف (mp3 ثابت المعدل) فمفيش تحميل للصوت. الفرونت بيصحّحها بالمدة الفعلية لما الآية تشتغل. */
    public function timeline(Request $request, string $reciter, int $s): Response
    {
        if (!config('deen_audio.enabled')) {
            return $this->apiError('Recitations are not available.', ['code' => 'deen_audio_disabled'], 404);
        }
        $key = DeenDomains::validCode($reciter) ? DeenDomains::audioKey($reciter) : '';
        if ($key === '' || !$this->store->sourceServable($key)) {
            return $this->apiError('This recitation is not available.', ['code' => 'deen_source_unavailable'], 404);
        }
        $max = DeenAudioCache::ayahCount($s);
        if ($max === null) {
            return $this->apiError('Surah not found.', null, 404);
        }
        $folder = (string) ($this->store->sourceEntry($key)['folder'] ?? '');
        $bitrate = 0;
        foreach ((array) config('deen_audio.reciters', []) as $r) {
            if (($r['id'] ?? '') === $reciter) {
                $bitrate = (int) ($r['bitrate'] ?? 0);
                break;
            }
        }
        if ($bitrate <= 0) {
            $bitrate = (int) (((array) ($this->store->sourceEntry($key)['meta'] ?? []))['bitrate'] ?? 0);
        }
        if ($bitrate <= 0) {
            return $this->apiError('The timeline is not available for this reciter.', ['code' => 'deen_audio_unavailable'], 404);
        }
        $sizes = $this->cache->sizes($reciter, $folder, $s);
        $durations = [];
        $complete = true;
        for ($a = 1; $a <= $max; $a++) {
            $b = $sizes[$a] ?? null;
            if ($b === null) {
                $durations[] = null;
                $complete = false;
            } else {
                $durations[] = round(($b * 8) / ($bitrate * 1000), 2);
            }
        }
        $res = $this->apiSuccess(['reciter' => $reciter, 's' => $s, 'bitrate' => $bitrate, 'durations' => $durations, 'complete' => $complete]);
        $res->header('Cache-Control', $complete ? $this->cacheControl() : 'private, max-age=20');

        return $res;
    }

    private function surahSignature(string $reciter, int $s, int $exp, int $total): string
    {
        return hash_hmac('sha256', $reciter . '|' . $s . '|' . $exp . '|' . $total, (string) config('app.key'));
    }

    /** يجهّز السورة كملف واحد: لو كل الآيات متخزّنة يرجّع رابط موقّع وتوقيتات الآيات، وإلا يبدأ تنزيل الناقص بعد الرد ويرجّع ready=false. */
    public function surah(Request $request, string $reciter, int $s): Response
    {
        if (!config('deen_audio.enabled')) {
            return $this->apiError('Recitations are not available.', ['code' => 'deen_audio_disabled'], 404);
        }
        $key = DeenDomains::validCode($reciter) ? DeenDomains::audioKey($reciter) : '';
        if ($key === '' || !$this->store->sourceServable($key)) {
            return $this->apiError('This recitation is not available.', ['code' => 'deen_source_unavailable'], 404);
        }
        if (DeenAudioCache::ayahCount($s) === null) {
            return $this->apiError('Surah not found.', null, 404);
        }
        $layout = $this->cache->surahLayout($reciter, $s);
        if ($layout === null) {
            $folder = (string) ($this->store->sourceEntry($key)['folder'] ?? '');
            $cache = $this->cache;
            app()->terminating(function () use ($cache, $reciter, $folder, $s) {
                $cache->warmSurah($reciter, $folder, $s);
            });
            $res = $this->apiSuccess(['ready' => false, 'retry_after' => 4]);
            $res->header('Cache-Control', 'no-store');

            return $res;
        }
        $exp = time() + 24 * 3600;
        $sig = $this->surahSignature($reciter, $s, $exp, $layout['total']);
        $res = $this->apiSuccess([
            'ready'     => true,
            'url'       => '/api/v1/deen/audio-stream/' . $reciter . '/' . $s . '?exp=' . $exp . '&sig=' . $sig,
            'exp'       => $exp,
            'starts'    => $layout['starts'],
            'durations' => $layout['durations'],
            'seconds'   => $layout['seconds'],
        ]);
        $res->header('Cache-Control', 'private, max-age=60');

        return $res;
    }

    /** السورة كلها كملف mp3 واحد (بيدعم Range) من ملفات الآيات المتخزّنة. الوصول بالتوقيع (HMAC + انتهاء) لأن عنصر الصوت ما بيبعتش توكن. */
    public function stream(Request $request, string $reciter, int $s): Response
    {
        if (!config('deen_audio.enabled')) {
            return $this->apiError('Recitations are not available.', ['code' => 'deen_audio_disabled'], 404);
        }
        $exp = (int) $request->query('exp');
        $sig = (string) $request->query('sig');
        $key = DeenDomains::validCode($reciter) ? DeenDomains::audioKey($reciter) : '';
        if ($key === '' || $exp < time() || !$this->store->sourceServable($key)) {
            return $this->apiError('Link expired.', ['code' => 'deen_audio_link_expired'], 403);
        }
        $layout = $this->cache->surahLayout($reciter, $s);
        if ($layout === null) {
            return $this->apiError('The surah is not ready yet.', ['code' => 'deen_audio_unavailable'], 404);
        }
        $total = (int) $layout['total'];
        if (!hash_equals($this->surahSignature($reciter, $s, $exp, $total), $sig)) {
            return $this->apiError('Invalid link.', ['code' => 'deen_audio_link_invalid'], 403);
        }

        $from = 0;
        $to = $total - 1;
        $status = 200;
        $range = trim((string) $request->header('Range', ''));
        if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', $range, $m) && ($m[1] !== '' || $m[2] !== '')) {
            if ($m[1] === '') {
                $from = max(0, $total - (int) $m[2]);
            } else {
                $from = (int) $m[1];
                if ($m[2] !== '') {
                    $to = min($to, (int) $m[2]);
                }
            }
            if ($from > $to || $from >= $total) {
                return new Response('', 416, ['Content-Range' => 'bytes */' . $total]);
            }
            $status = 206;
        }
        $length = $to - $from + 1;
        $headers = [
            'Content-Type'           => 'audio/mpeg',
            'Content-Length'         => (string) $length,
            'Accept-Ranges'          => 'bytes',
            'Cache-Control'          => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition'    => 'inline',
        ];
        if ($status === 206) {
            $headers['Content-Range'] = 'bytes ' . $from . '-' . $to . '/' . $total;
        }
        $segments = $layout['segments'];

        return new StreamedResponse(function () use ($segments, $from, $to) {
            while (ob_get_level() > 0) {
                @ob_end_clean();
            }
            foreach ($segments as [$path, $st, $len, $off]) {
                $segEnd = $off + $len - 1;
                if ($segEnd < $from) {
                    continue;
                }
                if ($off > $to) {
                    break;
                }
                $a = max($from, $off);
                $b = min($to, $segEnd);
                $fh = @fopen($path, 'rb');
                if (!$fh) {
                    return;
                }
                fseek($fh, $st + ($a - $off));
                $left = $b - $a + 1;
                while ($left > 0 && !feof($fh)) {
                    $chunk = fread($fh, min(65536, $left));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                    $left -= strlen($chunk);
                    flush();
                    if (connection_aborted()) {
                        fclose($fh);

                        return;
                    }
                }
                fclose($fh);
            }
        }, $status, $headers);
    }

    private function cacheControl(): string
    {
        return 'private, max-age=' . max(60, (int) config('deen.cache_ttl', 3600)) . ', stale-while-revalidate=86400';
    }
}
