<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\SaveWeekSchedule;

final readonly class DayScheduleInput
{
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
    ) {
    }
}
