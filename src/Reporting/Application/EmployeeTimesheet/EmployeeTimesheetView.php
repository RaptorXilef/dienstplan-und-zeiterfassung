<?php

declare(strict_types=1);

namespace App\Reporting\Application\EmployeeTimesheet;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\OvertimeCalculationSource;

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
        public FacilityStorageMode $storageMode,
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
    ) {
    }
}
