<?php

namespace App\Support\Timetable;

/**
 * حصة في نموذج الجدول (قيمة نقية — مفيهاش DB). كل الأوقات بالدقايق من منتصف الليل، واليوم ISO (1=الاثنين … 7=الأحد).
 * id: "s123" لحصة حية، "n1" لحصة جديدة في مسودة، "a1" لحصة مولّدة من الجدولة التلقائية.
 */
final class TtSession
{
    public const KINDS = ['lecture', 'section', 'lab', 'tutorial'];

    /**
     * @param array<int,string> $acks ثوابت قواعد المدير أكّد تجاهلها لهذه الحصة (مثلًا cohort_conflict لمادتين اختياريتين)
     * @param ?string $joint معرّف دمج: حصص بنفس القيمة مسموح تتشارك القاعة/الدكتور (محاضرة مشتركة لقسمين)
     */
    public function __construct(
        public string $id,
        public int $courseId,
        public ?int $groupId = null,
        public ?string $groupKey = null,
        public string $kind = 'lecture',
        public int $day = 1,
        public int $start = 0,
        public int $end = 0,
        public ?int $roomId = null,
        public ?string $roomText = null,
        public ?int $staffId = null,
        public ?string $from = null,
        public ?string $to = null,
        public array $acks = [],
        public ?string $joint = null,
        public int $size = 0,
        public ?int $facultyId = null,
        public ?int $departmentId = null,
        public ?int $year = null,
        public ?int $semester = null,
        public string $label = '',
    ) {
    }

    // ------------------------------------------------------------------ time helpers

    /** "HH:MM[:SS]" → دقايق. قيمة غير صالحة = 0. */
    public static function minutes(?string $hm): int
    {
        if ($hm === null || !preg_match('/^(\d{1,2}):(\d{2})/', trim($hm), $m)) {
            return 0;
        }
        return ((int) $m[1]) * 60 + (int) $m[2];
    }

    public static function hm(int $min): string
    {
        $min = max(0, $min);
        return sprintf('%02d:%02d', intdiv($min, 60) % 24, $min % 60);
    }

    public static function normRoom(?string $r): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $r)));
    }

    // ------------------------------------------------------------------ derived

    public function duration(): int
    {
        return max(0, $this->end - $this->start);
    }

    public function range(): string
    {
        return self::hm($this->start) . '–' . self::hm($this->end);
    }

    /** هوية القاعة: القاعة الحقيقية لو موجودة، وإلا اسم القاعة النصي القديم (توافق مع الحصص اللي قبل القاعات). */
    public function roomKey(): ?string
    {
        if ($this->roomId) {
            return 'r' . $this->roomId;
        }
        $t = self::normRoom($this->roomText);
        return $t !== '' ? 't:' . $t : null;
    }

    /** الدفعة: كلية:فرقة:فصل — null لو أي واحد منهم مجهول (مفيش تحقق دفعة وقتها). */
    public function cohortKey(): ?string
    {
        return ($this->facultyId && $this->year && $this->semester) ? "{$this->facultyId}:{$this->year}:{$this->semester}" : null;
    }

    public function acked(string $rule): bool
    {
        return in_array($rule, $this->acks, true);
    }

    public function sharesJoint(self $o): bool
    {
        return $this->joint !== null && $this->joint !== '' && $this->joint === $o->joint;
    }

    /** مجموعتين متوافقتين = ممكن نفس الطالب يكون في الاتنين (مجموعة فاضية = كل المجموعات). */
    public function groupCompatible(self $o): bool
    {
        return $this->groupKey === null || $o->groupKey === null || $this->groupKey === $o->groupKey;
    }

    public function departmentCompatible(self $o): bool
    {
        return !$this->departmentId || !$o->departmentId || $this->departmentId === $o->departmentId;
    }

    /** تداخل حصتين: نفس اليوم + وقت + تواريخ (null = مفتوح). */
    public function overlaps(self $o): bool
    {
        if ($this->day !== $o->day || !($this->start < $o->end && $this->end > $o->start)) {
            return false;
        }
        return self::datesIntersect($this->from, $this->to, $o->from, $o->to);
    }

    public static function datesIntersect(?string $aFrom, ?string $aTo, ?string $bFrom, ?string $bTo): bool
    {
        $aF = $aFrom ?: '0000-01-01';
        $aT = $aTo ?: '9999-12-31';
        $bF = $bFrom ?: '0000-01-01';
        $bT = $bTo ?: '9999-12-31';
        return $aF <= $bT && $bF <= $aT;
    }

    // ------------------------------------------------------------------ (de)serialise

    public function toArray(): array
    {
        return [
            'id' => $this->id, 'course_id' => $this->courseId, 'group_id' => $this->groupId, 'group_key' => $this->groupKey,
            'kind' => $this->kind, 'day' => $this->day, 'start' => self::hm($this->start), 'end' => self::hm($this->end),
            'room_id' => $this->roomId, 'room' => $this->roomText, 'staff_id' => $this->staffId,
            'from' => $this->from, 'to' => $this->to, 'acks' => $this->acks, 'joint' => $this->joint, 'size' => $this->size,
            'faculty_id' => $this->facultyId, 'department_id' => $this->departmentId, 'year' => $this->year, 'semester' => $this->semester,
            'label' => $this->label,
        ];
    }

    public static function fromArray(array $a): self
    {
        return new self(
            (string) ($a['id'] ?? ''),
            (int) ($a['course_id'] ?? 0),
            isset($a['group_id']) && $a['group_id'] !== '' ? (int) $a['group_id'] : null,
            isset($a['group_key']) && $a['group_key'] !== '' ? (string) $a['group_key'] : null,
            (string) ($a['kind'] ?? 'lecture'),
            (int) ($a['day'] ?? 1),
            is_int($a['start'] ?? null) ? $a['start'] : self::minutes((string) ($a['start'] ?? '00:00')),
            is_int($a['end'] ?? null) ? $a['end'] : self::minutes((string) ($a['end'] ?? '00:00')),
            isset($a['room_id']) && $a['room_id'] !== '' ? (int) $a['room_id'] : null,
            isset($a['room']) && $a['room'] !== '' ? (string) $a['room'] : null,
            isset($a['staff_id']) && $a['staff_id'] !== '' ? (int) $a['staff_id'] : null,
            !empty($a['from']) ? (string) $a['from'] : null,
            !empty($a['to']) ? (string) $a['to'] : null,
            array_values(array_map('strval', (array) ($a['acks'] ?? []))),
            isset($a['joint']) && $a['joint'] !== '' ? (string) $a['joint'] : null,
            (int) ($a['size'] ?? 0),
            isset($a['faculty_id']) && $a['faculty_id'] !== '' ? (int) $a['faculty_id'] : null,
            isset($a['department_id']) && $a['department_id'] !== '' ? (int) $a['department_id'] : null,
            isset($a['year']) && $a['year'] !== '' ? (int) $a['year'] : null,
            isset($a['semester']) && $a['semester'] !== '' ? (int) $a['semester'] : null,
            (string) ($a['label'] ?? ''),
        );
    }
}
