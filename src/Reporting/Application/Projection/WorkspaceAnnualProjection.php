<?php

declare(strict_types=1);

namespace App\Reporting\Application\Projection;

use App\SharedKernel\Domain\StaffId;

final readonly class WorkspaceAnnualProjection
{
    /**
     * @param array<string, EmployeeAnnualProjection> $employeesByStaffId
     */
    public function __construct(
        public int $weeksInYear,
        public array $employeesByStaffId,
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
}
