<?php

namespace App\Services\Deen;

/**
 * قارئ ملفات محتوى قسم الدين (storage/app/deen). مفيش داتا بيز ولا Cache store في قراءة المحتوى: ملفات بس.
 * manifest.json بيتقرا مرة واحدة في الطلب ويتحفظ في الـ instance.
 * حالة المراجعة الأصلية في الداتا بيز (DeenReviewService)، وبتتنسخ هنا في manifest.json عشان التقديم يفضل من غير استعلام.
 */
class DeenStore
{
    private ?array $manifest = null;
    private bool $manifestLoaded = false;
    /** @var array<string,?array> مانيفست كل مجال (audio/adhkar/tools) — بيتقرا مرة واحدة في الطلب. */
    private array $domainManifests = [];

    public function root(): string
    {
        return rtrim((string) config('deen.path'), '/\\');
    }

    /** مسار آمن داخل المجلد الجذر؛ null لو فيه محاولة خروج منه أو الملف مش موجود. */
    public function file(string $relative): ?string
    {
        if ($relative === '' || str_contains($relative, '..') || str_contains($relative, "\0") || str_contains($relative, '\\')) {
            return null;
        }
        $path = $this->root() . '/' . ltrim($relative, '/');

        return is_file($path) ? $path : null;
    }

    public function manifest(): ?array
    {
        if (!$this->manifestLoaded) {
            $this->manifestLoaded = true;
            $p = $this->file('quran/manifest.json');
            if ($p) {
                $d = json_decode((string) file_get_contents($p), true);
                $this->manifest = is_array($d) ? $d : null;
            }
        }

        return $this->manifest;
    }

    /** مانيفست مجال معيّن (quran = نفس manifest()). null لو المجال لسه مستوردش حاجة. */
    public function manifestOf(string $domain): ?array
    {
        if ($domain === DeenDomains::QURAN) {
            return $this->manifest();
        }
        if (!in_array($domain, DeenDomains::ALL, true)) {
            return null;
        }
        if (!array_key_exists($domain, $this->domainManifests)) {
            $p = $this->file(DeenDomains::manifestPath($domain));
            $d = $p ? json_decode((string) file_get_contents($p), true) : null;
            $this->domainManifests[$domain] = is_array($d) ? $d : null;
        }

        return $this->domainManifests[$domain];
    }

    /** المجال عنده مانيفست وفيه مصادر. */
    public function domainReady(string $domain): bool
    {
        return (array) ($this->manifestOf($domain)['sources'] ?? []) !== [];
    }

    /** نسخة محتوى مجال (للـ ETag). */
    public function domainVersion(string $domain): string
    {
        return (string) ($this->manifestOf($domain)['version'] ?? '0');
    }

    /** بند 3: لاحقة بتتغيّر مع تعديل إعدادات القسم (اشتراط الاعتماد مثلًا) عشان الـ ETag مايرجعش 304 على حالة قديمة. فاضية لو مفيش تعديلات. */
    private static function settingsSuffix(): string
    {
        $r = DeenSettings::rev();

        return $r === '0' ? '' : '.s' . $r;
    }

    /** بيتغيّر مع أي تغيير حالة في مجال. */
    public function domainReviewRev(string $domain): string
    {
        return (string) ($this->manifestOf($domain)['review_rev'] ?? '0') . self::settingsSuffix();
    }

    /** مصدر واحد من مانيفست مجاله (الحقول كلها زي ما اتكتبت وقت الاستيراد). @return array<string,mixed>|null */
    public function sourceEntry(string $key): ?array
    {
        $domain = DeenDomains::ofKey($key) ?? DeenDomains::QURAN;
        foreach ((array) ($this->manifestOf($domain)['sources'] ?? []) as $s) {
            if (($s['key'] ?? null) === $key) {
                return $s;
            }
        }

        return null;
    }

    /** يمسح النسخة المحفوظة في الـ instance (بعد ما أي manifest.json يتغيّر). */
    public function forget(): void
    {
        $this->manifest = null;
        $this->manifestLoaded = false;
        $this->domainManifests = [];
    }

    public function ready(): bool
    {
        return $this->manifest() !== null && $this->file('quran/index.json') !== null;
    }

    public function version(): string
    {
        return (string) ($this->manifest()['version'] ?? '0');
    }

    /** بيتغيّر مع أي تغيير في حالة أي مصدر → بيدخل في ETag عشان الكاش عند العميل يتجدّد بعد الاعتماد/الإيقاف. */
    public function reviewRev(): string
    {
        return (string) ($this->manifest()['review_rev'] ?? '0') . self::settingsSuffix();
    }

    /** حالة مصدر في manifest (draft | in_review | approved | suspended). الحالات القديمة من F2 (pending_review) بتتحوّل لـ draft. */
    public function sourceStatus(string $key): ?string
    {
        $s = $this->sourceEntry($key);

        return $s === null ? null : DeenReview::normalize($s['status'] ?? null);
    }

    /** المصدر متاح للتقديم؟ (الموقوف دايمًا لأ؛ ولو require_approval شغّال لازم يكون approved). */
    public function sourceServable(string $key): bool
    {
        $st = $this->sourceStatus($key);
        if ($st === null || $st === DeenReview::SUSPENDED) {
            return false;
        }

        return !config('deen.require_approval') || $st === DeenReview::APPROVED;
    }

    /** كل المصادر دي لازم تكون متاحة (مثلًا النص + الفهرس). */
    public function allServable(array $keys): bool
    {
        foreach ($keys as $k) {
            if (!$this->sourceServable((string) $k)) {
                return false;
            }
        }

        return true;
    }

    /**
     * ينسخ حالات المراجعة من الداتا بيز في manifest.json بتاع كل مجال (كتابة ذرية + قفل ملف). بيرجّع true لو أي ملف اتغيّر.
     *
     * @param array<string,string> $statuses [source_key => status]
     */
    public function writeStatuses(array $statuses): bool
    {
        $any = false;
        foreach (DeenDomains::ALL as $domain) {
            if ($this->writeDomainStatuses($domain, $statuses)) {
                $any = true;
            }
        }
        $this->forget();

        return $any;
    }

    /** @param array<string,string> $statuses */
    private function writeDomainStatuses(string $domain, array $statuses): bool
    {
        $path = $this->file(DeenDomains::manifestPath($domain));
        if (!$path) {
            return false;
        }
        $lock = @fopen($path . '.lock', 'c');
        if ($lock) {
            @flock($lock, LOCK_EX);
        }
        try {
            $m = json_decode((string) file_get_contents($path), true);
            if (!is_array($m)) {
                return false;
            }
            $changed = false;
            foreach ((array) ($m['sources'] ?? []) as $i => $s) {
                $k = (string) ($s['key'] ?? '');
                if ($k !== '' && isset($statuses[$k]) && ($s['status'] ?? null) !== $statuses[$k]) {
                    $m['sources'][$i]['status'] = $statuses[$k];
                    $changed = true;
                }
            }
            if ($changed) {
                $m['review_rev'] = (string) ((int) (microtime(true) * 1000));
                $tmp = $path . '.tmp';
                file_put_contents($tmp, json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
                rename($tmp, $path);
            }

            return $changed;
        } finally {
            if ($lock) {
                @flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /** تطبيع عربي للبحث: يشيل التشكيل والتطويل ويوحّد الألف والياء والهاء. */
    public static function normalizeArabic(string $s): string
    {
        $s = preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}\x{08D3}-\x{08FF}\x{0640}\x{200C}\x{200D}]/u', '', $s) ?? $s;
        $s = strtr($s, [
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ئ' => 'ي', 'ؤ' => 'و', 'ة' => 'ه', 'ی' => 'ي', 'ک' => 'ك',
        ]);
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;

        return trim($s);
    }
}
