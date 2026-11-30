<?php

namespace App\Services\Deen;

/** مفاتيح مصادر المصحف في manifest.json ومن إيه بيتكوّن كل نوع محتوى. مكان واحد بدل ما تتكرر الأسماء في الكنترولر والخدمات. */
final class DeenQuranKeys
{
    public const TEXT_KEY = 'quran-text-uthmani';
    public const META_KEY = 'quran-metadata';

    /** النص والفهرس/الصفحات/البحث كلها مبنية من مصدرين: النص + بيانات الفهرسة، فالاتنين لازم يكونوا متاحين مع بعض. */
    public const TEXT = [self::TEXT_KEY, self::META_KEY];

    public static function translation(string $code): string
    {
        return "quran-translation-{$code}";
    }

    public static function tafsir(string $slug): string
    {
        return "quran-tafsir-{$slug}";
    }

    /** @return array{type:string,code:?string}|null */
    public static function describe(string $key): ?array
    {
        if ($key === self::TEXT_KEY) {
            return ['type' => 'text', 'code' => null];
        }
        if ($key === self::META_KEY) {
            return ['type' => 'metadata', 'code' => null];
        }
        if (preg_match('/^quran-translation-([A-Za-z0-9._-]{2,40})$/', $key, $m)) {
            return ['type' => 'translation', 'code' => $m[1]];
        }
        if (preg_match('/^quran-tafsir-([A-Za-z0-9._-]{2,40})$/', $key, $m)) {
            return ['type' => 'tafsir', 'code' => $m[1]];
        }

        return null;
    }
}
