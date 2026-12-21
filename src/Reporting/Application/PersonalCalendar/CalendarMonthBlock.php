<?php

declare(strict_types=1);

namespace App\Reporting\Application\PersonalCalendar;

final readonly class CalendarMonthBlock
{
    /**
     * @param list<CalendarDayCellView> $days
     */
    public function __construct(
        public int $year,
        public int $month,
        public string $monthName,
        public string $monthShortName,
        public int $leadingEmptyCells,
        public array $days,
        public int $workedDays,
        public int $remoteDays,
        public int $absenceDays,
        public int $eventDays,
    ) {
    }
}
