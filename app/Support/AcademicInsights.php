<?php

namespace App\Support;

/**
 * منطق تحليلات الجامعة الأكاديمية (دوال نقية — مفيهاش DB): نسب، توزيع المعدلات، درجة صحة الكلية، وتنبيهات تلقائية.
 * العتبات في THRESHOLDS عشان تتعدّل من مكان واحد.
 */
final class AcademicInsights
{
    public const THRESHOLDS = [
        'attendance_min'    => 75.0,  // أقل من كده = تنبيه
        'collection_min'    => 70.0,  // نسبة تحصيل المصاريف
        'coverage_min'      => 90.0,  // مواد ليها جدول
        'probation_gpa'     => 2.0,   // تحت المعدل ده = إنذار أكاديمي
        'probation_max_pct' => 10.0,  // نسبة الطلاب تحت الإنذار
        'overdue_max_pct'   => 15.0,  // نسبة مصاريف متأخرة من المطلوب
        'pending_days'      => 7,     // طلبات جداول معلّقة أكتر من كده
    ];

    /** نسبة مئوية بدقة رقم عشري، أو null لو المقام صفر (مفيش بيانات ≠ صفر%). */
    public static function pct($num, $den, int $dec = 1): ?float
    {
        $den = (float) $den;
        return $den > 0 ? round(((float) $num / $den) * 100, $dec) : null;
    }

    public static function delta($current, $previous): ?int
    {
        $previous = (float) $previous;
        return $previous > 0 ? (int) round((((float) $current - $previous) / $previous) * 100) : null;
    }

    /** @param array<int,float|int|string|null> $gpas @return array{buckets:array<int,array{key:string,min:float,max:float,count:int}>,count:int,avg:?float,probation:int,honors:int} */
    public static function gpaDistribution(array $gpas): array
    {
        $defs = [['lt1', 0.0, 1.0], ['1_2', 1.0, 2.0], ['2_25', 2.0, 2.5], ['25_3', 2.5, 3.0], ['3_35', 3.0, 3.5], ['gte35', 3.5, 4.01]];
        $buckets = array_map(fn ($d) => ['key' => $d[0], 'min' => $d[1], 'max' => $d[2], 'count' => 0], $defs);
        $n = 0;
        $sum = 0.0;
        $prob = 0;
        $hon = 0;
        foreach ($gpas as $g) {
            if ($g === null || $g === '' || !is_numeric($g)) {
                continue;
            }
            $g = (float) $g;
            if ($g < 0 || $g > 4.0) {
                continue; // قيمة غير منطقية — تتجاهل
            }
            $n++;
            $sum += $g;
            $g < self::THRESHOLDS['probation_gpa'] && $prob++;
            $g >= 3.5 && $hon++;
            foreach ($buckets as &$b) {
                if ($g >= $b['min'] && $g < $b['max']) {
                    $b['count']++;
                    break;
                }
            }
            unset($b);
        }
        return ['buckets' => $buckets, 'count' => $n, 'avg' => $n ? round($sum / $n, 2) : null, 'probation' => $prob, 'honors' => $hon];
    }

    /**
     * درجة صحة 0–100 لكلية من مقاييس متاحة (القيمة null = مفيش بيانات، بتتشال والأوزان بتتعدّل).
     * @param array{attendance?:?float,collection?:?float,coverage?:?float,gpa?:?float,approval?:?float} $m
     */
    public static function healthScore(array $m): ?int
    {
        $w = ['attendance' => 30, 'collection' => 25, 'coverage' => 20, 'gpa' => 15, 'approval' => 10];
        $sum = 0.0;
        $tot = 0.0;
        foreach ($w as $k => $weight) {
            $v = $m[$k] ?? null;
            if ($v === null) {
                continue;
            }
            $v = $k === 'gpa' ? ($v / 4.0) * 100 : (float) $v;
            $sum += max(0, min(100, $v)) * $weight;
            $tot += $weight;
        }
        return $tot > 0 ? (int) round($sum / $tot) : null;
    }

    public static function healthTone(?int $score): string
    {
        return $score === null ? 'neutral' : ($score >= 80 ? 'success' : ($score >= 60 ? 'warning' : 'danger'));
    }

    /**
     * تنبيهات تلقائية مرتّبة بالأهمية.
     * @param array $summary attendance_rate, collection_rate, overdue_pct, coverage_rate, probation_pct, pending_old (int)
     * @param array<int,array> $faculties كل عنصر: id, name_ar, name_en, attendance_rate, collection_rate, coverage_rate, students, courses
     * @return array<int,array{code:string,severity:string,ar:string,en:string,meta:array}>
     */
    public static function alerts(array $summary, array $faculties): array
    {
        $T = self::THRESHOLDS;
        $o = [];
        $add = function (string $code, string $sev, string $ar, string $en, array $meta = []) use (&$o) {
            $o[] = ['code' => $code, 'severity' => $sev, 'ar' => $ar, 'en' => $en, 'meta' => $meta];
        };
        $lt = fn ($v, $min) => $v !== null && $v < $min;

        if ($lt($summary['attendance_rate'] ?? null, $T['attendance_min'])) {
            $add('attendance_low', 'warn', "نسبة الحضور {$summary['attendance_rate']}٪ أقل من الحد ({$T['attendance_min']}٪).", "Attendance {$summary['attendance_rate']}% is below {$T['attendance_min']}%.");
        }
        if ($lt($summary['collection_rate'] ?? null, $T['collection_min'])) {
            $add('collection_low', 'warn', "تحصيل المصاريف {$summary['collection_rate']}٪ فقط.", "Fee collection is only {$summary['collection_rate']}%.");
        }
        if (($summary['overdue_pct'] ?? null) !== null && $summary['overdue_pct'] > $T['overdue_max_pct']) {
            $add('overdue_high', 'block', "المصاريف المتأخرة {$summary['overdue_pct']}٪ من المطلوب.", "Overdue fees are {$summary['overdue_pct']}% of billed.");
        }
        if ($lt($summary['coverage_rate'] ?? null, $T['coverage_min'])) {
            $add('coverage_low', 'warn', "{$summary['coverage_rate']}٪ فقط من المواد النشطة ليها جدول.", "Only {$summary['coverage_rate']}% of active courses have a timetable.");
        }
        if (($summary['probation_pct'] ?? null) !== null && $summary['probation_pct'] > $T['probation_max_pct']) {
            $add('probation_high', 'warn', "{$summary['probation_pct']}٪ من الطلاب تحت الإنذار الأكاديمي.", "{$summary['probation_pct']}% of students are on academic probation.");
        }
        if (($summary['pending_old'] ?? 0) > 0) {
            $add('pending_old', 'warn', "{$summary['pending_old']} جدول طالب معلّق أكتر من {$T['pending_days']} أيام.", "{$summary['pending_old']} schedule submissions pending over {$T['pending_days']} days.");
        }
        foreach ($faculties as $f) {
            $n = $f['name_ar'] ?? '';
            $e = $f['name_en'] ?? $n;
            if (($f['students'] ?? 0) > 0 && $lt($f['attendance_rate'] ?? null, $T['attendance_min'])) {
                $add('faculty_attendance', 'info', "حضور $n {$f['attendance_rate']}٪.", "$e attendance {$f['attendance_rate']}%.", ['faculty_id' => $f['id']]);
            }
            if (($f['students'] ?? 0) > 0 && $lt($f['collection_rate'] ?? null, $T['collection_min'])) {
                $add('faculty_collection', 'info', "تحصيل $n {$f['collection_rate']}٪.", "$e collection {$f['collection_rate']}%.", ['faculty_id' => $f['id']]);
            }
            if (($f['courses'] ?? 0) > 0 && $lt($f['coverage_rate'] ?? null, $T['coverage_min'])) {
                $add('faculty_coverage', 'info', "مواد $n ناقصها جدول ({$f['coverage_rate']}٪).", "$e courses missing timetable ({$f['coverage_rate']}% covered).", ['faculty_id' => $f['id']]);
            }
        }
        $rank = ['block' => 0, 'warn' => 1, 'info' => 2];
        usort($o, fn ($a, $b) => [$rank[$a['severity']], $a['code']] <=> [$rank[$b['severity']], $b['code']]);
        return $o;
    }

    /** CSV آمن (Excel-friendly: BOM + حماية من formula injection). */
    public static function csv(array $header, array $rows): string
    {
        $esc = function ($v): string {
            $s = (string) ($v ?? '');
            if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true) && !is_numeric($s)) {
                $s = "'" . $s;
            }
            return '"' . str_replace('"', '""', $s) . '"';
        };
        $lines = [implode(',', array_map($esc, $header))];
        foreach ($rows as $r) {
            $lines[] = implode(',', array_map($esc, $r));
        }
        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }
}
