<?php

namespace App\Support;

/**
 * بصمة سلامة بيانات شهادة التخرج + ثيمات ألوان الشهادة.
 *
 * البصمة = HMAC-SHA256 (بمفتاح التطبيق السري) على البيانات الحساسة المطبوعة: رقم الشهادة، كود الطالب،
 * الرقم القومي، الاسم، تاريخ التخرج، المعدل، الدرجة العلمية. بتتطبع على الشهادة وبتتحط في رابط الـ QR،
 * وصفحة التحقق العامة بتحسبها من قاعدة البيانات وتقارنها بالمطبوعة. أي تعديل في الاسم أو المعدل أو التاريخ
 * على ورقة مطبوعة مش هيتعمله بصمة صحيحة لأن المزوّر مش معاه المفتاح السري.
 */
class CertificateIntegrity
{
    /** ثيمات اللون المسموحة للجامعة (مفتاح => لون الحبر الأساسي). مفيش ألوان حرة عشان التباين والطباعة. */
    public const THEMES = [
        'emerald'  => '#0d4036',
        'navy'     => '#12305a',
        'burgundy' => '#6b1d2a',
        'plum'     => '#3d2a6b',
        'graphite' => '#1f2933',
    ];

    public const DEFAULT_THEME = 'emerald';

    public static function themeOrDefault(?string $key): string
    {
        $key = strtolower(trim((string) $key));
        return array_key_exists($key, self::THEMES) ? $key : self::DEFAULT_THEME;
    }

    /**
     * @param array<string,mixed> $f certificate_number, student_number, national_id, name, graduation_date,
     *                               final_gpa, degree_title_en, degree_title_ar
     * @return string مثال: 3F9A-C21D-7B04-E8A6
     */
    public static function code(array $f): string
    {
        $norm = static fn ($v): string => trim((string) preg_replace('/\s+/u', ' ', (string) $v));

        $gpa = $f['final_gpa'] ?? null;
        $gpa = ($gpa === null || $gpa === '') ? '' : number_format((float) $gpa, 2, '.', '');

        $canonical = implode('|', [
            $norm($f['certificate_number'] ?? ''),
            $norm($f['student_number'] ?? ''),
            $norm($f['national_id'] ?? ''),
            mb_strtolower($norm($f['name'] ?? '')),
            substr($norm($f['graduation_date'] ?? ''), 0, 10),
            $gpa,
            mb_strtolower($norm($f['degree_title_en'] ?? '')),
            $norm($f['degree_title_ar'] ?? ''),
        ]);

        $mac = strtoupper(substr(hash_hmac('sha256', $canonical, self::key()), 0, 16));

        return implode('-', str_split($mac, 4));
    }

    /** مقارنة آمنة ضد timing attacks؛ بتتجاهل الشرطات وحالة الحروف. */
    public static function matches(string $expected, string $given): bool
    {
        $clean = static fn (string $v): string => strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $v));
        $a = $clean($expected);
        $b = $clean($given);

        return $a !== '' && $b !== '' && hash_equals($a, $b);
    }

    private static function key(): string
    {
        $key = (string) config('app.key');

        return $key !== '' ? $key : 'uip-certificate-integrity';
    }
}
