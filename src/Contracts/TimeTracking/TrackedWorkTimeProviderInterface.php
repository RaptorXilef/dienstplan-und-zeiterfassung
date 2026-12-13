<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

use App\SharedKernel\Domain\FacilityId;

interface TrackedWorkTimeProviderInterface
{
    /**
     * Returns checked-out tracked day summaries for a facility and calendar year,
     * keyed by staffId string -> ISO date string (YYYY-MM-DD).
     *
     * @return array<string, array<string, TrackedDaySummary>>
     */
    public function findConfirmedOrActiveForYear(FacilityId $facilityId, int $year): array;
}
