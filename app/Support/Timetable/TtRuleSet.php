<?php

namespace App\Support\Timetable;

/**
 * مجموعة القواعد الفعّالة (قيمة نقية). الأساس (DEFAULTS) في الكود، والجامعة/الكلية بتغيّر
 * التفعيل/الشدّة/البراميتر من جدول timetable_rules — فمفيش قاعدة جديدة محتاجة تعديل DB.
 * ترتيب التطبيق: الأساس ← الجامعة ← الكلية (الأخص يكسب).
 */
final class TtRuleSet
{
    /** code => [enabled, severity, params, ar, en] */
    public const DEFAULTS = [
        'room_conflict'    => ['enabled' => true, 'severity' => 'block', 'params' => [], 'ar' => 'تعارض قاعة', 'en' => 'Room conflict'],
        'staff_conflict'   => ['enabled' => true, 'severity' => 'block', 'params' => [], 'ar' => 'تعارض دكتور/معيد', 'en' => 'Instructor conflict'],
        'cohort_conflict'  => ['enabled' => true, 'severity' => 'block', 'params' => [], 'ar' => 'تعارض دفعة', 'en' => 'Cohort conflict'],
        'room_capacity'    => ['enabled' => true, 'severity' => 'warn', 'params' => ['slack_pct' => 0], 'ar' => 'سعة القاعة أقل من العدد', 'en' => 'Room capacity exceeded'],
        'room_kind'        => ['enabled' => true, 'severity' => 'warn', 'params' => [], 'ar' => 'نوع القاعة لا يناسب الحصة', 'en' => 'Room type mismatch'],
        'room_inactive'    => ['enabled' => true, 'severity' => 'block', 'params' => [], 'ar' => 'قاعة غير مفعّلة', 'en' => 'Inactive room'],
        'room_faculty'     => ['enabled' => true, 'severity' => 'warn', 'params' => [], 'ar' => 'قاعة تابعة لكلية أخرى', 'en' => 'Room owned by another faculty'],
        'outside_window'   => ['enabled' => true, 'severity' => 'block', 'params' => ['day_start' => '09:00', 'day_end' => '15:00', 'study_days' => [6, 7, 1, 2, 3, 4]], 'ar' => 'خارج نافذة الدراسة', 'en' => 'Outside study window'],
        'duration'         => ['enabled' => true, 'severity' => 'block', 'params' => ['min' => 30, 'max' => 240], 'ar' => 'مدة الحصة غير مسموحة', 'en' => 'Invalid duration'],
        'blackout'         => ['enabled' => true, 'severity' => 'block', 'params' => [], 'ar' => 'فترة ممنوعة', 'en' => 'Blackout period'],
        'staff_unavailable' => ['enabled' => true, 'severity' => 'block', 'params' => [], 'ar' => 'الدكتور غير متاح', 'en' => 'Instructor unavailable'],
        'staff_daily_load' => ['enabled' => true, 'severity' => 'warn', 'params' => ['max_minutes' => 360, 'max_sessions' => 5], 'ar' => 'حمل يومي زائد للدكتور', 'en' => 'Instructor daily overload'],
        'cohort_daily_load' => ['enabled' => true, 'severity' => 'warn', 'params' => ['max_minutes' => 420], 'ar' => 'حمل يومي زائد للدفعة', 'en' => 'Cohort daily overload'],
        'cohort_gap'       => ['enabled' => true, 'severity' => 'info', 'params' => ['max_gap' => 120], 'ar' => 'فجوة طويلة بين محاضرات الدفعة', 'en' => 'Long gap between cohort sessions'],
        'turnover'         => ['enabled' => false, 'severity' => 'warn', 'params' => ['min_minutes' => 10], 'ar' => 'وقت فاصل غير كافي بين حصتين', 'en' => 'Insufficient turnover'],
        'no_room'          => ['enabled' => true, 'severity' => 'warn', 'params' => [], 'ar' => 'حصة بدون قاعة', 'en' => 'Session without room'],
        'no_staff'         => ['enabled' => true, 'severity' => 'info', 'params' => [], 'ar' => 'حصة بدون دكتور', 'en' => 'Session without instructor'],
    ];

    public const SEVERITIES = ['block', 'warn', 'info'];

    /** @var array<string,array{enabled:bool,severity:string,params:array}> */
    private array $rules = [];

    public function __construct()
    {
        foreach (self::DEFAULTS as $code => $d) {
            $this->rules[$code] = ['enabled' => $d['enabled'], 'severity' => $d['severity'], 'params' => $d['params']];
        }
    }

    /**
     * يطبّق صفوف override (من DB) فوق الحالي. كل صف: code, enabled, severity?, params?.
     * @param iterable<array> $rows
     */
    public function apply(iterable $rows): self
    {
        foreach ($rows as $r) {
            $code = (string) ($r['code'] ?? '');
            if (!isset($this->rules[$code])) {
                continue; // قاعدة مجهولة (اتشالت من الكود) — تتجاهل
            }
            if (array_key_exists('enabled', $r) && $r['enabled'] !== null) {
                $this->rules[$code]['enabled'] = (bool) $r['enabled'];
            }
            if (!empty($r['severity']) && in_array($r['severity'], self::SEVERITIES, true)) {
                $this->rules[$code]['severity'] = $r['severity'];
            }
            if (!empty($r['params']) && is_array($r['params'])) {
                $this->rules[$code]['params'] = array_replace($this->rules[$code]['params'], $r['params']);
            }
        }
        return $this;
    }

    public function enabled(string $code): bool
    {
        return $this->rules[$code]['enabled'] ?? false;
    }

    public function severity(string $code): string
    {
        return $this->rules[$code]['severity'] ?? 'info';
    }

    public function param(string $code, string $key, $default = null)
    {
        return $this->rules[$code]['params'][$key] ?? $default;
    }

    public function toArray(): array
    {
        $out = [];
        foreach ($this->rules as $code => $r) {
            $out[] = $r + ['code' => $code, 'default' => self::DEFAULTS[$code]['enabled'], 'label_ar' => self::DEFAULTS[$code]['ar'], 'label_en' => self::DEFAULTS[$code]['en']];
        }
        return $out;
    }
}
