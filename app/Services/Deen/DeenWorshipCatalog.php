<?php

namespace App\Services\Deen;

use RuntimeException;

/**
 * قسم الدين — بند 7: كتالوج متابعة العبادات (محتوى ثابت، مفيش بيانات مستخدم).
 *
 * بيتبني من config/deen_content.php['worship'] ويتقدّم كمصدر tools-worship (بيمشي على المراجعة الشرعية F3):
 *  - items   : العبادات اللي يقدر المستخدم يتابعها (check = تمّت/لا | count = عدد بوحدة)، مجمّعة في groups.
 *  - goals   : فترات الأهداف + أهداف مقترحة (كل هدف بيشاور على عبادة من items بعدد منطقي).
 *  - khatma  : قوالب خطط الختمة (عدد الأيام) + حدود التخصيص. عدد صفحات المصحف 604 والتوزيع اليومي بيتحسب على الجهاز.
 *  - stats   : عتبات التتابع (streak) وفترات الإحصائيات؛ الإحصائيات نفسها بتتحسب على الجهاز بس.
 *  - log     : حدود التسجيل (كام يوم لورا يقدر يعدّل).
 *
 * خصوصية (F6): السيرفر مبيشوفش سجل العبادات ولا الأهداف ولا تقدّم الختمة؛ دي مستندات مشفّرة في مجموعات ibadah / goals / khatma
 * الحساسة (موافقة منفصلة) أو على الجهاز بس. هنا بنقدّم "الهيكل" بس.
 */
final class DeenWorshipCatalog
{
    public const KINDS = ['check', 'count'];
    public const UNITS = ['page', 'ayah', 'count', 'minute'];
    public const PERIODS = ['daily', 'weekly', 'monthly'];
    private const ID_RE = '/^[a-z0-9-]{2,40}$/';
    private const MAX_COUNT = 100000;
    public const MUSHAF_PAGES = 604;

    /**
     * @param array<string,mixed> $c
     * @return array<string,mixed>
     */
    public static function normalize(array $c): array
    {
        $groups = [];
        foreach ((array) ($c['groups'] ?? []) as $g) {
            $id = (string) ($g['id'] ?? '');
            if (!preg_match(self::ID_RE, $id) || isset($groups[$id]) || trim((string) ($g['title_ar'] ?? '')) === '') {
                throw new RuntimeException("Invalid worship group: {$id}");
            }
            $groups[$id] = ['id' => $id, 'title_ar' => trim((string) $g['title_ar']), 'title_en' => trim((string) ($g['title_en'] ?? $id)), 'icon' => self::icon($g['icon'] ?? null)];
        }
        if (!$groups) {
            throw new RuntimeException('Worship groups are empty.');
        }

        $items = [];
        $byId = [];
        foreach ((array) ($c['items'] ?? []) as $it) {
            $id = (string) ($it['id'] ?? '');
            $group = (string) ($it['group'] ?? '');
            $kind = (string) ($it['kind'] ?? 'check');
            if (!preg_match(self::ID_RE, $id) || isset($byId[$id]) || !isset($groups[$group]) || !in_array($kind, self::KINDS, true)
                || trim((string) ($it['title_ar'] ?? '')) === '') {
                throw new RuntimeException("Invalid worship item: {$id}");
            }
            $row = [
                'id' => $id, 'group' => $group, 'kind' => $kind,
                'title_ar' => trim((string) $it['title_ar']), 'title_en' => trim((string) ($it['title_en'] ?? $id)),
                'default' => (bool) ($it['default'] ?? true),
                'days' => self::days($it['days'] ?? null, $id),
            ];
            if ($kind === 'count') {
                $max = (int) ($it['max'] ?? 0);
                $unit = (string) ($it['unit'] ?? '');
                if ($max < 1 || $max > self::MAX_COUNT || !in_array($unit, self::UNITS, true)) {
                    throw new RuntimeException("Worship item {$id} needs a valid max and unit.");
                }
                $row['max'] = $max;
                $row['unit'] = $unit;
            } elseif (!empty($it['jamaa'])) {
                $row['jamaa'] = true;     // بيدعم علامة "في جماعة"
            }
            $byId[$id] = $row;
            $items[] = $row;
        }
        if (!$items) {
            throw new RuntimeException('Worship items are empty.');
        }

        $g = (array) ($c['goals'] ?? []);
        $periods = array_values(array_filter((array) ($g['periods'] ?? self::PERIODS), fn ($p) => in_array($p, self::PERIODS, true)));
        if (!$periods) {
            throw new RuntimeException('Goal periods are empty.');
        }
        $maxGoals = (int) ($g['max_goals'] ?? 20);
        if ($maxGoals < 1 || $maxGoals > 100) {
            throw new RuntimeException('Invalid max_goals.');
        }
        $sugg = [];
        $sids = [];
        foreach ((array) ($g['suggestions'] ?? []) as $s) {
            $id = (string) ($s['id'] ?? '');
            $item = (string) ($s['item'] ?? '');
            $period = (string) ($s['period'] ?? '');
            $target = (int) ($s['target'] ?? 0);
            if (!preg_match(self::ID_RE, $id) || isset($sids[$id]) || !isset($byId[$item]) || !in_array($period, $periods, true)
                || !self::targetOk($byId[$item], $period, $target) || trim((string) ($s['title_ar'] ?? '')) === '') {
                throw new RuntimeException("Invalid goal suggestion: {$id}");
            }
            $sids[$id] = true;
            $sugg[] = ['id' => $id, 'item' => $item, 'period' => $period, 'target' => $target, 'title_ar' => trim((string) $s['title_ar']), 'title_en' => trim((string) ($s['title_en'] ?? $id))];
        }

        $k = (array) ($c['khatma'] ?? []);
        $minDays = (int) ($k['min_days'] ?? 1);
        $maxDays = (int) ($k['max_days'] ?? 730);
        $maxActive = (int) ($k['max_active'] ?? 3);
        if ($minDays < 1 || $maxDays < $minDays || $maxDays > 1500 || $maxActive < 1 || $maxActive > 10) {
            throw new RuntimeException('Invalid khatma limits.');
        }
        $presets = [];
        $pids = [];
        foreach ((array) ($k['presets'] ?? []) as $p) {
            $id = (string) ($p['id'] ?? '');
            $days = (int) ($p['days'] ?? 0);
            if (!preg_match(self::ID_RE, $id) || isset($pids[$id]) || $days < $minDays || $days > $maxDays || trim((string) ($p['title_ar'] ?? '')) === '') {
                throw new RuntimeException("Invalid khatma preset: {$id}");
            }
            $pids[$id] = true;
            $row = ['id' => $id, 'days' => $days, 'title_ar' => trim((string) $p['title_ar']), 'title_en' => trim((string) ($p['title_en'] ?? $id))];
            if (!empty($p['season'])) {
                $row['season'] = (string) $p['season'] === 'ramadan' ? 'ramadan' : throw new RuntimeException("Invalid khatma season in {$id}");
            }
            $presets[] = $row;
        }
        if (!$presets) {
            throw new RuntimeException('Khatma presets are empty.');
        }

        $st = (array) ($c['stats'] ?? []);
        $miles = [];
        foreach ((array) ($st['streak_milestones'] ?? []) as $m) {
            if (is_int($m) && $m >= 2 && $m <= 3650) {
                $miles[$m] = $m;
            }
        }
        ksort($miles);
        $windows = array_values(array_filter((array) ($st['windows'] ?? ['week', 'month', 'year']), fn ($w) => in_array($w, ['week', 'month', 'year'], true)));
        $lg = (array) ($c['log'] ?? []);
        $back = (int) ($lg['backfill_days'] ?? 30);
        if ($back < 0 || $back > 365) {
            throw new RuntimeException('Invalid backfill_days.');
        }

        return [
            'groups' => array_values($groups),
            'items'  => $items,
            'goals'  => ['periods' => $periods, 'max_goals' => $maxGoals, 'suggestions' => $sugg],
            'khatma' => [
                'total_pages' => self::MUSHAF_PAGES, 'juz' => 30, 'min_days' => $minDays, 'max_days' => $maxDays,
                'max_active' => $maxActive, 'presets' => $presets,
            ],
            'stats'  => ['streak_milestones' => array_values($miles), 'windows' => $windows ?: ['week', 'month', 'year']],
            'log'    => ['backfill_days' => $back],
        ];
    }

    /** هدف منطقي لعبادة في فترة: check → عدد أيام الفترة، count → 1..الحد الأقصى × عدد أيام الفترة. @param array<string,mixed> $item */
    public static function targetOk(array $item, string $period, int $target): bool
    {
        $days = ['daily' => 1, 'weekly' => 7, 'monthly' => 31][$period] ?? 0;
        if ($target < 1 || $days === 0) {
            return false;
        }
        if (($item['kind'] ?? '') === 'check') {
            return $target <= $days;
        }

        return $target <= min(self::MAX_COUNT, (int) $item['max'] * $days);
    }

    private static function icon(mixed $v): string
    {
        return is_string($v) && preg_match('/^[a-z0-9-]{2,30}$/', $v) ? $v : 'check-circle';
    }

    /** @return list<int> أيام الأسبوع اللي بتنطبق فيها العبادة (0=الأحد … 6=السبت)، كل الأيام لو مش محددة. */
    private static function days(mixed $v, string $id): array
    {
        if ($v === null) {
            return [0, 1, 2, 3, 4, 5, 6];
        }
        $out = [];
        foreach ((array) $v as $d) {
            if (!is_int($d) || $d < 0 || $d > 6) {
                throw new RuntimeException("Invalid days for worship item {$id}");
            }
            $out[$d] = $d;
        }
        $out = array_values($out);
        sort($out);
        if (!$out) {
            throw new RuntimeException("Worship item {$id} has no days.");
        }

        return $out;
    }
}
