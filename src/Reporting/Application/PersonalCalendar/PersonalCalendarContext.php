<?php

declare(strict_types=1);

namespace App\Reporting\Application\PersonalCalendar;

use App\Contracts\AbsenceRequests\ApprovedAbsenceBadge;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Workspace\DayEventRecord;
use App\Reporting\Application\Projection\EmployeeAnnualProjection;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;

final readonly class PersonalCalendarContext
{
    /**
     * @param list<int>                                    $availableYears
     * @param list<array{id: string, displayName: string}> $selectableStaff
     * @param array<string, ApprovedAbsenceBadge>          $approvedAbsencesByDate
     * @param array<string, list<DayEventRecord>>          $extraOwnEventsByDate
     */
    public function __construct(
        public FacilitySummary $facility,
        public bool $workspaceLoaded,
        public string $staffId,
        public string $staffDisplayName,
        public ?string $areaName,
        public ?string $flextimeModeLabel,
        public int $year,
        public array $availableYears,
        public \DateTimeImmutable $today,
        public bool $isOwnCalendar,
        public bool $canSwitchStaff,
        public array $selectableStaff,
        public bool $canViewTimesheet,
        public bool $canAccessAbsenceRequests,
        public bool $timeTrackingEnabled,
        public bool $publishedOnly,
        public ?EmployeeAnnualProjection $employeeProjection,
        public AbsenceCodeCatalog $absenceCatalog,
        public array $approvedAbsencesByDate,
        public array $extraOwnEventsByDate,
    ) {
    }
}
