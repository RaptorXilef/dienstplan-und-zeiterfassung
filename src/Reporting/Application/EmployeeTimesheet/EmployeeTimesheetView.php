<?php

declare(strict_types=1);

namespace App\Reporting\Application\EmployeeTimesheet;

use App\Contracts\Facility\OvertimeCalculationSource;
use App\Reporting\Application\Signature\TimesheetSignatureSummaryView;

final readonly class EmployeeTimesheetView
{
    /**
     * @param list<TimesheetDayView>                       $days
     * @param list<array{id: string, displayName: string}> $selectableStaff
     * @param list<int>                                    $availableYears
     * @param list<TimesheetOvertimeCreditView>            $overtimeCredits
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public bool $workspaceLoaded,
        public bool $isDirty,
        public string $staffId,
        public string $staffDisplayName,
        public ?string $personnelNumber,
        public ?string $areaName,
        public int $year,
        public int $month,
        public string $monthName,
        public bool $isCompletedMonth,
        public string $documentTitle,
        public string $referenceDateIso,
        public int $carryoverFromPreviousMonthMinutes,
        public string $carryoverFromPreviousMonthFormatted,
        public float $carryoverFromPreviousMonthDecimal,
        public ?int $closingOvertimeMinutes,
        public ?string $closingOvertimeFormatted,
        public ?float $closingOvertimeDecimal,
        public bool $showSignatures,
        public ?string $verificationStatement,
        public int $totalTargetMinutes,
        public string $totalTargetFormatted,
        public float $totalTargetDecimal,
        public int $totalNetMinutes,
        public string $totalNetFormatted,
        public float $totalNetDecimal,
        public int $totalBreakMinutes,
        public bool $canEditRemarks,
        public array $days,
        public array $selectableStaff,
        public int $previousYear,
        public int $previousMonth,
        public int $nextYear,
        public int $nextMonth,
        public OvertimeCalculationSource $overtimeCalculationSource = OvertimeCalculationSource::Schedule,
        public bool $usesTrackedTime = false,
        public bool $canEditEmployeeRemarks = false,
        public array $availableYears = [],
        public array $overtimeCredits = [],
        public int $totalOvertimeCreditMinutes = 0,
        public string $totalOvertimeCreditFormatted = '+00:00',
        public float $totalOvertimeCreditDecimal = 0.0,
        public int $totalDeltaMinutes = 0,
        public string $totalDeltaFormatted = '00:00',
        public string $latestRunningOvertimeFormatted = '00:00',
        public float $latestRunningOvertimeDecimal = 0.0,
        public string $printDensity = 'normal',
        public int $openPastPunchCount = 0,
        public bool $isOwnTimesheet = false,
        public ?TimesheetSignatureSummaryView $signatureSummary = null,
        public bool $hasUnpublishedDraftsInMonth = false,
        public int $tailBoundaryDeltaMinutes = 0,
        public ?string $tailBoundaryDeltaFormatted = null,
        public ?string $tailBoundaryIsoWeekLabel = null,
    ) {
    }

    public function withSignatureSummary(?TimesheetSignatureSummaryView $signatureSummary): self
    {
        return new self(
            facilityId: $this->facilityId,
            facilityName: $this->facilityName,
            workspaceLoaded: $this->workspaceLoaded,
            isDirty: $this->isDirty,
            staffId: $this->staffId,
            staffDisplayName: $this->staffDisplayName,
            personnelNumber: $this->personnelNumber,
            areaName: $this->areaName,
            year: $this->year,
            month: $this->month,
            monthName: $this->monthName,
            isCompletedMonth: $this->isCompletedMonth,
            documentTitle: $this->documentTitle,
            referenceDateIso: $this->referenceDateIso,
            carryoverFromPreviousMonthMinutes: $this->carryoverFromPreviousMonthMinutes,
            carryoverFromPreviousMonthFormatted: $this->carryoverFromPreviousMonthFormatted,
            carryoverFromPreviousMonthDecimal: $this->carryoverFromPreviousMonthDecimal,
            closingOvertimeMinutes: $this->closingOvertimeMinutes,
            closingOvertimeFormatted: $this->closingOvertimeFormatted,
            closingOvertimeDecimal: $this->closingOvertimeDecimal,
            showSignatures: $this->showSignatures,
            verificationStatement: $this->verificationStatement,
            totalTargetMinutes: $this->totalTargetMinutes,
            totalTargetFormatted: $this->totalTargetFormatted,
            totalTargetDecimal: $this->totalTargetDecimal,
            totalNetMinutes: $this->totalNetMinutes,
            totalNetFormatted: $this->totalNetFormatted,
            totalNetDecimal: $this->totalNetDecimal,
            totalBreakMinutes: $this->totalBreakMinutes,
            canEditRemarks: $this->canEditRemarks,
            days: $this->days,
            selectableStaff: $this->selectableStaff,
            previousYear: $this->previousYear,
            previousMonth: $this->previousMonth,
            nextYear: $this->nextYear,
            nextMonth: $this->nextMonth,
            overtimeCalculationSource: $this->overtimeCalculationSource,
            usesTrackedTime: $this->usesTrackedTime,
            canEditEmployeeRemarks: $this->canEditEmployeeRemarks,
            availableYears: $this->availableYears,
            overtimeCredits: $this->overtimeCredits,
            totalOvertimeCreditMinutes: $this->totalOvertimeCreditMinutes,
            totalOvertimeCreditFormatted: $this->totalOvertimeCreditFormatted,
            totalOvertimeCreditDecimal: $this->totalOvertimeCreditDecimal,
            totalDeltaMinutes: $this->totalDeltaMinutes,
            totalDeltaFormatted: $this->totalDeltaFormatted,
            latestRunningOvertimeFormatted: $this->latestRunningOvertimeFormatted,
            latestRunningOvertimeDecimal: $this->latestRunningOvertimeDecimal,
            printDensity: $this->printDensity,
            openPastPunchCount: $this->openPastPunchCount,
            isOwnTimesheet: $this->isOwnTimesheet,
            signatureSummary: $signatureSummary,
            hasUnpublishedDraftsInMonth: $this->hasUnpublishedDraftsInMonth,
            tailBoundaryDeltaMinutes: $this->tailBoundaryDeltaMinutes,
            tailBoundaryDeltaFormatted: $this->tailBoundaryDeltaFormatted,
            tailBoundaryIsoWeekLabel: $this->tailBoundaryIsoWeekLabel,
        );
    }
}
