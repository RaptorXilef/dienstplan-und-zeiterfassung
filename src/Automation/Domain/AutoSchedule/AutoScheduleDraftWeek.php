<?php

declare(strict_types=1);

namespace App\Automation\Domain\AutoSchedule;

use App\Contracts\Automation\WeekCoverageReport;
use App\Contracts\Workspace\WeekScheduleRecord;

final readonly class AutoScheduleDraftWeek
{
    /**
     * @param list<string> $notes
     */
    public function __construct(
        public int $weekNumber,
        public WeekScheduleRecord $schedule,
        public WeekCoverageReport $coverageReport,
        public int $assignedShifts,
        public int $preservedAbsences,
        public int $preservedExistingShifts,
        public array $notes = [],
    ) {
    }
}
