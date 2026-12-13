<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\SaveWeekSchedule;

use App\ShiftPlanning\Application\View\WeekScheduleView;

final readonly class SaveWeekScheduleResult
{
    public function __construct(
        public WeekScheduleView $schedule,
        public bool $isDirty,
    ) {
    }
}
