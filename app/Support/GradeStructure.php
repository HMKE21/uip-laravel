<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * هيكل درجة المقرر: كل المقرر من 100 موزّعة على 3 فئات بسقف صارم لكل فئة (الافتراضي ميد 25 / فاينل 50 / أعمال فصلية 25).
 *  - midterm    : امتحانات exam_type=midterm (+ مكوّنات يدوية اتحدد إنها ميد)
 *  - final      : امتحانات exam_type=final (+ مكوّنات يدوية اتحدد إنها فاينل)
 *  - coursework : كويزات (quiz) / عملي (practice) / تكليفات / حضور / درجات يدوية — مجموعها مش ممكن يعدّي سقف الفئة.
 * أي كويز بدرجة أكبر من المتاح في الفئة بيتمنع بالرسالة اللي فيها المتاح بالظبط.
 */
class GradeStructure
{
    public const CATEGORIES = ['midterm', 'final', 'coursework'];
    public const DEFAULTS = ['midterm' => 25.0, 'final' => 50.0, 'coursework' => 25.0];
    public const TOTAL = 100.0;

    public static function categoryOfExam(?string $type): string
    {
        return match ($type) {
            'final'   => 'final',
            'midterm' => 'midterm',
            default   => 'coursework', // quiz / practice / غيره
        };
    }

    public static function label(string $cat, string $l): string
    {
        $m = ['midterm' => ['ميد تيرم', 'Midterm'], 'final' => ['الفاينل', 'Final'], 'coursework' => ['الأعمال الفصلية', 'Coursework']];
        return $m[$cat][$l === 'ar' ? 0 : 1] ?? $cat;
    }

    /** @return array{midterm:float,final:float,coursework:float,final_min_pct:?float,custom:bool} */
    public static function forCourse(int $courseId): array
    {
        $r = DB::table('course_grade_structures')->where('course_id', $courseId)->first();
        if (!$r) {
            return self::DEFAULTS + ['final_min_pct' => null, 'custom' => false];
        }
        return [
            'midterm' => (float) $r->midterm_max, 'final' => (float) $r->final_max, 'coursework' => (float) $r->coursework_max,
            'final_min_pct' => $r->final_min_pct !== null ? (float) $r->final_min_pct : null, 'custom' => true,
        ];
    }

    /**
     * مجموع أوزان الامتحانات لكل فئة. $override = [exam_id => weight] بيستبدل أوزان الدفتر الحالية (وقت الحفظ).
     * @return array<string,float>
     */
    public static function examUsage(int $courseId, ?array $override = null): array
    {
        $out = array_fill_keys(self::CATEGORIES, 0.0);
        if ($override === null) {
            $rows = DB::table('course_grade_items as i')
                ->join('exams as e', function ($j) use ($courseId) {
                    $j->on('e.id', '=', 'i.exam_id')->where('e.course_id', '=', $courseId);
                })
                ->where('i.course_id', $courseId)->get(['e.exam_type', 'i.weight']);
            foreach ($rows as $r) {
                $out[self::categoryOfExam($r->exam_type)] += (float) $r->weight;
            }
        } else {
            $types = DB::table('exams')->where('course_id', $courseId)->whereIn('id', array_keys($override) ?: [0])->pluck('exam_type', 'id');
            foreach ($override as $examId => $w) {
                $out[self::categoryOfExam($types[$examId] ?? null)] += (float) $w;
            }
        }
        return $out;
    }

    /** مجموع أوزان المكوّنات (غير الامتحانات) لكل فئة. $rows = صفوف جاهزة [{category,weight}] بدل اللي في الداتابيز. @return array<string,float> */
    public static function componentUsage(int $courseId, ?array $rows = null): array
    {
        $out = array_fill_keys(self::CATEGORIES, 0.0);
        $rows = $rows ?? DB::table('course_grade_components')->where('course_id', $courseId)->get(['category', 'weight'])
            ->map(fn ($r) => ['category' => $r->category, 'weight' => $r->weight])->all();
        foreach ($rows as $r) {
            $cat = in_array($r['category'] ?? null, self::CATEGORIES, true) ? $r['category'] : 'coursework';
            $out[$cat] += (float) $r['weight'];
        }
        return $out;
    }

    /** @return array<string,array{cap:float,used:float,exams:float,components:float,remaining:float}> */
    public static function usage(array $struct, array $exam, array $comp): array
    {
        $o = [];
        foreach (self::CATEGORIES as $c) {
            $used = round(($exam[$c] ?? 0) + ($comp[$c] ?? 0), 2);
            $o[$c] = [
                'cap' => round((float) $struct[$c], 2), 'used' => $used, 'exams' => round($exam[$c] ?? 0, 2),
                'components' => round($comp[$c] ?? 0, 2), 'remaining' => round((float) $struct[$c] - $used, 2),
            ];
        }
        return $o;
    }

    /** رسالة الخطأ لو فئة عدّت سقفها (أو null). */
    public static function overflow(array $usage, string $l): ?string
    {
        foreach (self::CATEGORIES as $c) {
            $u = $usage[$c];
            if ($u['used'] > $u['cap'] + 0.0001) {
                return $l === 'ar'
                    ? sprintf('%s: المجموع %s أكبر من السقف المسموح (%s درجة). لازم تقلّل %s درجة.', self::label($c, 'ar'), self::n($u['used']), self::n($u['cap']), self::n(round($u['used'] - $u['cap'], 2)))
                    : sprintf('%s: total %s exceeds the allowed cap (%s marks). Reduce it by %s.', self::label($c, 'en'), self::n($u['used']), self::n($u['cap']), self::n(round($u['used'] - $u['cap'], 2)));
            }
        }
        return null;
    }

    public static function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }
}
