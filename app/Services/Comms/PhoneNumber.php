<?php

namespace App\Services\Comms;

/**
 * أرقام الموبايل: توحيد لصيغة E.164 (+2010xxxxxxxx)، تقنيع للعرض، hash للبحث/الحدود من غير تخزين الرقم صريح.
 * الأرقام المصرية: بنقبل الموبايل بس (01[0125]xxxxxxxx) لأن الـ SMS للخطوط الأرضية مبتوصلش.
 */
final class PhoneNumber
{
    /** @return string|null E.164 بعلامة + ، أو null لو الرقم مش صالح. */
    public static function normalize(?string $raw, ?string $defaultCountry = null): ?string
    {
        $s = trim((string) $raw);
        if ($s === '') {
            return null;
        }
        $cc = preg_replace('/\D+/', '', (string) ($defaultCountry ?? config('comms.default_country', '20'))) ?: '20';
        $s = preg_replace('/[\s().\-]/', '', $s);
        if (str_starts_with($s, '00')) {
            $s = '+' . substr($s, 2);
        }
        if (!preg_match('/^\+?\d+$/', $s)) {
            return null;
        }

        if (str_starts_with($s, '+')) {
            $digits = substr($s, 1);
        } elseif (str_starts_with($s, '0')) {
            $digits = $cc . substr($s, 1);
        } elseif (str_starts_with($s, $cc) && strlen($s) >= 11) {
            $digits = $s;
        } else {
            $digits = $cc . $s;
        }

        if (!preg_match('/^\d{8,15}$/', $digits)) {
            return null;
        }
        if (str_starts_with($digits, '20') && !preg_match('/^201[0125]\d{8}$/', $digits)) {
            return null;
        }

        return '+' . $digits;
    }

    /** كود الدولة (من القائمة المسموحة أو null لو مش من ضمنها). */
    public static function allowedCountry(string $e164, array $allowed): ?string
    {
        $digits = ltrim($e164, '+');
        $best = null;
        foreach ($allowed as $code) {
            $code = preg_replace('/\D+/', '', (string) $code);
            if ($code !== '' && str_starts_with($digits, $code) && ($best === null || strlen($code) > strlen($best))) {
                $best = $code;
            }
        }

        return $best;
    }

    public static function mask(string $e164): string
    {
        $n = strlen($e164);
        if ($n <= 7) {
            return str_repeat('*', $n);
        }

        return substr($e164, 0, 4) . str_repeat('*', $n - 6) . substr($e164, -2);
    }

    public static function hash(string $value): string
    {
        return hash_hmac('sha256', strtolower(trim($value)), (string) config('app.key'));
    }
}
