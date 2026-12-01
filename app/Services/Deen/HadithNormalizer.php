<?php

namespace App\Services\Deen;

use RuntimeException;

/**
 * قسم الدين — بند 8: تحويل ملف الأحاديث الخام (أي صيغة من الصيغ الشائعة) لشكل واحد ثابت. من غير IO ولا لارافيل، فبيتختبر لوحده.
 *
 * الصيغ المقبولة:
 *   1) hadith-api (fawazahmed0):  { metadata:{ sections:{ "1":"كتاب الوحي" }, section_details:{…} },
 *                                   hadiths:[ { hadithnumber, arabicnumber, text, grades:[{name,grade}], reference:{book,hadith} } ] }
 *   2) hadith-json:               { chapters:[{id,arabic}], hadiths:[ { id, idInBook, chapterId, arabic } ] }
 *   3) صيغة عامة:                  قائمة (أو hadiths) من { number|id, text|arabic|hadith, book|chapter, grade|hukm, takhrij }
 *
 * مبدأ ثابت: **مفيش حكم بيتألّف هنا**. نص الحديث بيتحفظ كما هو (من غير تعديل حروف أو تشكيل، بس وسوم HTML الزايدة والمسافات)،
 * والدرجة والتخريج بيتاخدوا من الملف حرفيًا. الاستثناء الوحيد حكم عام على الكتاب كله (grade_default في config) وعلامته scope=collection.
 *
 * الشكل الناتج:
 *   books:   [ ['i'=>1,'no'=>'1','title'=>'…','hadiths'=>[ H ]] ]       (i = ترتيب الكتاب 1..N، no = رقمه الأصلي)
 *   H:       ['i'=>تسلسل عام,'n'=>رقم الحديث (نص),'b'=>رقمه في الكتاب|null,'t'=>النص,'g'=>الدرجة الأساسية|null,'grades'=>[كل الدرجات]?,'tk'=>تخريج?,'nr'=>راوٍ?]
 *   grade:   ['k'=>sahih|hasan|daif|mawdu|other,'l'=>الاسم المعروض,'by'=>المُحكِّم?,'raw'=>النص الأصلي?,'scope'=>'item'|'collection']
 */
final class HadithNormalizer
{
    private const TEXT_KEYS = ['text', 'arabic', 'hadith', 'matn', 'body', 'content'];
    private const NUMBER_KEYS = ['arabicnumber', 'hadithnumber', 'number', 'num', 'id'];
    private const TAKHRIJ_KEYS = ['takhrij', 'takhreej', 'تخريج', 'extended_reference', 'also_in'];
    private const NARRATOR_KEYS = ['narrator', 'rawi', 'الراوي'];
    private const GRADE_KEYS = ['grade', 'hukm', 'ruling', 'درجة', 'الحكم'];
    private const BOOK_KEYS = ['book', 'book_no', 'bookId', 'chapterId', 'section', 'kitab'];
    private const BOOK_TITLE_KEYS = ['book_title', 'chapter', 'section_title', 'kitab_title'];

    public const MAX_TEXT = 20000;

    /** @var array<string,string> الاسم المعروض لكل درجة */
    private const DEFAULT_LABELS = ['sahih' => 'صحيح', 'hasan' => 'حسن', 'daif' => 'ضعيف', 'mawdu' => 'موضوع', 'other' => 'أخرى'];

    /**
     * @param array<string,mixed> $cfg مفاتيح اختيارية: grade_default (['k'=>..,'by'=>..])، grades (labels)، grader_priority (قائمة)
     * @return array{books:list<array<string,mixed>>,total:int,graded:int,skipped:int}
     * @throws RuntimeException لو الشكل مش مفهوم
     */
    public static function normalize(mixed $raw, array $cfg = []): array
    {
        if (!is_array($raw) || $raw === []) {
            throw new RuntimeException('The hadith file is empty or not valid JSON.');
        }
        $labels = ((array) ($cfg['grades'] ?? [])) + self::DEFAULT_LABELS;
        $priority = array_map(fn ($p) => self::fold((string) $p), (array) ($cfg['grader_priority'] ?? []));
        $default = self::defaultGrade($cfg['grade_default'] ?? null, $labels);

        $list = array_is_list($raw) ? $raw : ($raw['hadiths'] ?? null);
        if (!is_array($list) || $list === [] || !array_is_list($list)) {
            throw new RuntimeException('No hadiths list was found in the file (expected "hadiths").');
        }
        $titles = self::bookTitles($raw);

        // ① تجميع الأحاديث حسب الكتاب بالترتيب.
        $rows = [];      // book id => list of [n, b, t, g, grades, tk, nr]
        $order = [];     // ترتيب ظهور الكتب
        $skipped = 0;
        $graded = 0;
        $seq = 0;
        foreach ($list as $h) {
            if (!is_array($h)) {
                $skipped++;
                continue;
            }
            $text = self::text($h);
            if ($text === '' || mb_strlen($text) > self::MAX_TEXT) {
                $skipped++;
                continue;
            }
            $n = self::number($h);
            if ($n === null) {
                $n = (string) (++$seq);
            } else {
                $seq++;
            }
            $book = self::bookOf($h, $n, $raw);
            $one = ['n' => $n, 't' => $text];
            $inBook = self::inBook($h);
            if ($inBook !== null) {
                $one['b'] = $inBook;
            }
            $grades = self::grades($h, $labels);
            if ($grades) {
                $one['g'] = self::primary($grades, $priority) + ['scope' => 'item'];
                $one['grades'] = $grades;
                $graded++;
            } elseif ($default) {
                $one['g'] = $default;
                $graded++;
            }
            $tk = self::clean(self::pick($h, self::TAKHRIJ_KEYS));
            if ($tk !== '') {
                $one['tk'] = mb_substr($tk, 0, 1000);
            }
            $nr = self::clean(self::pick($h, self::NARRATOR_KEYS));
            if ($nr !== '') {
                $one['nr'] = mb_substr($nr, 0, 300);
            }
            if (!isset($rows[$book])) {
                $rows[$book] = [];
                $order[] = $book;
            }
            $rows[$book][] = $one;
        }
        if (!$rows) {
            throw new RuntimeException('No hadith text could be read from the file.');
        }

        // ② ترتيب الكتب: رقميًا لو أرقامها رقمية، وإلا بترتيب الظهور.
        $allNumeric = array_reduce($order, fn ($c, $b) => $c && ctype_digit((string) $b), true);
        if ($allNumeric) {
            usort($order, fn ($a, $b) => (int) $a <=> (int) $b);
        }

        // ③ بناء الناتج بتسلسل عام ثابت.
        $books = [];
        $i = 0;
        $total = 0;
        foreach ($order as $bi => $bk) {
            $hadiths = [];
            foreach ($rows[$bk] as $one) {
                $i++;
                $hadiths[] = ['i' => $i] + $one;
            }
            $title = self::clean((string) ($titles[(string) $bk] ?? ''));
            if ($title === '') {
                // صيغة عامة من غير أرقام كتب: المعرّف نفسه هو العنوان.
                $title = ((string) $bk === '0') ? 'مقدمة' : (ctype_digit((string) $bk) ? 'القسم ' . $bk : (string) $bk);
            }
            $books[] = ['i' => $bi + 1, 'no' => (string) $bk, 'title' => mb_substr($title, 0, 300), 'hadiths' => $hadiths];
            $total += count($hadiths);
        }

        return ['books' => $books, 'total' => $total, 'graded' => $graded, 'skipped' => $skipped];
    }

    /** يحوّل نص درجة خام (إنجليزي/عربي) لمفتاح داخلي. */
    public static function gradeKey(string $raw): string
    {
        $s = mb_strtolower(trim($raw));
        if ($s === '') {
            return 'other';
        }
        if (preg_match('/mawdu|maudu|mawdoo|fabricat|forged|موضوع|مكذوب/u', $s)) {
            return 'mawdu';
        }
        if (preg_match('/da\'?if|daeef|da‘if|weak|ضعيف|munkar|منكر|shadh|شاذ|matruk|متروك/u', $s)) {
            return 'daif';
        }
        if (preg_match('/hasan|حسن/u', $s)) {
            return 'hasan';   // «حسن صحيح» و«صحيح حسن» كمان هنا؛ النص الأصلي بيتحفظ في raw
        }
        if (preg_match('/sahih|saheeh|صحيح/u', $s)) {
            return 'sahih';
        }

        return 'other';
    }

    // ------------------------------------------------------------------ internals

    /** @return array<string,string> رقم/معرّف الكتاب ← عنوانه */
    private static function bookTitles(array $raw): array
    {
        $out = [];
        $sections = $raw['metadata']['sections'] ?? $raw['sections'] ?? null;
        if (is_array($sections)) {
            foreach ($sections as $k => $v) {
                if (is_string($v) || is_int($v)) {
                    $out[(string) $k] = (string) $v;
                }
            }
        }
        $chapters = $raw['chapters'] ?? null;
        if (is_array($chapters) && array_is_list($chapters)) {
            foreach ($chapters as $c) {
                if (!is_array($c) || !isset($c['id'])) {
                    continue;
                }
                $t = $c['arabic'] ?? $c['title'] ?? $c['name'] ?? '';
                if (is_array($t)) {
                    $t = $t['text'] ?? $t['title'] ?? '';
                }
                $out[(string) $c['id']] = (string) $t;
            }
        }

        return $out;
    }

    /** معرّف الكتاب للحديث: من reference.book أو حقل مباشر أو من مدى أرقام الكتب (section_details). */
    private static function bookOf(array $h, string $n, array $raw): string
    {
        $ref = $h['reference'] ?? null;
        if (is_array($ref) && isset($ref['book']) && (is_int($ref['book']) || is_string($ref['book']))) {
            return (string) $ref['book'];
        }
        foreach (self::BOOK_KEYS as $k) {
            if (isset($h[$k]) && (is_int($h[$k]) || (is_string($h[$k]) && $h[$k] !== ''))) {
                return (string) $h[$k];
            }
        }
        foreach (self::BOOK_TITLE_KEYS as $k) {
            if (isset($h[$k]) && is_string($h[$k]) && trim($h[$k]) !== '') {
                return trim($h[$k]);     // العنوان نفسه معرّف (صيغة عامة من غير أرقام كتب)
            }
        }
        $details = $raw['metadata']['section_details'] ?? null;
        if (is_array($details) && is_numeric($n)) {
            foreach ($details as $id => $d) {
                $a = $d['hadithnumber_first'] ?? $d['arabicnumber_first'] ?? null;
                $b = $d['hadithnumber_last'] ?? $d['arabicnumber_last'] ?? null;
                if (is_numeric($a) && is_numeric($b) && (float) $n >= (float) $a && (float) $n <= (float) $b) {
                    return (string) $id;
                }
            }
        }

        return '0';
    }

    private static function inBook(array $h): ?string
    {
        $ref = $h['reference'] ?? null;
        $v = is_array($ref) ? ($ref['hadith'] ?? null) : ($h['idInBook'] ?? $h['id_in_book'] ?? null);
        if (is_int($v) || is_float($v) || (is_string($v) && preg_match('/^[0-9a-z.]{1,12}$/i', $v))) {
            return self::numLabel($v);
        }

        return null;
    }

    private static function number(array $h): ?string
    {
        foreach (self::NUMBER_KEYS as $k) {
            if (isset($h[$k]) && (is_int($h[$k]) || is_float($h[$k]) || (is_string($h[$k]) && $h[$k] !== ''))) {
                $v = $h[$k];
                if (is_string($v) && !preg_match('/^[0-9a-z.]{1,12}$/i', trim($v))) {
                    continue;
                }
                if (is_numeric($v) && (float) $v == 0.0 && $k !== 'id') {
                    continue;   // 0 في arabicnumber معناها «من غير رقم» في بعض النسخ
                }

                return self::numLabel($v);
            }
        }

        return null;
    }

    private static function numLabel(mixed $v): string
    {
        if (is_float($v) && floor($v) == $v) {
            $v = (int) $v;
        }

        return trim((string) $v);
    }

    private static function text(array $h): string
    {
        foreach (self::TEXT_KEYS as $k) {
            if (!isset($h[$k])) {
                continue;
            }
            $v = $h[$k];
            if (is_array($v)) {
                $v = $v['text'] ?? ($v['arabic'] ?? '');
            }
            if (is_string($v) && trim($v) !== '') {
                return self::clean($v);
            }
        }

        return '';
    }

    /**
     * @param array<string,string> $labels
     * @return list<array<string,string>>
     */
    private static function grades(array $h, array $labels): array
    {
        $raw = [];
        if (isset($h['grades']) && is_array($h['grades'])) {
            foreach ($h['grades'] as $g) {
                if (is_array($g)) {
                    $raw[] = [self::clean((string) ($g['grade'] ?? $g['hukm'] ?? '')), self::clean((string) ($g['name'] ?? $g['by'] ?? $g['grader'] ?? ''))];
                } elseif (is_string($g)) {
                    $raw[] = [self::clean($g), ''];
                }
            }
        }
        if (!$raw) {
            $one = self::clean(self::pick($h, self::GRADE_KEYS));
            if ($one !== '') {
                $raw[] = [$one, ''];
            }
        }
        $out = [];
        $seen = [];
        foreach ($raw as [$grade, $by]) {
            if ($grade === '') {
                continue;
            }
            $k = self::gradeKey($grade);
            $sig = $k . '|' . self::fold($by) . '|' . self::fold($grade);
            if (isset($seen[$sig])) {
                continue;
            }
            $seen[$sig] = true;
            $row = ['k' => $k, 'l' => $labels[$k] ?? $labels['other'], 'raw' => mb_substr($grade, 0, 80)];
            if ($by !== '') {
                $row['by'] = mb_substr($by, 0, 120);
            }
            $out[] = $row;
            if (count($out) >= 6) {
                break;
            }
        }

        return $out;
    }

    /**
     * الدرجة الأساسية للعرض: أول مُحكِّم في قائمة الأولوية، وإلا أول درجة في الملف.
     * @param list<array<string,string>> $grades
     * @param list<string> $priority
     * @return array<string,string>
     */
    private static function primary(array $grades, array $priority): array
    {
        foreach ($priority as $p) {
            if ($p === '') {
                continue;
            }
            foreach ($grades as $g) {
                if (isset($g['by']) && str_contains(self::fold($g['by']), $p)) {
                    return $g;
                }
            }
        }

        return $grades[0];
    }

    /** @param array<string,string> $labels @return array<string,string>|null */
    private static function defaultGrade(mixed $d, array $labels): ?array
    {
        if (!is_array($d) || !isset($d['k'])) {
            return null;
        }
        $k = (string) $d['k'];
        if (!isset($labels[$k])) {
            return null;
        }
        $row = ['k' => $k, 'l' => $labels[$k], 'scope' => 'collection'];
        if (!empty($d['by'])) {
            $row['by'] = (string) $d['by'];
        }

        return $row;
    }

    private static function fold(string $s): string
    {
        return mb_strtolower(DeenStore::normalizeArabic(trim($s)));
    }

    /** @param list<string> $keys */
    private static function pick(array $a, array $keys): string
    {
        foreach ($keys as $k) {
            if (isset($a[$k]) && (is_string($a[$k]) || is_int($a[$k]))) {
                return (string) $a[$k];
            }
        }

        return '';
    }

    private static function clean(string $s): string
    {
        return AdhkarNormalizer::clean($s);
    }
}
