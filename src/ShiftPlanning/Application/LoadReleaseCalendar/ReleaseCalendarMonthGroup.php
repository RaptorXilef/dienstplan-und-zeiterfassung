<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\LoadReleaseCalendar;

final readonly class ReleaseCalendarMonthGroup
{
    /**
     * @param list<ReleaseCalendarWeekItem> $weeks
     */
    public function __construct(
        public int $monthNumber,
        public string $monthName,
        public array $weeks,
    ) {
    }
}
