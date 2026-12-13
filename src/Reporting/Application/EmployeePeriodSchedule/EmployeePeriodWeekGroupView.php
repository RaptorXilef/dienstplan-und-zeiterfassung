<?php

declare(strict_types=1);

namespace App\Reporting\Application\EmployeePeriodSchedule;

final readonly class EmployeePeriodWeekGroupView
{
    /**
     * @param list<EmployeePeriodDayView> $days
     */
    public function __construct(
        public int $isoYear,
        public int $weekNumber,
        public string $weekRangeLabel,
        public array $days,
        public int $weeklyBreakMinutes,
        public int $weeklyNetMinutes,
        public string $weeklyNetFormatted,
    ) {
    }
}
