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

    /** يمسح النسخة المحفوظة في الـ instance (بعد ما manifest.json يتغيّر). */
    public function forget(): void
    {
        $this->manifest = null;
        $this->manifestLoaded = false;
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
        return (string) ($this->manifest()['review_rev'] ?? '0');
    }

    /** حالة مصدر في manifest (draft | in_review | approved | suspended). الحالات القديمة من F2 (pending_review) بتتحوّل لـ draft. */
    public function sourceStatus(string $key): ?string
    {
        foreach ((array) ($this->manifest()['sources'] ?? []) as $s) {
            if (($s['key'] ?? null) === $key) {
                return DeenReview::normalize($s['status'] ?? null);
            }
        }

        return null;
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
     * ينسخ حالات المراجعة من الداتا بيز في manifest.json (كتابة ذرية + قفل ملف). بيرجّع true لو الملف اتغيّر.
     *
     * @param array<string,string> $statuses [source_key => status]
     */
    public function writeStatuses(array $statuses): bool
    {
        $path = $this->file('quran/manifest.json');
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
            $this->forget();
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
