<?php

declare(strict_types=1);

namespace App\Contracts\Automation;

use App\Contracts\Workspace\WeekScheduleRecord;

final readonly class AutoScheduleFillResult
{
    /**
     * @param list<string> $diagnosticMessages
     */
    public function __construct(
        public WeekScheduleRecord $filledWeek,
        public WeekCoverageReport $coverageReport,
        public int $assignedShiftsCount,
        public int $preservedManualShiftsCount,
        public int $preservedAbsencesCount,
        public array $diagnosticMessages = [],
    ) {
    }
}
