<?php

declare(strict_types=1);

namespace App\Reporting\Application\EmployeeTimesheet;

final readonly class BulkMonthlyTimesheetView
{
    /**
     * @param list<array{id: string, name: string}> $areas
     * @param list<int>                             $availableYears
     * @param list<EmployeeTimesheetView>           $timesheets
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public bool $workspaceLoaded,
        public bool $isDirty,
        public int $year,
        public int $month,
        public string $monthName,
        public bool $isCompletedMonth,
        public string $documentTitle,
        public bool $usesTrackedTime,
        public ?string $selectedAreaId,
        public ?string $selectedAreaName,
        public array $areas,
        public array $availableYears,
        public int $previousYear,
        public int $previousMonth,
        public int $nextYear,
        public int $nextMonth,
        public array $timesheets,
        public bool $canViewSignatureCounts = false,
        public int $signedSignatureCount = 0,
        public int $changedSignatureCount = 0,
        public int $unsignedSignatureCount = 0,
        public bool $hasUnpublishedDraftsInMonth = false,
    ) {
    }
}
