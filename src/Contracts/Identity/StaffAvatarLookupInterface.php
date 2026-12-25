<?php

declare(strict_types=1);

namespace App\Contracts\Identity;

use App\SharedKernel\Domain\FacilityId;

interface StaffAvatarLookupInterface
{
    /**
     * Resolves avatar metadata for linked active user accounts in the given facilities.
     *
     * @param list<FacilityId> $facilityIds
     *
     * @return array<string, StaffAvatarEntry> Map keyed by staffId string
     */
    public function findByFacilityIds(array $facilityIds, bool $includeDataUri = false): array;
}
