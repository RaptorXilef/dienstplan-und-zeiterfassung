<?php

declare(strict_types=1);

namespace App\Contracts\AbsenceRequests;

use App\SharedKernel\Domain\FacilityId;

interface MultiFacilityAbsenceRequestsSummaryInterface
{
    /**
     * @param list<FacilityId> $facilityIds
     *
     * @return array<string, FacilityAbsenceRequestsRollup> Keyed by facilityId string
     */
    public function summarizeForFacilities(array $facilityIds): array;
}
