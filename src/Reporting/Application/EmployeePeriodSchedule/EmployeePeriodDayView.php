<?php

declare(strict_types=1);

namespace App\Reporting\Application\EmployeePeriodSchedule;

final readonly class EmployeePeriodDayView
{
    public function __construct(
        public string $isoDate,
        public string $dateLabel,
        public string $weekdayShort,
        public int $dayOfWeek,
        public ?string $block1Formatted,
        public ?string $block2Formatted,
        public string $note,
        public int $breakMinutes,
        public int $netMinutes,
        public string $netFormatted,
        public bool $hasEntry,
    ) {
    }
}
