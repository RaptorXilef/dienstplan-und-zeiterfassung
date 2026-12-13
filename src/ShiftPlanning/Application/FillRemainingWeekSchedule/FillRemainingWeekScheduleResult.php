<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\FillRemainingWeekSchedule;

use App\ShiftPlanning\Application\View\WeekScheduleView;

final readonly class FillRemainingWeekScheduleResult
{
    /**
     * @param list<string> $diagnosticMessages
     */
    public function __construct(
        public WeekScheduleView $schedule,
        public int $assignedShiftsCount,
        public int $preservedManualShiftsCount,
        public int $preservedAbsencesCount,
        public array $diagnosticMessages,
        public string $summaryMessage,
    ) {
    }
}
