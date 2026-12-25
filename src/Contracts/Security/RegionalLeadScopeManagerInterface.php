<?php

declare(strict_types=1);

namespace App\Contracts\Security;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;

interface RegionalLeadScopeManagerInterface
{
    /**
     * Replaces all assigned facilities for the given regional-lead user.
     *
     * @param list<FacilityId> $facilityIds
     */
    public function replaceAssignedFacilities(UserId $userId, array $facilityIds): void;

    /**
     * Idempotently assigns a single facility to the given regional-lead user.
     */
    public function assignFacility(UserId $userId, FacilityId $facilityId): void;

    /**
     * Removes all regional facility assignments for the given user.
     *
     * @return int Number of deleted assignment rows
     */
    public function clearAssignedFacilities(UserId $userId): int;
}
