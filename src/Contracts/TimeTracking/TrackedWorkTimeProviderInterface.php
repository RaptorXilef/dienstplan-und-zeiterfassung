<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

use App\SharedKernel\Domain\FacilityId;

interface TrackedWorkTimeProviderInterface
{
    /**
     * Returns checked-out tracked day summaries for a facility within an inclusive date range
     * (including overnight spillover slices from the preceding evening),
     * keyed by staffId string -> ISO date string (YYYY-MM-DD).
     *
     * @return array<string, array<string, TrackedDaySummary>>
     */
    public function findConfirmedOrActiveInDateRange(
        FacilityId $facilityId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
    ): array;

    /**
     * Returns open (unclosed) past punch sessions strictly before $beforeDate,
     * excluding active overnight shifts within the 16-hour active window when $now is provided,
     * keyed by staffId string -> ISO date string (YYYY-MM-DD).
     *
     * @return array<string, array<string, OpenPastTimeRecordSummary>>
     */
    public function findOpenBeforeDateForFacility(
        FacilityId $facilityId,
        \DateTimeImmutable $beforeDate,
        ?\DateTimeImmutable $now = null,
    ): array;
}
