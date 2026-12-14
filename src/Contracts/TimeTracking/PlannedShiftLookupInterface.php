<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface PlannedShiftLookupInterface
{
    public function findForEmployeeOnDate(
        FacilityId $facilityId,
        StaffId $staffId,
        string $dateIso,
    ): ?PlannedShiftForDay;
}
