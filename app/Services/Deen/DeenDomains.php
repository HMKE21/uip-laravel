<?php

namespace App\Services\Deen;

/**
 * قسم الدين — مجالات المحتوى (المرحلة 1). كل مجال له مجلد ومانيفست خاص بيه جوّه storage/app/deen:
 *   quran  → quran/manifest.json   (F2)
 *   audio  → audio/manifest.json   (بند 2: القرّاء)
 *   adhkar → adhkar/manifest.json  (بند 3: الأذكار والأدعية)
 *   tools  → tools/manifest.json   (بند 4 و5 و7: السبحة، طرق حساب المواقيت، المناسبات الهجرية، كتالوج العبادات)
 *   hadith → hadith/manifest.json  (بند 8: مكتبة الحديث — مصدر لكل كتاب: hadith-bukhari / hadith-muslim …)
 *   knowledge → knowledge/manifest.json (بند 9: المعرفة الإسلامية — مصدر لكل قسم: knowledge-fiqh / -seerah / -prophets / -history)
 *   library → library/manifest.json (بند 12: المكتبة الإسلامية — مصدر لكل رف: library-books / library-audio / library-radio)
 *   recitation → recitation/manifest.json (بند 13: موديلات التعرف على التلاوة — بتشتغل على جهاز المستخدم، مصدر لكل موديل: recitation-quran-asr-tiny …)
 *   seasons → seasons/manifest.json (بند 10)   learn → learn/manifest.json (بند 11: دروس)   quiz → quiz/manifest.json (بند 11: مجموعات أسئلة)
 * مفتاح المصدر بيبدأ باسم المجال (quran-… / audio-… / adhkar-… / tools-… / hadith-… / knowledge-…) فنعرف المجال من المفتاح من غير استعلام.
 * كل مصدر في أي مجال بيمشي على نفس سير المراجعة الشرعية (F3) ونفس بوابة التقديم (DeenStore::sourceServable).
 */
final class DeenDomains
{
    public const QURAN = 'quran';
    public const AUDIO = 'audio';
    public const ADHKAR = 'adhkar';
    public const TOOLS = 'tools';
    public const HADITH = 'hadith';
    public const KNOWLEDGE = 'knowledge';
    public const SEASONS = 'seasons';   // بند 10: رمضان والمواسم (مصدر لكل دليل: seasons-zakat / -fasting / -ramadan / -hajj)
    public const LEARN = 'learn';       // بند 11: أدلة التعلم (learn-tajweed)
    public const QUIZ = 'quiz';         // بند 11: الاختبارات (مصدر لكل مجموعة أسئلة: quiz-tajweed / -quran / -seerah / -fiqh)

    public const LIBRARY = 'library';   // بند 12: المكتبة الإسلامية (كتب + صوتيات + إذاعة)

    /** بند 13: مساعد التسميع والحفظ. المجال بيحمل موديلات التعرف على الصوت (ملفات ONNX) كحزم تتنزّل وتشتغل على الجهاز؛ السيرفر مبيستقبلش صوت أبدًا. */
    public const RECITATION = 'recitation';

    public const ALL = [self::QURAN, self::AUDIO, self::ADHKAR, self::TOOLS, self::HADITH, self::KNOWLEDGE, self::SEASONS, self::LEARN, self::QUIZ, self::LIBRARY, self::RECITATION];

    /** رفوف المكتبة (كل رف مصدر مراجعة مستقل). */
    public const SHELVES = ['books', 'audio', 'radio'];

    /** المجالات اللي بنفس شكل الدليل (أقسام + فقرات + مراجع). */
    public const GUIDES = [self::SEASONS, self::LEARN];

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

    /** بند 8: مصدر كتاب حديث (كل كتاب بيتراجع ويتعتمد لوحده). */
    public static function hadithKey(string $code): string
    {
        return 'hadith-' . $code;
    }

    /** بند 9: مصدر قسم معرفة (fiqh / seerah / prophets / history). كل قسم بيتراجع من مراجعه المتخصص. */
    public static function knowledgeKey(string $section): string
    {
        return 'knowledge-' . $section;
    }

    /** بند 10 و11: مصدر دليل (seasons-zakat / learn-tajweed). */
    public static function guideKey(string $domain, string $code): string
    {
        return $domain . '-' . $code;
    }

    /** بند 11: مصدر مجموعة أسئلة. */
    public static function quizKey(string $set): string
    {
        return 'quiz-' . $set;
    }

    /** بند 12: مصدر رف في المكتبة (library-books / library-audio / library-radio). */
    public static function libraryKey(string $shelf): string
    {
        return 'library-' . $shelf;
    }

    /** بند 13: مصدر موديل تعرّف على التلاوة (recitation-quran-asr-tiny). كل موديل بيتراجع ويتعتمد لوحده. */
    public static function recitationKey(string $model): string
    {
        return 'recitation-' . $model;
    }

    /** كود دليل/مجموعة أسئلة (بيدخل في مسار ملف). */
    public static function validContentCode(string $code): bool
    {
        return self::validCode($code);
    }

    /** معرّف قارئ/مجموعة أذكار: حروف صغيرة وأرقام وشرطات فقط (بيدخل في مسار ملف، فلازم يكون آمن). */
    public static function validCode(string $code): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9-]{1,38}$/', $code);
    }
}
