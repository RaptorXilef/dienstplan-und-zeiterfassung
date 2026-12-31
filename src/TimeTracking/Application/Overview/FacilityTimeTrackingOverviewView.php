<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\Overview;

use App\Contracts\Facility\OvertimeCalculationSource;
use App\TimeTracking\Application\View\TimeRecordView;
use App\TimeTracking\Domain\ManagementTimeTrackingAlert;

final readonly class FacilityTimeTrackingOverviewView
{
    /**
     * @param list<TimeRecordView>                                            $records
     * @param list<array{id: string, name: string}>                           $availableAreas
     * @param list<array{id: string, displayName: string, areaName: ?string}> $editableStaffOptions
     * @param list<ManagementTimeTrackingAlert>                               $managementAlerts
     * @param list<ManagementTimeTrackingAlert>                               $acknowledgedManagementAlerts
     * @param list<TimeRecordView>                                            $openPastRecords
     * @param list<TimeRecordView>                                            $activeOvernightRecords
     * @param list<int>                                                       $availableYears
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public bool $timeTrackingEnabled,
        public OvertimeCalculationSource $overtimeCalculationSource,
        public int $year,
        public int $month,
        public string $monthLabel,
        public string $selectedMonthValue,
        public ?string $selectedAreaId,
        public string $statusFilter,
        public bool $canEditAny,
        public int $totalCount,
        public int $editedCount,
        public int $pendingCount,
        public int $disputedCount,
        public int $confirmedCount,
        public array $records,
        public array $availableAreas,
        public array $editableStaffOptions,
        public string $defaultEditDateIso,
        public array $managementAlerts = [],
        public int $alertWindowDays = 30,
        public int $breakWarningAlertThresholdCount = 3,
        public int $spontaneousOvertimeAlertThresholdMinutes = 120,
        public int $pendingRemoteWorkRequestCount = 0,
        public array $openPastRecords = [],
        public array $activeOvernightRecords = [],
        public int $presentCount = 0,
        public array $availableYears = [],
        public array $acknowledgedManagementAlerts = [],
        public int $acknowledgedAlertsCount = 0,
        public bool $showAcknowledgedAlerts = false,
    ) {
    }
}
