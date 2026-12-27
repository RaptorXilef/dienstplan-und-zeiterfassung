<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\FacilityId;

interface FacilityRollupStatsLookupInterface
{
    /**
     * @param list<FacilityId> $facilityIds
     *
     * @return array<string, FacilityRollupStats> Keyed by facilityId string
     */
    public function summarizeForFacilities(
        array $facilityIds,
        int $planningYear,
        int $currentIsoWeek,
        int $nextIsoWeek,
        int $nextIsoWeekYear,
    ): array;
}
