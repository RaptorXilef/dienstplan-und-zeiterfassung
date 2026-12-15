<?php

declare(strict_types=1);

namespace App\Contracts\Identity;

use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;

interface FacilityNotificationRecipientLookupInterface
{
    public function findUserIdForLinkedStaff(FacilityId $facilityId, StaffId $staffId): ?UserId;

    /**
     * Returns active ROLE_LEITUNG users of the facility plus active ROLE_PLANER
     * users of the facility whose allowedAreaIds is empty or contains $areaId.
     *
     * @return list<UserId>
     */
    public function findPlannerAndLeitungUserIds(FacilityId $facilityId, ?AreaId $areaId): array;
}
