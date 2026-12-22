<?php

declare(strict_types=1);

namespace App\Reporting\Application\Projection;

use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\SharedKernel\Domain\Minutes;
use App\ShiftPlanning\Domain\AbsenceCategory;

final readonly class ProjectedDay
{
    /**
     * @param list<ShiftBlockRecord> $additionalBlocks
     * @param list<ShiftBlockRecord> $plannedAdditionalBlocks
     * @param list<ShiftBlockRecord> $trackedBlocks
     * @param list<string>           $trackedBlockWorkLocations
     * @param list<ShiftBlockRecord> $trackedBreakBlocks
     * @param list<DayEventRecord>   $dayEvents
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
        public ?ShiftBlockRecord $plannedBlock1 = null,
        public ?ShiftBlockRecord $plannedBlock2 = null,
        public array $plannedAdditionalBlocks = [],
        public array $trackedBlocks = [],
        public array $trackedBlockWorkLocations = [],
        public array $trackedBreakBlocks = [],
        public bool $isFlextimeDay = false,
        public ?string $flextimeLabel = null,
        public array $dayEvents = [],
        public bool $isActiveDay = true,
        public ?string $inactiveReason = null,
        public int $plannedDailyTargetNetMinutes = 0,
        public bool $isUnpunchedPastWorkday = false,
        public bool $continuesNextDay = false,
        public bool $continuesFromPreviousDay = false,
    ) {
    }
}
