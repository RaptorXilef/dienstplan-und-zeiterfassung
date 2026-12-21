<?php

declare(strict_types=1);

namespace App\Contracts\AbsenceRequests;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface RemoteWorkRequestStatusProviderInterface
{
    public function hasPendingRequest(FacilityId $facilityId, StaffId $staffId): bool;

    public function countPendingForFacility(FacilityId $facilityId): int;
}
