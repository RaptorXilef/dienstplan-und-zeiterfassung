<?php

declare(strict_types=1);

namespace App\Contracts\Reporting;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface TimesheetSignaturePresenceLookupInterface
{
    public function hasAnySignatureForStaff(FacilityId $facilityId, StaffId $staffId): bool;
}
