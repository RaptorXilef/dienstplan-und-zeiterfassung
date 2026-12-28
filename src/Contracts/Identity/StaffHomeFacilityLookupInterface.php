<?php

declare(strict_types=1);

namespace App\Contracts\Identity;

use App\SharedKernel\Domain\StaffId;

interface StaffHomeFacilityLookupInterface
{
    public function findByStaffId(StaffId $staffId): ?StaffHomeFacilityInfo;
}
