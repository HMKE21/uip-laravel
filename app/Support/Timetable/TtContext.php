<?php

namespace App\Support\Timetable;

/**
 * سياق التقييم: القواعد + القاعات + الفترات الممنوعة + أوقات الدكاترة. قيمة نقية (بتتبني من DB في الـ service).
 * blackouts: [{scope_type: university|faculty|room|staff, scope_id, label, day, start, end, from, to}] (start/end دقايق، null = اليوم كله)
 * availability: staffId => [{kind: unavailable|preferred, day, start, end, from, to}]
 */
final class TtContext
{
    /** @param array<int,TtRoom> $rooms */
    public function __construct(
        public TtRuleSet $rules,
        public array $rooms = [],
        public array $blackouts = [],
        public array $availability = [],
    ) {
    }

    public function room(?int $id): ?TtRoom
    {
        return $id ? ($this->rooms[$id] ?? null) : null;
    }
}
