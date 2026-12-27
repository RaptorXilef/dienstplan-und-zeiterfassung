<?php

declare(strict_types=1);

namespace App\Contracts\ShiftPlanning;

use App\SharedKernel\Domain\FacilityId;

interface MultiFacilityShiftChangeSummaryInterface
{
    /**
     * @param list<FacilityId> $facilityIds
     *
     * @return array<string, int> Keyed by facilityId string
     */
    public function countOpenByFacilities(array $facilityIds): array;
}
