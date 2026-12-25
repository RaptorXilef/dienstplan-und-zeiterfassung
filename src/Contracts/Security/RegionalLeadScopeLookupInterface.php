<?php

declare(strict_types=1);

namespace App\Contracts\Security;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;

interface RegionalLeadScopeLookupInterface
{
    /**
     * @return list<FacilityId>
     */
    public function findAssignedFacilityIds(UserId $userId): array;

    public function isFacilityAssigned(UserId $userId, FacilityId $facilityId): bool;

    /**
     * Batch lookup for user-list views.
     *
     * @param list<UserId> $userIds
     *
     * @return array<string, list<FacilityId>> Map of userId string -> list of assigned FacilityIds
     */
    public function findAssignedFacilityIdsByUserIds(array $userIds): array;
}
