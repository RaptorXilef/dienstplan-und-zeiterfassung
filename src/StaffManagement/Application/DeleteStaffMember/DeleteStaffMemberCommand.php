<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\DeleteStaffMember;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class DeleteStaffMemberCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public StaffId $staffId,
    ) {
    }
}
