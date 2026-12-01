<?php

namespace App\Services\Deen;

use RuntimeException;

/**
 * قسم الدين — بند 10: التحقق من "data" المنظّمة في أدلة المواسم (الزكاة، الصيام، رمضان، الحج).
 * من غير IO ولا لارافيل (معرّفات العبادات المسموحة بتتمرّر)، فبيتختبر لوحده.
 *
 * مفيش حسابات هنا ولا مبالغ: الأرقام (النصاب، النسب، أيام الصيام) هيكل ثابت، والحساب نفسه بيتم على جهاز المستخدم (F6).
 * أي رقم خارج المعقول بيوقف البناء، عشان غلطة كتابة (مثلًا 25 بدل 2.5) متوصلش للمستخدم.
 */
final class SeasonsDataValidator
{
    public const MAX_BYTES = 65536;
    public const RULE_TYPES = ['weekday', 'hijri', 'month', 'shawwal_six', 'davudic'];

    /**
     * @param array<string,mixed> $data
     * @param list<string>|null $worshipIds معرّفات عناصر كتالوج العبادات (null = متتحققش منها)
     * @return array<string,mixed> نفس البيانات بعد التحقق
     * @throws RuntimeException بكل الأخطاء مجمّعة (أول 15)
     */
    public static function validate(string $code, mixed $data, ?array $worshipIds = null): array
    {
        if (!is_array($data) || $data === [] || array_is_list($data)) {
            throw new RuntimeException("{$code}: data must be a non-empty object.");
        }
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || strlen($json) > self::MAX_BYTES) {
            throw new RuntimeException("{$code}: data is too large or not encodable (max " . self::MAX_BYTES . ' bytes).');
        }
        $errors = [];
        $e = function (string $m) use (&$errors, $code) {
            $errors[] = "{$code}.data: {$m}";
        };
        match ($code) {
            'zakat'   => self::zakat($data, $e),
            'fasting' => self::fasting($data, $e),
            'ramadan' => self::ramadan($data, $e, $worshipIds),
            'hajj'    => self::hajj($data, $e),
            default   => null,
        };
        if ($errors) {
            $more = count($errors) > 15 ? sprintf(' … (+%d more)', count($errors) - 15) : '';
            throw new RuntimeException("Seasons data has errors:\n- " . implode("\n- ", array_slice($errors, 0, 15)) . $more);
        }

        return $data;
    }

    // ------------------------------------------------------------------ zakat

    private static function zakat(array $d, callable $e): void
    {
        $rate = $d['rate']['money'] ?? null;
        if (!is_numeric($rate) || $rate <= 0 || $rate > 0.1) {
            $e('rate.money must be a fraction between 0 and 0.1 (2.5% = 0.025)');
        }
        $n = (array) ($d['nisab'] ?? []);
        foreach (['gold_grams' => [50, 120], 'silver_grams' => [400, 800]] as $k => [$lo, $hi]) {
            if (!isset($n[$k]) || !is_numeric($n[$k]) || $n[$k] < $lo || $n[$k] > $hi) {
                $e("nisab.{$k} must be between {$lo} and {$hi}");
            }
        }
        if (!in_array($n['default_basis'] ?? '', ['gold', 'silver'], true)) {
            $e('nisab.default_basis must be gold or silver');
        }
        $ag = (array) ($d['agriculture'] ?? []);
        if (!isset($ag['nisab_kg']) || !is_numeric($ag['nisab_kg']) || $ag['nisab_kg'] < 300 || $ag['nisab_kg'] > 1000) {
            $e('agriculture.nisab_kg must be between 300 and 1000');
        }
        foreach ((array) ($ag['rates'] ?? []) as $k => $v) {
            if (!is_numeric($v) || $v <= 0 || $v > 0.2) {
                $e("agriculture.rates.{$k} must be a fraction between 0 and 0.2");
            }
        }
        foreach ((array) ($d['livestock'] ?? []) as $kind => $rows) {
            if (!is_array($rows) || !array_is_list($rows)) {
                continue;   // الملاحظة (note) نص عادي
            }
            $prevTo = 0;
            foreach ($rows as $i => $r) {
                $from = $r['from'] ?? null;
                $to = $r['to'] ?? null;
                $open = $to === null && $i === array_key_last($rows);   // آخر شريحة مفتوحة (مثلًا 400 فما فوق)
                if (!is_int($from) || (!is_int($to) && !$open) || $from < 1 || (is_int($to) && $to < $from) || $from <= $prevTo || trim((string) ($r['due'] ?? '')) === '') {
                    $e("livestock.{$kind}[{$i}] needs ascending non-overlapping int from/to and a due text");
                    break;
                }
                $prevTo = $to ?? PHP_INT_MAX;
            }
        }
        $fitr = (array) ($d['fitr'] ?? []);
        $range = (array) ($fitr['sa_kg_range'] ?? []);
        if (count($range) !== 2 || !is_numeric($range[0] ?? null) || !is_numeric($range[1] ?? null) || $range[0] <= 0 || $range[1] < $range[0] || $range[1] > 5) {
            $e('fitr.sa_kg_range must be [min,max] kg within 0..5');
        }
        if (!is_array($d['recipients'] ?? null) || count($d['recipients']) !== 8) {
            $e('recipients must list the eight categories');
        }
    }

    // ------------------------------------------------------------------ fasting

    private static function fasting(array $d, callable $e): void
    {
        $kinds = (array) ($d['kinds'] ?? []);
        $days = $d['days'] ?? null;
        if (!is_array($days) || !array_is_list($days) || !$days) {
            $e('days must be a non-empty list');

            return;
        }
        $seen = [];
        foreach ($days as $i => $x) {
            $w = "days[{$i}]";
            $id = (string) ($x['id'] ?? '');
            if (!GuideNormalizer::slug($id) || isset($seen[$id])) {
                $e("{$w}: invalid or duplicate id '{$id}'");
                continue;
            }
            $seen[$id] = true;
            if (!isset($kinds[$x['kind'] ?? ''])) {
                $e("{$w}: kind must be one of the declared kinds");
            }
            if (trim((string) ($x['title_ar'] ?? '')) === '') {
                $e("{$w}: title_ar is required");
            }
            $r = (array) ($x['rule'] ?? []);
            $type = (string) ($r['type'] ?? '');
            if (!in_array($type, self::RULE_TYPES, true)) {
                $e("{$w}: unknown rule type '{$type}'");
                continue;
            }
            match ($type) {
                'weekday'     => self::ints($r['days'] ?? null, 0, 6, "{$w}.rule.days", $e),
                'month'       => self::int($r['month'] ?? null, 1, 12, "{$w}.rule.month", $e),
                'shawwal_six' => self::shawwal($r, $w, $e),
                'hijri'       => self::hijri($r, $w, $e),
                default       => null,
            };
        }
    }

    private static function hijri(array $r, string $w, callable $e): void
    {
        if (isset($r['month'])) {
            self::int($r['month'], 1, 12, "{$w}.rule.month", $e);
        }
        if (isset($r['days'])) {
            self::ints($r['days'], 1, 30, "{$w}.rule.days", $e);
        } elseif (isset($r['from'], $r['to'])) {
            if (!is_int($r['from']) || !is_int($r['to']) || $r['from'] < 1 || $r['to'] > 30 || $r['to'] < $r['from']) {
                $e("{$w}.rule: from/to must be ints with 1 <= from <= to <= 30");
            }
        } else {
            $e("{$w}.rule: hijri rule needs days or from/to");
        }
        if (isset($r['except_months'])) {
            self::ints($r['except_months'], 1, 12, "{$w}.rule.except_months", $e);
        }
    }

    private static function shawwal(array $r, string $w, callable $e): void
    {
        if (($r['month'] ?? null) !== 10) {
            $e("{$w}.rule.month must be 10 (Shawwal)");
        }
        self::int($r['count'] ?? null, 1, 6, "{$w}.rule.count", $e);
        self::int($r['after_day'] ?? null, 1, 29, "{$w}.rule.after_day", $e);
    }

    // ------------------------------------------------------------------ ramadan

    /** @param list<string>|null $worshipIds */
    private static function ramadan(array $d, callable $e, ?array $worshipIds): void
    {
        if (($d['month'] ?? null) !== 9) {
            $e('month must be 9 (Ramadan)');
        }
        $f = (array) ($d['eid_fitr'] ?? []);
        if (($f['month'] ?? null) !== 10 || ($f['day'] ?? null) !== 1) {
            $e('eid_fitr must be month 10 day 1');
        }
        $lt = (array) ($d['last_ten'] ?? []);
        self::int($lt['from'] ?? null, 20, 21, 'last_ten.from', $e);
        self::ints($lt['odd_nights'] ?? null, 21, 29, 'last_ten.odd_nights', $e);
        foreach ((array) ($lt['odd_nights'] ?? []) as $n) {
            if (is_int($n) && $n % 2 === 0) {
                $e("last_ten.odd_nights contains an even night ({$n})");
            }
        }
        $k = (array) ($d['khatma'] ?? []);
        if (($k['mushaf_pages'] ?? null) !== DeenWorshipCatalog::MUSHAF_PAGES) {
            $e('khatma.mushaf_pages must be ' . DeenWorshipCatalog::MUSHAF_PAGES);
        }
        self::int($k['days'] ?? null, 29, 30, 'khatma.days', $e);
        $min = (int) ceil(DeenWorshipCatalog::MUSHAF_PAGES / max(1, (int) ($k['days'] ?? 30)));
        if (($k['pages_per_day_min'] ?? null) !== $min) {
            $e("khatma.pages_per_day_min must equal ceil(604/days) = {$min}");
        }
        $seen = [];
        foreach ((array) ($d['plan'] ?? []) as $i => $p) {
            $id = (string) ($p['id'] ?? '');
            if (!GuideNormalizer::slug($id) || isset($seen[$id]) || trim((string) ($p['title_ar'] ?? '')) === '') {
                $e("plan[{$i}]: invalid id, duplicate id or empty title");
                continue;
            }
            $seen[$id] = true;
            $wid = $p['worship_id'] ?? null;
            if ($wid !== null && $worshipIds !== null && !in_array($wid, $worshipIds, true)) {
                $e("plan[{$i}]: worship_id '{$wid}' is not in the worship catalog");
            }
        }
        if (!$seen) {
            $e('plan must have at least one item');
        }
    }

    // ------------------------------------------------------------------ hajj

    private static function hajj(array $d, callable $e): void
    {
        foreach (['types', 'miqat'] as $k) {
            $seen = [];
            foreach ((array) ($d[$k] ?? []) as $i => $x) {
                $id = (string) ($x['id'] ?? '');
                if (!GuideNormalizer::slug($id) || isset($seen[$id]) || trim((string) ($x['title_ar'] ?? '')) === '') {
                    $e("{$k}[{$i}]: invalid id, duplicate id or empty title");
                    continue;
                }
                $seen[$id] = true;
            }
            if (!$seen) {
                $e("{$k} must not be empty");
            }
        }
        $tl = $d['timeline'] ?? null;
        if (!is_array($tl) || !array_is_list($tl) || !$tl) {
            $e('timeline must be a non-empty list');

            return;
        }
        $prev = 0;
        foreach ($tl as $i => $x) {
            $day = $x['day'] ?? null;
            if (!is_int($day) || $day < 1 || $day > 30 || $day < $prev || ($x['month'] ?? null) !== 12 || trim((string) ($x['title_ar'] ?? '')) === '' || !is_array($x['rites'] ?? null) || !$x['rites']) {
                $e("timeline[{$i}]: needs month 12, a day (non-decreasing, 1..30), a title and rites");
                continue;
            }
            $prev = $day;
        }
    }

    // ------------------------------------------------------------------ helpers

    private static function int(mixed $v, int $lo, int $hi, string $w, callable $e): void
    {
        if (!is_int($v) || $v < $lo || $v > $hi) {
            $e("{$w} must be an integer between {$lo} and {$hi}");
        }
    }

    private static function ints(mixed $v, int $lo, int $hi, string $w, callable $e): void
    {
        if (!is_array($v) || !array_is_list($v) || !$v) {
            $e("{$w} must be a non-empty list");

            return;
        }
        foreach ($v as $x) {
            if (!is_int($x) || $x < $lo || $x > $hi) {
                $e("{$w} must contain integers between {$lo} and {$hi}");

                return;
            }
        }
    }
}