<?php

namespace App\Services;

/**
 * رابط مشاركة موقّع لملف تصدير مبعوت بالإيميل.
 *
 * ليه؟ الإيميل ممكن يوصل لحد مالوش حساب على المنصة (أو مش مسجّل دخول دلوقتي)، فلينك "صفحة التصدير" اللي بيطلب تسجيل دخول
 * ملوش لازمة. الرابط ده بيفتح صفحة عامة في الفرونت تعرض الملف وتنزّله من غير حساب — بس بتوكن:
 *   - موقّع بـ HMAC على APP_KEY (مينفعش يتخمّن أو يتعدّل)،
 *   - له تاريخ انتهاء (EXPORT_LINK_TTL_DAYS، الافتراضي 7 أيام)،
 *   - مربوط برقم صف data_exports: لو التصدير اتمسح من صفحة التصدير الرابط بيموت فورًا.
 * مفيش جدول جديد ولا migration. الرابط نفسه على دومين الفرونت (/shared/export/<token>) — مفيهوش أي أثر للباك إند أو السيرفر.
 */
final class DataExportShareLink
{
    public const DEFAULT_TTL_DAYS = 7;

    public static function ttlDays(): int
    {
        $d = (int) env('EXPORT_LINK_TTL_DAYS', self::DEFAULT_TTL_DAYS);

        return max(1, min(90, $d));
    }

    public static function make(int $exportId, ?int $ttlDays = null): string
    {
        $exp = time() + 86400 * ($ttlDays ?? self::ttlDays());
        $payload = self::b64($exportId . '.' . $exp);

        return $payload . '.' . self::sign($payload);
    }

    /** @return array{id:int,exp:int}|null null لو التوكن متعدّل أو منتهي أو شكله غلط */
    public static function verify(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }
        if (!hash_equals(self::sign($parts[0]), $parts[1])) {
            return null;
        }
        $raw = base64_decode(strtr($parts[0], '-_', '+/'), true);
        if ($raw === false || !preg_match('/^(\d{1,12})\.(\d{9,12})$/', $raw, $m)) {
            return null;
        }
        if ((int) $m[2] < time()) {
            return null;
        }

        return ['id' => (int) $m[1], 'exp' => (int) $m[2]];
    }

    /** رابط الفرونت العام. $download = true بيفتح الصفحة وهي بتبدأ التحميل تلقائيًا. */
    public static function url(int $exportId, bool $download = false): string
    {
        $base = rtrim((string) (config('app.frontend_url') ?: config('app.url', 'http://localhost')), '/');

        return $base . '/shared/export/' . self::make($exportId) . ($download ? '?dl=1' : '');
    }

    private static function sign(string $payload): string
    {
        $key = (string) config('app.key');
        if (str_starts_with($key, 'base64:')) {
            $key = (string) base64_decode(substr($key, 7), true);
        }

        return self::b64(substr(hash_hmac('sha256', 'data-export-share|' . $payload, $key, true), 0, 24));
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }
}
