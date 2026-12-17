<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\FillRemainingWeekSchedule;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\ShiftPlanning\Application\SaveWeekSchedule\EmployeeWeekInput;

final readonly class FillRemainingWeekScheduleQuery
{
    /**
     * @param array<int, string>|null $facilityDayNotices
     * @param list<EmployeeWeekInput> $employeeRows
     */
    public function __construct(
        public FacilityId $facilityId,
        public int $year,
        public int $weekNumber,
        public AuthenticatedActorInterface $actor,
        public ?array $facilityDayNotices = null,
        public array $employeeRows = [],
        public ?AreaId $filterAreaId = null,
        public ?int $requestedDetailLevel = null,
        public bool $includeWeekend = false,
        public bool $requestedShowWeekend = false,
    ) {
    }
}
