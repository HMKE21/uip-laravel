<?php

namespace App\Support\Timetable;

/** قاعة (قيمة نقية). kind: lecture_hall | classroom | lab | computer_lab | studio | other. */
final class TtRoom
{
    public const KINDS = ['lecture_hall', 'classroom', 'lab', 'computer_lab', 'studio', 'other'];

    public function __construct(
        public int $id,
        public string $code,
        public string $name = '',
        public ?int $buildingId = null,
        public string $kind = 'classroom',
        public int $capacity = 0,
        public bool $active = true,
        public ?int $facultyId = null,
        public array $features = [],
    ) {
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id, 'code' => $this->code, 'name' => $this->name, 'building_id' => $this->buildingId,
            'kind' => $this->kind, 'capacity' => $this->capacity, 'active' => $this->active,
            'faculty_id' => $this->facultyId, 'features' => $this->features,
        ];
    }
}
