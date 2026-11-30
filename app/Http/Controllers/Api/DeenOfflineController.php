<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenQuranKeys;
use App\Services\Deen\DeenStore;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * قسم الدين — F5: قائمة حزم الأوفلاين. GET /api/v1/deen/offline/manifest
 * الفرونت بيحمّل الحزمة اللي المستخدم يختارها (ملف ملف من نفس endpoints القراءة الموجودة) ويخزّنها على الجهاز،
 * وبيقارن version كل حزمة بالمحفوظة عشان يعرف لو فيه تحديث/إيقاف. مفيش داتا بيز ومفيش بيانات مستخدم: كله من ملفات المحتوى.
 * بيعرض بس المصادر المتاحة (المعتمدة لو require_approval شغّال، ومش الموقوفة) — نفس قاعدة التقديم.
 * المسارات نسبية لـ /api/v1/deen/ ، و {n} = رقم السورة 1..114.
 */
class DeenOfflineController extends Controller
{
    private const SURAHS = 114;

    public function __construct(private DeenStore $store)
    {
    }

    public function manifest(Request $request): Response
    {
        if (!$this->store->ready()) {
            return $this->apiError('Quran content is not available yet.', ['code' => 'deen_not_ready'], 503);
        }
        $etag = md5($this->store->version() . '|' . $this->store->reviewRev() . '|offline');
        // 304 قبل ما نعدّ الملفات.
        $probe = response('')->setEtag($etag);
        $probe->headers->set('Cache-Control', $this->cacheControl());
        if ($probe->isNotModified($request)) {
            return $probe;
        }

        $res = $this->apiSuccess(['version' => $this->store->version(), 'packs' => $this->packs()]);
        $res->header('Cache-Control', $this->cacheControl());
        $res->setEtag($etag);

        return $res;
    }

    /** @return list<array<string,mixed>> */
    private function packs(): array
    {
        $packs = [];
        $rev = $this->store->version() . '.' . $this->store->reviewRev();

        if ($this->store->allServable(DeenQuranKeys::TEXT)) {
            $files = [];
            foreach (['quran/bundle.json' => 'quran/bundle', 'quran/index.json' => 'quran/index'] as $disk => $api) {
                $bytes = $this->size($disk);
                if ($bytes !== null) {
                    $files[] = ['path' => $api, 'bytes' => $bytes];
                }
            }
            if (count($files) === 2) {
                $packs[] = [
                    'id' => 'quran-text', 'type' => 'text', 'code' => null,
                    'name_ar' => 'نص المصحف (رواية حفص، الرسم العثماني)', 'name_en' => 'Quran text (Hafs, Uthmani)',
                    'version' => $rev, 'bytes' => array_sum(array_column($files, 'bytes')), 'files' => $files, 'series' => null,
                ];
            }
        }

        $path = $this->store->file('quran/catalog.json');
        $j = $path ? json_decode((string) file_get_contents($path), true) : null;
        foreach ((array) ($j['data']['items'] ?? []) as $it) {
            $type = (string) ($it['type'] ?? '');
            $code = (string) ($it['code'] ?? '');
            if (!in_array($type, ['translation', 'tafsir'], true) || !preg_match('/^[A-Za-z0-9._-]{2,40}$/', $code)) {
                continue;
            }
            $key = $type === 'tafsir' ? DeenQuranKeys::tafsir($code) : DeenQuranKeys::translation($code);
            if (!$this->store->sourceServable($key)) {
                continue;
            }
            $disk = $type === 'tafsir' ? "quran/tafsir/{$code}" : "quran/tr/{$code}";
            $bytes = 0;
            for ($n = 1; $n <= self::SURAHS; $n++) {
                $bytes += $this->size("{$disk}/{$n}.json") ?? 0;
            }
            if ($bytes === 0) {
                continue;
            }
            $packs[] = [
                'id' => "{$type}:{$code}", 'type' => $type, 'code' => $code,
                'name_ar' => (string) ($it['name_ar'] ?? $code), 'name_en' => (string) ($it['name_en'] ?? $code), 'lang' => $it['lang'] ?? null,
                'version' => $rev, 'bytes' => $bytes, 'files' => [],
                'series' => ['template' => "quran/{$type}/{$code}/{n}", 'from' => 1, 'to' => self::SURAHS],
            ];
        }

        return $packs;
    }

    private function size(string $relative): ?int
    {
        $p = $this->store->file($relative);
        $s = $p ? @filesize($p) : false;

        return $s === false || $s === null ? null : (int) $s;
    }

    private function cacheControl(): string
    {
        return 'private, max-age=' . max(60, (int) config('deen.cache_ttl', 3600));
    }
}
