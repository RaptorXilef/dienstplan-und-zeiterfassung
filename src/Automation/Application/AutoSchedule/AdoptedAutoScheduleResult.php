<?php

declare(strict_types=1);

namespace App\Automation\Application\AutoSchedule;

final readonly class AdoptedAutoScheduleResult
{
    public function __construct(
        public int $planningYear,
        public int $fromWeek,
        public int $toWeek,
        public int $assignedShifts,
        public int $preservedAbsences,
        public int $preservedExistingShifts,
    ) {
    }
}
