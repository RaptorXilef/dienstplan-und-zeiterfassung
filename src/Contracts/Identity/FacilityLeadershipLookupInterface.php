<?php

declare(strict_types=1);

namespace App\Contracts\Identity;

use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;

interface FacilityLeadershipLookupInterface
{
    /**
     * @param list<FacilityId> $facilityIds
     *
     * @return array<string, list<FacilityLeadContactSummary>> Keyed by facilityId string
     */
    public function findFacilityLeadsByFacilityIds(array $facilityIds): array;

    /**
     * @return list<RegionalLeadSummary>
     */
    public function findRegionalLeadsByCarrierId(CarrierId $carrierId): array;
}
