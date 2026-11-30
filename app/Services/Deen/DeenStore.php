<?php

namespace App\Services\Deen;

/**
 * قارئ ملفات محتوى قسم الدين (storage/app/deen). مفيش داتا بيز ولا Cache store: ملفات بس.
 * manifest.json بيتقرا مرة واحدة في الطلب ويتحفظ في الـ instance.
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

    public function ready(): bool
    {
        return $this->manifest() !== null && $this->file('quran/index.json') !== null;
    }

    public function version(): string
    {
        return (string) ($this->manifest()['version'] ?? '0');
    }

    /** حالة مصدر في manifest (approved | pending_review | suspended | ...). */
    public function sourceStatus(string $key): ?string
    {
        foreach ((array) ($this->manifest()['sources'] ?? []) as $s) {
            if (($s['key'] ?? null) === $key) {
                return (string) ($s['status'] ?? 'pending_review');
            }
        }
        return null;
    }

    /** المصدر متاح للتقديم؟ (لو require_approval شغّال لازم يكون approved). */
    public function sourceServable(string $key): bool
    {
        $st = $this->sourceStatus($key);
        if ($st === null || $st === 'suspended') {
            return false;
        }
        return !config('deen.require_approval') || $st === 'approved';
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
