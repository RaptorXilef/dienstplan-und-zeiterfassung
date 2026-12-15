<?php

declare(strict_types=1);

namespace App\Reporting\Application\EmployeeTimesheet;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class UpdateEmployeeTimesheetRemarksCommand
{
    /**
     * @param array<string, string> $employeeNotesByIsoDate
     */
    public function __construct(
        public FacilityId $facilityId,
        public StaffId $staffId,
        public int $year,
        public int $month,
        public array $employeeNotesByIsoDate,
        public AuthenticatedActorInterface $actor,
    ) {
        if ($month < 1 || $month > 12) {
            throw new \InvalidArgumentException(sprintf('Monat muss zwischen 1 und 12 liegen, erhalten: %d.', $month));
        }
    }
}
