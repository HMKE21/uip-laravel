<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenAudioCache;
use App\Services\Deen\DeenDomains;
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
        $domainsReady = array_filter([DeenDomains::AUDIO, DeenDomains::ADHKAR, DeenDomains::TOOLS, DeenDomains::HADITH, DeenDomains::KNOWLEDGE, DeenDomains::SEASONS, DeenDomains::LEARN, DeenDomains::QUIZ, DeenDomains::LIBRARY, DeenDomains::RECITATION], fn ($d) => $this->store->domainReady($d));
        if (!$this->store->ready() && !$domainsReady) {
            return $this->apiError('Deen content is not available yet.', ['code' => 'deen_not_ready'], 503);
        }
        $etag = md5($this->rev() . '|offline|6');
        // 304 قبل ما نعدّ الملفات.
        $probe = response('')->setEtag($etag);
        $probe->headers->set('Cache-Control', $this->cacheControl());
        if ($probe->isNotModified($request)) {
            return $probe;
        }

        $res = $this->apiSuccess(['version' => $this->rev(), 'packs' => $this->packs()]);
        $res->header('Cache-Control', $this->cacheControl());
        $res->setEtag($etag);

        return $res;
    }

    /** نسخة كل المحتوى (المصحف + كل المجالات) — بتتغيّر مع أي تغيير محتوى أو حالة مراجعة. */
    private function rev(): string
    {
        $parts = [$this->store->version() . '.' . $this->store->reviewRev()];
        foreach ([DeenDomains::AUDIO, DeenDomains::ADHKAR, DeenDomains::TOOLS, DeenDomains::HADITH, DeenDomains::KNOWLEDGE, DeenDomains::SEASONS, DeenDomains::LEARN, DeenDomains::QUIZ, DeenDomains::LIBRARY, DeenDomains::RECITATION] as $d) {
            $parts[] = $this->store->domainVersion($d) . '.' . $this->store->domainReviewRev($d);
        }

        return substr(md5(implode('|', $parts)), 0, 16);
    }

    /** @return list<array<string,mixed>> */
    private function packs(): array
    {
        $packs = [];
        $rev = $this->store->version() . '.' . $this->store->reviewRev();

        if ($this->store->ready() && $this->store->allServable(DeenQuranKeys::TEXT)) {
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

        $path = $this->store->ready() ? $this->store->file('quran/catalog.json') : null;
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

        return array_merge($packs, $this->adhkarPacks(), $this->toolsPacks(), $this->hadithPacks(), $this->knowledgePacks(), $this->guidePacks(), $this->quizPacks(), $this->libraryPacks(), $this->audioPacks(), $this->recitationPacks());
    }

    /** أذكار: ملف bundle واحد لكل مجموعة متاحة. @return list<array<string,mixed>> */
    private function adhkarPacks(): array
    {
        $out = [];
        foreach ((array) ($this->store->manifestOf(DeenDomains::ADHKAR)['sources'] ?? []) as $s) {
            $key = (string) ($s['key'] ?? '');
            $code = (string) ($s['code'] ?? substr($key, 7));
            if ($key === '' || !DeenDomains::validCode($code) || !$this->store->sourceServable($key)) {
                continue;
            }
            $bytes = $this->size("adhkar/{$code}/bundle.json");
            if ($bytes === null) {
                continue;
            }
            $out[] = [
                'id' => "adhkar:{$code}", 'type' => 'adhkar', 'code' => $code,
                'name_ar' => (string) ($s['name_ar'] ?? $code), 'name_en' => (string) ($s['name_en'] ?? $code),
                'version' => $this->domainRev(DeenDomains::ADHKAR, $key), 'bytes' => $bytes,
                'files' => [['path' => "adhkar/{$code}/bundle", 'bytes' => $bytes]], 'series' => null,
            ];
        }

        return $out;
    }

    /** أدوات: حزمة واحدة (السبحة + طرق المواقيت + المناسبات + كتالوج العبادات) بالمصادر المتاحة منها بس. @return list<array<string,mixed>> */
    private function toolsPacks(): array
    {
        $map = [
            DeenDomains::TOOLS_TASBIH => ['tools/tasbih.json', 'tools/tasbih'],
            DeenDomains::TOOLS_PRAYER => ['tools/prayer-methods.json', 'tools/prayer'],
            DeenDomains::TOOLS_OCCASIONS => ['tools/occasions.json', 'tools/occasions'],
            DeenDomains::TOOLS_WORSHIP => ['tools/worship.json', 'tools/worship'],
        ];
        if (!$this->store->domainReady(DeenDomains::TOOLS)) {
            return [];
        }
        $files = [];
        foreach ($map as $key => [$disk, $api]) {
            $bytes = $this->store->sourceServable($key) ? $this->size($disk) : null;
            if ($bytes !== null) {
                $files[] = ['path' => $api, 'bytes' => $bytes];
            }
        }
        if (!$files) {
            return [];
        }

        return [[
            'id' => 'tools', 'type' => 'tools', 'code' => null,
            'name_ar' => 'السبحة وطرق حساب المواقيت والمناسبات وكتالوج العبادات', 'name_en' => 'Tasbih, prayer-time methods, occasions and worship catalog',
            'version' => $this->domainRev(DeenDomains::TOOLS, 'tools'), 'bytes' => array_sum(array_column($files, 'bytes')),
            'files' => $files, 'series' => null,
        ]];
    }

    /**
     * حديث: حزمة لكل كتاب متاح. الفهرس ملف ثابت، والأحاديث ملف لكل كتاب (series من 1 لعدد الكتب) فالفرونت يحمّل كتاب كتاب (التحميل يتكمّل لو اتقطع).
     * بحث الأوفلاين بيتعمل على الجهاز من الأحاديث المحمّلة (مفيش فهرس بحث في الحزمة).
     * @return list<array<string,mixed>>
     */
    private function hadithPacks(): array
    {
        $out = [];
        foreach ((array) ($this->store->manifestOf(DeenDomains::HADITH)['sources'] ?? []) as $s) {
            $key = (string) ($s['key'] ?? '');
            $code = (string) ($s['code'] ?? substr($key, 7));
            $books = (int) ($s['books'] ?? 0);
            if ($key === '' || !DeenDomains::validCode($code) || $books < 1 || !$this->store->sourceServable($key)) {
                continue;
            }
            $idx = $this->size("hadith/{$code}/index.json");
            if ($idx === null) {
                continue;
            }
            $bytes = $idx;
            for ($i = 1; $i <= $books; $i++) {
                $bytes += $this->size("hadith/{$code}/book/{$i}.json") ?? 0;
            }
            $out[] = [
                'id' => "hadith:{$code}", 'type' => 'hadith', 'code' => $code,
                'name_ar' => (string) ($s['name_ar'] ?? $code), 'name_en' => (string) ($s['name_en'] ?? $code),
                'version' => $this->domainRev(DeenDomains::HADITH, $key), 'bytes' => $bytes,
                'files' => [['path' => "hadith/{$code}/index", 'bytes' => $idx]],
                'series' => ['template' => "hadith/{$code}/book/{n}", 'from' => 1, 'to' => $books],
            ];
        }

        return $out;
    }

    /** معرفة إسلامية: حزمة لكل قسم متاح (bundle واحد فيه القسم كله). @return list<array<string,mixed>> */
    private function knowledgePacks(): array
    {
        $out = [];
        foreach ((array) ($this->store->manifestOf(DeenDomains::KNOWLEDGE)['sources'] ?? []) as $s) {
            $key = (string) ($s['key'] ?? '');
            $code = (string) ($s['code'] ?? substr($key, 10));
            if ($key === '' || !DeenDomains::validCode($code) || !$this->store->sourceServable($key)) {
                continue;
            }
            $bytes = $this->size("knowledge/{$code}/bundle.json");
            if ($bytes === null) {
                continue;
            }
            $out[] = [
                'id' => "knowledge:{$code}", 'type' => 'knowledge', 'code' => $code,
                'name_ar' => (string) ($s['name_ar'] ?? $code), 'name_en' => (string) ($s['name_en'] ?? $code),
                'version' => $this->domainRev(DeenDomains::KNOWLEDGE, $key), 'bytes' => $bytes,
                'files' => [['path' => "knowledge/{$code}/bundle", 'bytes' => $bytes]], 'series' => null,
            ];
        }

        return $out;
    }

    /** أدلة المواسم والتعلم: حزمة لكل دليل متاح (bundle واحد فيه الدليل كله + بياناته المنظّمة). @return list<array<string,mixed>> */
    private function guidePacks(): array
    {
        $out = [];
        foreach (DeenDomains::GUIDES as $domain) {
            foreach ((array) ($this->store->manifestOf($domain)['sources'] ?? []) as $s) {
                $key = (string) ($s['key'] ?? '');
                $code = (string) ($s['code'] ?? substr($key, strlen($domain) + 1));
                if ($key === '' || !DeenDomains::validContentCode($code) || !$this->store->sourceServable($key)) {
                    continue;
                }
                $bytes = $this->size("{$domain}/{$code}/bundle.json");
                if ($bytes === null) {
                    continue;
                }
                $out[] = [
                    'id' => "{$domain}:{$code}", 'type' => $domain, 'code' => $code,
                    'name_ar' => (string) ($s['name_ar'] ?? $code), 'name_en' => (string) ($s['name_en'] ?? $code),
                    'version' => $this->domainRev($domain, $key), 'bytes' => $bytes,
                    'files' => [['path' => "{$domain}/{$code}/bundle", 'bytes' => $bytes]], 'series' => null,
                ];
            }
        }

        return $out;
    }

    /** اختبارات: حزمة لكل مجموعة أسئلة متاحة (الأسئلة بإجاباتها وتعليلها، فالتصحيح بيشتغل أوفلاين). @return list<array<string,mixed>> */
    private function quizPacks(): array
    {
        $out = [];
        foreach ((array) ($this->store->manifestOf(DeenDomains::QUIZ)['sources'] ?? []) as $s) {
            $key = (string) ($s['key'] ?? '');
            $code = (string) ($s['code'] ?? substr($key, 5));
            if ($key === '' || !DeenDomains::validContentCode($code) || !$this->store->sourceServable($key)) {
                continue;
            }
            $bytes = $this->size("quiz/{$code}/questions.json");
            if ($bytes === null) {
                continue;
            }
            $out[] = [
                'id' => "quiz:{$code}", 'type' => 'quiz', 'code' => $code,
                'name_ar' => (string) ($s['name_ar'] ?? $code), 'name_en' => (string) ($s['name_en'] ?? $code),
                'version' => $this->domainRev(DeenDomains::QUIZ, $key), 'bytes' => $bytes,
                'files' => [['path' => "quiz/{$code}", 'bytes' => $bytes]], 'series' => null,
            ];
        }

        return $out;
    }

    /**
     * المكتبة: حزمة لكل كتاب نصي متاح (الكتاب كله في ملف واحد). الصوتيات والإذاعات روابط خارجية فمفيهاش أوفلاين.
     * الرف لازم يكون معتمد (library-books)، والكتاب بيتقرا من كتالوج الرف.
     * @return list<array<string,mixed>>
     */
    private function libraryPacks(): array
    {
        $key = DeenDomains::libraryKey('books');
        if (!$this->store->domainReady(DeenDomains::LIBRARY) || !$this->store->sourceServable($key)) {
            return [];
        }
        $p = $this->store->file('library/books/catalog.json');
        $cj = $p ? json_decode((string) file_get_contents($p), true) : null;
        $out = [];
        foreach ((array) ($cj['data']['items'] ?? []) as $b) {
            $id = (string) ($b['id'] ?? '');
            if (($b['kind'] ?? '') !== 'text' || !DeenDomains::validCode($id)) {
                continue;
            }
            $bytes = $this->size("library/books/{$id}/bundle.json");
            if ($bytes === null) {
                continue;
            }
            $out[] = [
                'id' => "library-book:{$id}", 'type' => 'library-book', 'code' => $id,
                'name_ar' => (string) ($b['title_ar'] ?? $id), 'name_en' => (string) (($b['title_en'] ?? '') !== '' ? $b['title_en'] : ($b['title_ar'] ?? $id)),
                'version' => $this->domainRev(DeenDomains::LIBRARY, $key), 'bytes' => $bytes,
                'files' => [['path' => "library/books/{$id}/bundle", 'bytes' => $bytes]], 'series' => null,
            ];
        }

        return $out;
    }

    /**
     * صوتيات: مدخل لكل قارئ متاح. الملفات صوت آية-آية (كبيرة)، فالحزمة مفيهاش files ثابتة: الفرونت بيحمّل سورة سورة
     * (للسور اللي المستخدم يختارها) من audio.template بعد استبدال {s} و{a}. bytes = null لأن الحجم بيتحدد وقت التحميل.
     * @return list<array<string,mixed>>
     */
    private function audioPacks(): array
    {
        if (!config('deen_audio.enabled')) {
            return [];
        }
        $out = [];
        foreach ((array) ($this->store->manifestOf(DeenDomains::AUDIO)['sources'] ?? []) as $s) {
            $key = (string) ($s['key'] ?? '');
            $meta = (array) ($s['meta'] ?? []);
            $id = (string) ($meta['id'] ?? '');
            if ($key === '' || !DeenDomains::validCode($id) || !$this->store->sourceServable($key)) {
                continue;
            }
            $out[] = [
                'id' => "audio:{$id}", 'type' => 'audio', 'code' => $id,
                'name_ar' => (string) ($s['name_ar'] ?? $id), 'name_en' => (string) ($s['name_en'] ?? $id),
                'style' => $meta['style'] ?? null, 'bitrate' => (int) ($meta['bitrate'] ?? 0),
                'version' => $this->domainRev(DeenDomains::AUDIO, $key), 'bytes' => null, 'files' => [],
                'series' => ['template' => "audio/{$id}/{s}/{a}", 'per_surah' => true, 'counts' => DeenAudioCache::AYAH_COUNTS],
            ];
        }

        return $out;
    }

    /**
     * بند 13: موديلات التعرف على التلاوة (بتشتغل على الجهاز): حزمة لكل موديل متاح. الملفات كبيرة (ONNX)، فكل ملف له مسار وحجم وبصمة sha256
     * والفرونت بيحمّلهم واحد واحد (بـ Range لو اتقطع) ويتحقق من البصمة بعد التحميل قبل ما يشغّل الموديل. الترخيص والإسناد جوّه الحزمة عشان صفحة "عن" تعرضهم أوفلاين.
     * @return list<array<string,mixed>>
     */
    private function recitationPacks(): array
    {
        if (!config('deen_recitation.enabled')) {
            return [];
        }
        $out = [];
        foreach ((array) ($this->store->manifestOf(DeenDomains::RECITATION)['sources'] ?? []) as $s) {
            $key = (string) ($s['key'] ?? '');
            $code = (string) ($s['code'] ?? substr($key, 11));
            $meta = (array) ($s['meta'] ?? []);
            if ($key === '' || !DeenDomains::validCode($code) || !$this->store->sourceServable($key) || empty($meta['files'])) {
                continue;
            }
            $files = [];
            foreach ((array) $meta['files'] as $f) {
                $files[] = ['path' => "recitation/{$code}/files/{$f['name']}", 'bytes' => (int) $f['bytes'], 'sha256' => (string) $f['sha256']];
            }
            if (!$files) {
                continue;
            }
            $out[] = [
                'id' => "recitation:{$code}", 'type' => 'recitation', 'code' => $code,
                'name_ar' => (string) ($s['name_ar'] ?? $code), 'name_en' => (string) ($s['name_en'] ?? $code),
                'version' => substr((string) ($s['sha256'] ?? ''), 0, 12), 'bytes' => array_sum(array_column($files, 'bytes')),
                'files' => $files, 'series' => null,
                'runtime' => (array) ($meta['runtime'] ?? []),
                'license' => (string) ($s['license'] ?? ''), 'license_url' => (string) ($s['license_url'] ?? ''),
                'attribution' => (string) ($s['attribution'] ?? ''), 'source_url' => (string) ($s['source_url'] ?? ''),
                'on_device' => true,
            ];
        }

        return $out;
    }

    /** نسخة حزمة في مجال: بتتغيّر لما محتوى المجال أو حالته تتغيّر. */
    private function domainRev(string $domain, string $salt): string
    {
        return substr(md5($this->store->domainVersion($domain) . '|' . $this->store->domainReviewRev($domain) . '|' . $salt), 0, 12);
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
