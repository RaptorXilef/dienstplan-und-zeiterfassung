<?php

declare(strict_types=1);

namespace App\Contracts\Automation;

use App\Contracts\Workspace\WeekScheduleRecord;

final readonly class AutoScheduleFillResult
{
    /**
     * @param list<string> $diagnosticMessages
     * @param list<string> $infoNotes
     */
    public function __construct(
        public WeekScheduleRecord $filledWeek,
        public int $assignedShiftsCount,
        public int $preservedManualShiftsCount,
        public int $preservedAbsencesCount,
        public array $diagnosticMessages = [],
        public array $infoNotes = [],
    ) {
    }
}
