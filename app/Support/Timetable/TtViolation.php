<?php

namespace App\Support\Timetable;

/** مخالفة قاعدة: severity = block | warn | info. acknowledged = المدير أكّد تجاهلها (بتنزل لـ info ومبتمنعش النشر). */
final class TtViolation
{
    public const RANK = ['block' => 0, 'warn' => 1, 'info' => 2];

    /** @param array<int,string> $sessionIds */
    public function __construct(
        public string $rule,
        public string $severity,
        public array $sessionIds,
        public string $ar,
        public string $en,
        public array $meta = [],
        public bool $acknowledged = false,
    ) {
        sort($this->sessionIds, SORT_STRING);
    }

    /** بصمة ثابتة للمخالفة (القاعدة + الحصص + مفتاح اختياري) — بتتستخدم للمقارنة قبل/بعد التغيير. */
    public function fingerprint(): string
    {
        return $this->rule . '|' . implode(',', $this->sessionIds) . '|' . (string) ($this->meta['fp'] ?? '');
    }

    public function involves(string $id): bool
    {
        return in_array($id, $this->sessionIds, true);
    }

    public function message(string $l): string
    {
        return $l === 'en' ? $this->en : $this->ar;
    }

    public function toArray(): array
    {
        $meta = $this->meta;
        unset($meta['fp']);
        return [
            'rule' => $this->rule, 'severity' => $this->severity, 'session_ids' => $this->sessionIds,
            'message_ar' => $this->ar, 'message_en' => $this->en, 'meta' => $meta, 'acknowledged' => $this->acknowledged,
            'fingerprint' => $this->fingerprint(),
        ];
    }
}
