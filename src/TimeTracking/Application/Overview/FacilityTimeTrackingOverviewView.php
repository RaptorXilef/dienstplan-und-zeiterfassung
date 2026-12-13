<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\Overview;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\TimeTracking\Application\View\TimeRecordView;

final readonly class FacilityTimeTrackingOverviewView
{
    /**
     * @param list<TimeRecordView>                                            $records
     * @param list<array{id: string, name: string}>                           $availableAreas
     * @param list<array{id: string, displayName: string, areaName: ?string}> $editableStaffOptions
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public FacilityStorageMode $storageMode,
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
    ) {
    }
}
