<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\ReorderStaffMembers;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class ReorderStaffMembersCommand
{
    /**
     * @param list<StaffId> $orderedStaffIds
     */
    public function __construct(
        public FacilityId $facilityId,
        public array $orderedStaffIds,
    ) {
    }
}
