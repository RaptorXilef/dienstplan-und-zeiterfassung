<?php

declare(strict_types=1);

namespace App\Contracts\AbsenceRequests;

use App\SharedKernel\Domain\FacilityId;

interface ApprovedAbsenceLookupInterface
{
    /**
     * Returns visual metadata badges for approved absence requests and recorded sick leaves overlapping [mondayIso..fridayIso].
     *
     * @return array<string, array<string, ApprovedAbsenceBadge>> keyed by staffId -> YYYY-MM-DD
     */
    public function findForWeek(
        FacilityId $facilityId,
        string $mondayIso,
        string $fridayIso,
        bool $includeWeekend = false,
    ): array;
}
