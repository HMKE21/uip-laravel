<?php

namespace App\Services\Deen;

use RuntimeException;

/**
 * قسم الدين — بند 3: تحويل ملف الأذكار الخام (أي من الصيغ الشائعة) لشكل واحد ثابت. من غير أي IO ولا لارافيل، فبيتختبر لوحده.
 *
 * الصيغ المقبولة:
 *   1) قائمة فئات:  [ {"id":1, "category":"أذكار الصباح والمساء", "array":[ {"id":1,"text":"...","count":3} ]} ]
 *   2) كائن بعناوين الفئات:  { "أذكار الصباح": [ {"content":"...","count":"3","description":"...","reference":"..."} ] }
 * أسماء الحقول بتتقبل أكتر من تسمية (text/zekr/content/arabic، count/repeat، reference/source، fadl/virtue/description).
 * نص الذكر بيتحفظ كما هو (من غير تعديل في الحروف أو التشكيل): بس بنشيل وسوم HTML الزايدة ونظّف المسافات.
 *
 * الشكل الناتج: [ ['id','n','title','kind','items'=>[ ['id','text','count','reference'?,'virtue'?] ]] ]
 */
final class AdhkarNormalizer
{
    private const TEXT_KEYS = ['text', 'zekr', 'content', 'arabic', 'dhikr'];
    private const COUNT_KEYS = ['count', 'repeat', 'number', 'times'];
    private const REF_KEYS = ['reference', 'source', 'hadith', 'references'];
    private const VIRTUE_KEYS = ['fadl', 'virtue', 'description', 'benefit'];
    private const TITLE_KEYS = ['category', 'title', 'name', 'section'];
    private const ITEMS_KEYS = ['array', 'items', 'adhkar', 'content', 'data', 'list'];

    /** كلمات في عنوان الفئة (بعد التطبيع) ← نوع معروف الفرونت بيربط بيه التذكيرات والروابط. الأطول أولًا. */
    private const KINDS = [
        'الصباح والمساء' => 'morning-evening',
        'بعد السلام من الصلاه' => 'after-prayer',
        'بعد الصلاه' => 'after-prayer',
        'الصباح' => 'morning',
        'المساء' => 'evening',
        'النوم' => 'sleep',
        'الاستيقاظ' => 'wakeup',
        'الاستيقاظ من النوم' => 'wakeup',
    ];

    /**
     * @return list<array{id:string,n:int,title:string,kind:string,items:list<array<string,mixed>>}>
     * @throws RuntimeException لو الشكل مش مفهوم
     */
    public static function normalize(mixed $raw): array
    {
        if (!is_array($raw) || $raw === []) {
            throw new RuntimeException('The adhkar file is empty or not valid JSON.');
        }
        $rows = [];
        if (array_is_list($raw)) {
            foreach ($raw as $cat) {
                if (is_array($cat)) {
                    $rows[] = [self::pick($cat, self::TITLE_KEYS), self::findItems($cat)];
                }
            }
        } else {
            foreach ($raw as $title => $list) {
                if (is_array($list) && array_is_list($list)) {
                    $rows[] = [(string) $title, $list];
                }
            }
        }

        $out = [];
        $usedIds = [];
        foreach ($rows as [$title, $list]) {
            $title = self::clean((string) $title);
            $items = [];
            foreach ((array) $list as $it) {
                $one = self::item($it);
                if ($one !== null) {
                    $items[] = $one;
                }
            }
            if ($title === '' || !$items) {
                continue;
            }
            $n = count($out) + 1;
            $kind = self::kindOf($title);
            $id = ($kind !== 'general' && !isset($usedIds[$kind])) ? $kind : 'c' . $n;
            $usedIds[$id] = true;
            foreach ($items as $i => $it) {
                $items[$i] = ['id' => $id . '-' . ($i + 1)] + $it;
            }
            $out[] = ['id' => $id, 'n' => $n, 'title' => $title, 'kind' => $kind, 'items' => $items];
        }
        if (!$out) {
            throw new RuntimeException('No adhkar categories could be read from the file.');
        }

        return $out;
    }

    public static function kindOf(string $title): string
    {
        $t = DeenStore::normalizeArabic($title);
        // تطبيع "ة" → "ه" بيخلّي "الصلاة" = "الصلاه"، فالمفاتيح مكتوبة بالشكل المطبّع.
        foreach (self::KINDS as $needle => $kind) {
            if ($t === $needle || str_contains($t, $needle)) {
                // "أذكار الصباح" لازم تبقى morning بس مش morning-evening: الأطول بيتفحص الأول فده اتضمن.
                return $kind;
            }
        }

        return 'general';
    }

    /** يحوّل أرقام عربية/هندية لأرقام عادية ويرجّع أول رقم صالح (1..1000)، وإلا 1. */
    public static function count(mixed $v): int
    {
        if (is_int($v)) {
            return max(1, min(1000, $v));
        }
        $s = strtr((string) $v, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);
        if (preg_match('/\d+/', $s, $m)) {
            return max(1, min(1000, (int) $m[0]));
        }

        return 1;
    }

    /** @return array<string,mixed>|null */
    private static function item(mixed $it): ?array
    {
        if (is_string($it)) {
            $it = ['text' => $it];
        }
        if (!is_array($it)) {
            return null;
        }
        $text = self::clean(self::pick($it, self::TEXT_KEYS));
        if ($text === '' || mb_strlen($text) > 4000) {
            return null;
        }
        $row = ['text' => $text, 'count' => self::count($it[self::firstKey($it, self::COUNT_KEYS)] ?? 1)];
        $ref = self::clean(self::pick($it, self::REF_KEYS));
        if ($ref !== '') {
            $row['reference'] = mb_substr($ref, 0, 600);
        }
        $virtue = self::clean(self::pick($it, self::VIRTUE_KEYS));
        if ($virtue !== '') {
            $row['virtue'] = mb_substr($virtue, 0, 1200);
        }

        return $row;
    }

    /** @return array<int,mixed> */
    private static function findItems(array $cat): array
    {
        foreach (self::ITEMS_KEYS as $k) {
            if (isset($cat[$k]) && is_array($cat[$k]) && array_is_list($cat[$k])) {
                return $cat[$k];
            }
        }

        return [];
    }

    private static function firstKey(array $a, array $keys): string
    {
        foreach ($keys as $k) {
            if (array_key_exists($k, $a)) {
                return $k;
            }
        }

        return $keys[0];
    }

    private static function pick(array $a, array $keys): string
    {
        foreach ($keys as $k) {
            if (isset($a[$k]) && (is_string($a[$k]) || is_int($a[$k]))) {
                return (string) $a[$k];
            }
        }

        return '';
    }

    /** وسوم HTML الزايدة وفواصل الأسطر الغريبة → نص عادي؛ المسافات المتكررة بتتجمّع. الحروف نفسها مبتتغيّرش. */
    public static function clean(string $s): string
    {
        $s = preg_replace('#<br\s*/?>#i', "\n", $s) ?? $s;
        $s = strip_tags($s);
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $s);
        $s = preg_replace('/[ \t]+/u', ' ', $s) ?? $s;
        $s = preg_replace('/\n{3,}/', "\n\n", $s) ?? $s;

        return trim($s);
    }
}
