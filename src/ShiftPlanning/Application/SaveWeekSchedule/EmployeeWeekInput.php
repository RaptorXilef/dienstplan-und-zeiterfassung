<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\SaveWeekSchedule;

use App\SharedKernel\Domain\StaffId;

final readonly class EmployeeWeekInput
{
    /**
     * @param array<int, DayScheduleInput> $days
     */
    public function __construct(
        public StaffId $staffId,
        public array $days = [],
        public ?int $weeklyWorkDaysOverride = null,
        public bool $extraRowVisible = false,
    ) {
    }
}
