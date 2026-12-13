<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\ToggleStaffActive;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class ToggleStaffActiveCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public StaffId $staffId,
    ) {
    }
}
