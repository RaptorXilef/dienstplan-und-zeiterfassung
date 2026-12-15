<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\SaveWeekSchedule;

final readonly class DayScheduleInput
{
    /**
     * @param ?list<DayEventInput>                      $dayEvents              Null preserves persisted events; an array replaces them
     * @param list<array{start: ?string, end: ?string}> $additionalBlocks
     * @param list<array{start: ?string, end: ?string}> $actualAdditionalBlocks
     */
    public function __construct(
        public int $dayOfWeek,
        public ?string $block1Start = null,
        public ?string $block1End = null,
        public ?string $block2Start = null,
        public ?string $block2End = null,
        public ?string $dayNote = null,
        public int $manualBreakCorrectionMinutes = 0,
        public float $manualOvertimeCorrectionDecimal = 0.0,
        public int $manualOvertimeCorrectionMinutes = 0,
        public ?float $weeklyHoursOverride = null,
        public ?string $actualBlock1Start = null,
        public ?string $actualBlock1End = null,
        public ?string $actualBlock2Start = null,
        public ?string $actualBlock2End = null,
        public ?int $actualBreakCorrectionMinutes = null,
        public ?string $actualCorrectionReason = null,
        public ?array $dayEvents = null,
        public array $additionalBlocks = [],
        public array $actualAdditionalBlocks = [],
        public ?string $timesheetRemarkOverride = null,
        public bool $hasTimesheetRemarkOverride = false,
    ) {
    }
}
