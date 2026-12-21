<?php

declare(strict_types=1);

namespace App\Reporting\Application\PersonalCalendar;

final readonly class CalendarWeekRowView
{
    /**
     * Always 7 entries (Mon..Sun); null represents empty padding cells outside the month.
     *
     * @param list<?CalendarDayCellView> $days
     */
    public function __construct(
        public int $isoYear,
        public int $isoWeek,
        public array $days,
    ) {
    }
}
