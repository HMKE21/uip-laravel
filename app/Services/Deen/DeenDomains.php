<?php

namespace App\Services\Deen;

/**
 * قسم الدين — مجالات المحتوى (المرحلة 1). كل مجال له مجلد ومانيفست خاص بيه جوّه storage/app/deen:
 *   quran  → quran/manifest.json   (F2)
 *   audio  → audio/manifest.json   (بند 2: القرّاء)
 *   adhkar → adhkar/manifest.json  (بند 3: الأذكار والأدعية)
 *   tools  → tools/manifest.json   (بند 4 و5 و7: السبحة، طرق حساب المواقيت، المناسبات الهجرية، كتالوج العبادات)
 * مفتاح المصدر بيبدأ باسم المجال (quran-… / audio-… / adhkar-… / tools-…) فنعرف المجال من المفتاح من غير استعلام.
 * كل مصدر في أي مجال بيمشي على نفس سير المراجعة الشرعية (F3) ونفس بوابة التقديم (DeenStore::sourceServable).
 */
final class DeenDomains
{
    public const QURAN = 'quran';
    public const AUDIO = 'audio';
    public const ADHKAR = 'adhkar';
    public const TOOLS = 'tools';

    public const ALL = [self::QURAN, self::AUDIO, self::ADHKAR, self::TOOLS];

    /** مصادر مجال tools (ثابتة، اتبنت من config/deen_content.php). */
    public const TOOLS_TASBIH = 'tools-tasbih';
    public const TOOLS_PRAYER = 'tools-prayer-methods';
    public const TOOLS_OCCASIONS = 'tools-occasions';
    public const TOOLS_WORSHIP = 'tools-worship';   // بند 7: هيكل متابعة العبادات والأهداف وخطط الختمة (من غير بيانات مستخدم)

    public static function manifestPath(string $domain): string
    {
        return $domain . '/manifest.json';
    }

    /** المجال من مفتاح المصدر؛ null لو المفتاح مش تبع أي مجال معروف. */
    public static function ofKey(string $key): ?string
    {
        foreach (self::ALL as $d) {
            if (str_starts_with($key, $d . '-')) {
                return $d;
            }
        }

        return null;
    }

    public static function audioKey(string $reciterId): string
    {
        return 'audio-' . $reciterId;
    }

    public static function adhkarKey(string $code): string
    {
        return 'adhkar-' . $code;
    }

    /** معرّف قارئ/مجموعة أذكار: حروف صغيرة وأرقام وشرطات فقط (بيدخل في مسار ملف، فلازم يكون آمن). */
    public static function validCode(string $code): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9-]{1,38}$/', $code);
    }
}
