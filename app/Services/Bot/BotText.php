<?php

namespace App\Services\Bot;

use App\Services\Faq\ArabicNormalizer;

/**
 * أدوات نص للبوت: تطبيع عربي/إنجليزي، فرانكو (Arabizi)، stopwords، تجذيع خفيف، وتقسيم لكلمات.
 * بتبني فوق ArabicNormalizer الموجودة في FAQ (نفس قواعد التطبيع عشان النتايج تتطابق مع باقي المنصة).
 */
class BotText
{
    private const STOP_AR = [
        'في', 'من', 'الي', 'على', 'عن', 'مع', 'هل', 'ما', 'ماذا', 'ايه', 'اي', 'هو', 'هي', 'هذا', 'هذه', 'ده', 'دي', 'دا', 'انا', 'انت',
        'لو', 'ان', 'او', 'و', 'يا', 'كده', 'كدا', 'طيب', 'لي', 'لا', 'مش', 'عايز', 'عاوز', 'ممكن', 'اريد', 'اعرف', 'كيف', 'ازاي', 'فين',
        'بس', 'قد', 'كان', 'يكون', 'تكون', 'اللي', 'الذي', 'التي', 'لما', 'عند', 'حد', 'حاجه', 'شيء', 'بعد', 'قبل', 'ايش', 'وش', 'لك', 'لى',
    ];
    private const STOP_EN = [
        'the', 'a', 'an', 'is', 'are', 'was', 'be', 'to', 'of', 'in', 'on', 'for', 'and', 'or', 'it', 'this', 'that', 'what', 'how', 'do', 'does',
        'can', 'could', 'i', 'me', 'my', 'you', 'your', 'we', 'with', 'at', 'by', 'about', 'please', 'tell', 'want', 'need', 'would', 'should',
        'there', 'any', 'get', 'so', 'if', 'as', 'am', 'has', 'have', 'will', 'hi', 'hello',
    ];

    public function __construct(private ArabicNormalizer $norm)
    {
    }

    public function normalize(string $text): string
    {
        return $this->norm->normalize($text);
    }

    /** 'ar' | 'en' | 'mixed' | 'unknown' */
    public function language(string $raw): string
    {
        return $this->norm->detectLanguage($raw);
    }

    /** نص مطبّع بعد تحويل الفرانكو (لو الرسالة لاتينية فيها أرقام 3/7/5). */
    public function arabiziVariant(string $normalized): string
    {
        return $this->norm->normalize($this->norm->transliterateArabizi($normalized));
    }

    /**
     * كلمات مفيدة (من غير stopwords) بعد تجذيع خفيف. بيشمل نسخة الفرانكو لو فيه أرقام داخل كلمات لاتينية.
     *
     * @return list<string>
     */
    public function tokens(string $raw, bool $withArabizi = true): array
    {
        $n = $this->normalize($raw);
        $texts = [$n];
        if ($withArabizi && preg_match('/[a-z]+[2356789][a-z]*|[a-z]*[2356789][a-z]+/u', $n)) {
            $texts[] = $this->arabiziVariant($n);
        }
        $out = [];
        foreach ($texts as $text) {
            foreach (preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
                $w = $this->stem($w);
                if ($w === '' || mb_strlen($w) < 2 && !ctype_digit($w)) {
                    continue;
                }
                if (in_array($w, self::STOP_AR, true) || in_array($w, self::STOP_EN, true)) {
                    continue;
                }
                $out[$w] = true;
            }
        }

        return array_keys($out);
    }

    public function stem(string $w): string
    {
        if (preg_match('/^[a-z0-9]+$/', $w)) {
            if (mb_strlen($w) > 5 && str_ends_with($w, 'ing')) {
                return substr($w, 0, -3);
            }
            if (mb_strlen($w) > 4 && str_ends_with($w, 'ed')) {
                return substr($w, 0, -2);
            }
            if (mb_strlen($w) > 3 && str_ends_with($w, 'es') && !str_ends_with($w, 'ses')) {
                return substr($w, 0, -2);
            }
            if (mb_strlen($w) > 3 && str_ends_with($w, 's') && !str_ends_with($w, 'ss')) {
                return substr($w, 0, -1);
            }

            return $w;
        }
        // عربي: شيل سوابق شائعة (وال/بال/كال/فال/لل/ال) ولواحق خفيفة (ات/ون/ين/ه/ها/ي)
        foreach (['وال', 'بال', 'كال', 'فال', 'ال'] as $p) {
            if (str_starts_with($w, $p) && mb_strlen($w) - mb_strlen($p) >= 3) {
                $w = mb_substr($w, mb_strlen($p));
                break;
            }
        }
        if (str_starts_with($w, 'لل') && mb_strlen($w) > 4) {
            $w = mb_substr($w, 2);
        }
        foreach (['ات', 'ون', 'ين', 'ها', 'ه'] as $s) {
            if (str_ends_with($w, $s) && mb_strlen($w) - mb_strlen($s) >= 3) {
                $w = mb_substr($w, 0, mb_strlen($w) - mb_strlen($s));
                break;
            }
        }

        return $w;
    }
}
