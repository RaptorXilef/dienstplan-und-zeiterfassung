<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\SaveWeekSchedule;

final readonly class DayEventInput
{
    public function __construct(
        public ?string $id,
        public ?string $templateId,
        public string $code,
        public string $title,
        public ?string $startTime = null,
        public ?string $endTime = null,
        public bool $countsInGroupCoverage = false,
        public ?string $targetAreaId = null,
        public ?string $note = null,
        public ?string $privateNote = null,
        public bool $enteredByEmployee = false,
        public ?string $createdByDisplayName = null,
    ) {
    }
}
