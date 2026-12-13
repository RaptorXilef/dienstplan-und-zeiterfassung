<?php

declare(strict_types=1);

namespace App\Reporting\Application\Projection;

use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\StaffId;

final readonly class WorkspaceAnnualProjection
{
    /**
     * @param array<string, EmployeeAnnualProjection> $employeesByStaffId
     * @param array<string, FacilityAreaSummary>      $areasById
     */
    public function __construct(
        public int $planningYear,
        public int $weeksInYear,
        public array $employeesByStaffId,
        public array $areasById,
    ) {
    }

    public function findEmployee(StaffId $staffId): ?EmployeeAnnualProjection
    {
        return $this->employeesByStaffId[$staffId->toString()] ?? null;
    }

    /**
     * @return list<EmployeeAnnualProjection>
     */
    public function allEmployees(): array
    {
        return array_values($this->employeesByStaffId);
    }

    /**
     * @return list<StaffMemberRecord>
     */
    public function allStaffMembers(): array
    {
        return array_map(
            static fn (EmployeeAnnualProjection $employee): StaffMemberRecord => $employee->staff,
            $this->allEmployees(),
        );
    }
}
