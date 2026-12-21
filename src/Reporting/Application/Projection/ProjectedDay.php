<?php

declare(strict_types=1);

namespace App\Reporting\Application\Projection;

use App\Contracts\Workspace\ShiftBlockRecord;
use App\SharedKernel\Domain\Minutes;
use App\ShiftPlanning\Domain\AbsenceCategory;

final readonly class ProjectedDay
{
    /**
     * @param list<ShiftBlockRecord> $additionalBlocks
     */
    public function __construct(
        public \DateTimeImmutable $date,
        public string $isoDate,
        public int $isoYear,
        public int $weekNumber,
        public int $dayOfWeek,
        public ?ShiftBlockRecord $block1,
        public ?ShiftBlockRecord $block2,
        public ?string $rawDayNote,
        public ?string $facilityDayNotice,
        public ?string $timesheetRemarkOverride,
        public string $expandedScheduleNote,
        public string $resolvedTimesheetRemark,
        public int $breakMinutes,
        public float $weeklyHoursReference,
        public Minutes $effectiveDailyTarget,
        public Minutes $workedTime,
        public Minutes $netTime,
        public Minutes $manualCorrectionTime,
        public Minutes $dailyDelta,
        public ?AbsenceCategory $absenceCategory,
        public bool $hasAnyEntry,
        public bool $trackedTimeUsed = false,
        public bool $wasRetroactivelyEdited = false,
        public ?string $trackedConfirmationStatus = null,
        public bool $actualCorrectionUsed = false,
        public ?string $plannedShiftLabel = null,
        public ?string $actualCorrectionReason = null,
        public ?string $physicalPresenceLabel = null,
        public ?string $spontaneousOvertimeReason = null,
        public array $additionalBlocks = [],
        public ?string $employeeTimesheetNote = null,
        public bool $hasRemoteWork = false,
        public int $remoteWorkMinutes = 0,
    ) {
    }
}
