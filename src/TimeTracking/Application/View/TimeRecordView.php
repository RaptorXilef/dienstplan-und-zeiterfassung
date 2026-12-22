<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\View;

use App\SharedKernel\Domain\Timeline\DayWorkTimelineView;
use App\SharedKernel\Domain\WorkLocation;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;

final readonly class TimeRecordView
{
    /**
     * @param list<TimeRecordRevisionView>                                                                       $revisions
     * @param list<array{index: int, start: string, end: string, workLocation: WorkLocation, endsNextDay: bool}> $segmentsDetail
     */
    public function __construct(
        public string $id,
        public string $staffId,
        public string $staffDisplayName,
        public ?string $areaId,
        public ?string $areaName,
        public string $workDateIso,
        public string $workDateLabel,
        public PunchSessionStatus $status,
        public string $segmentsSummary,
        public ?string $block1Start,
        public ?string $block1End,
        public ?string $block2Start,
        public ?string $block2End,
        public int $stampedBreakMinutes,
        public int $effectiveBreakMinutes,
        public int $statutoryBreakTopUpMinutes,
        public int $grossMinutes,
        public string $grossFormatted,
        public int $netMinutes,
        public string $netFormatted,
        public bool $wasRetroactivelyEdited,
        public TimeEntryConfirmationStatus $confirmationStatus,
        public ?string $employeeDisputeNote,
        public ?string $confirmedAtFormatted,
        public ?string $activeSinceIso,
        public bool $canEdit,
        public bool $canRespond,
        public array $revisions,
        public string $physicalSegmentsSummary = '-',
        public bool $hasPhysicalDeviation = false,
        public int $rawStampedBreakMinutes = 0,
        public int $appliedBreakGraceMinutes = 0,
        public ?string $plannedShiftSummary = null,
        public ?string $billingStartChoice = null,
        public ?string $billingEndChoice = null,
        public bool $spontaneousOvertimeWithoutBreak = false,
        public ?string $spontaneousOvertimeReason = null,
        public int $spontaneousOvertimeMinutes = 0,
        public bool $statutoryBreakWarningTriggered = false,
        public ?string $earlyStartReason = null,
        public int $earlyStartMinutes = 0,
        public bool $hasSameDaySelfAdjustment = false,
        public WorkLocation $block1WorkLocation = WorkLocation::OnSite,
        public ?WorkLocation $block2WorkLocation = null,
        public bool $hasRemoteWork = false,
        public int $remoteWorkMinutes = 0,
        public array $segmentsDetail = [],
        public ?DayWorkTimelineView $dayTimeline = null,
        public bool $block1EndsNextDay = false,
        public bool $block2EndsNextDay = false,
    ) {
    }
}
