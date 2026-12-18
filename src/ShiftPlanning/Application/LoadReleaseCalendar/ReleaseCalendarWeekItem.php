<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\LoadReleaseCalendar;

use App\ShiftPlanning\Domain\WeekPublicationStatus;

final readonly class ReleaseCalendarWeekItem
{
    public function __construct(
        public int $year,
        public int $weekNumber,
        public string $weekKey,
        public string $dateRangeLabel,
        public int $monthNumber,
        public string $monthName,
        public WeekPublicationStatus $status,
        public int $plannedShiftCount,
        public int $changedCellCount,
        public bool $hasWeekendEntries,
        public bool $isReleasable,
        public bool $isCurrentWeek,
        public ?string $publishedAtFormatted = null,
    ) {
    }
}
