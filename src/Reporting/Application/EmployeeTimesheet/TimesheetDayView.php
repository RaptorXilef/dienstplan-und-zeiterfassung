<?php

declare(strict_types=1);

namespace App\Reporting\Application\EmployeeTimesheet;

final readonly class TimesheetDayView
{
    /**
     * @param list<array{start: string, end: string, label: string}>                 $additionalBlocks
     * @param list<array{start: string, end: string, label: string, isRemote: bool}> $workBlocks
     * @param list<string>                                                           $breakTimeRanges
     * @param list<array{formatted: string, reason: string}>                         $dayCredits
     */
    public function __construct(
        public int $dayOfMonth,
        public string $isoDate,
        public string $dateLabel,
        public string $weekdayShort,
        public bool $isWeekend,
        public bool $isFuture,
        public bool $hasEntry,
        public ?string $block1Start,
        public ?string $block1End,
        public ?string $block2Start,
        public ?string $block2End,
        public ?int $breakMinutes,
        public ?float $weeklyHoursReference,
        public ?int $targetMinutes,
        public ?string $targetFormatted,
        public ?float $targetDecimal,
        public ?int $netMinutes,
        public ?string $netFormatted,
        public ?float $netDecimal,
        public ?int $dailyDeltaMinutes,
        public ?string $dailyDeltaFormatted,
        public ?int $runningOvertimeMinutes,
        public ?string $runningOvertimeFormatted,
        public ?float $runningOvertimeDecimal,
        public string $remark,
        public ?string $remarkOverride,
        public string $expandedScheduleNote,
        public ?float $manualCorrectionDecimal,
        public int $manualCorrectionMinutes,
        public bool $trackedTimeUsed = false,
        public bool $wasRetroactivelyEdited = false,
        public ?string $trackedConfirmationStatus = null,
        public bool $actualCorrectionUsed = false,
        public ?string $plannedShiftLabel = null,
        public ?string $actualCorrectionReason = null,
        public ?string $physicalPresenceLabel = null,
        public ?string $spontaneousOvertimeReason = null,
        public array $additionalBlocks = [],
        public ?string $employeeNote = null,
        public bool $canEditEmployeeRemarks = false,
        public bool $hasRemoteWork = false,
        public int $remoteWorkMinutes = 0,
        public bool $isActiveDay = true,
        public ?string $inactiveReason = null,
        public string $rowTint = 'normal',
        public array $workBlocks = [],
        public array $breakTimeRanges = [],
        public bool $isAutoBreak = false,
        public ?string $manualCorrectionFormatted = null,
        public array $dayCredits = [],
        public bool $hasOpenPastPunch = false,
        public ?string $openPastPunchStartLabel = null,
        public bool $isUnpunchedPastWorkday = false,
        public bool $continuesNextDay = false,
        public bool $continuesFromPreviousDay = false,
        public bool $isAdjacentPeriodBoundaryDay = false,
    ) {
    }
}
