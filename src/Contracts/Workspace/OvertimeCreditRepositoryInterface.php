<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface OvertimeCreditRepositoryInterface
{
    /**
     * Lists overtime credits for a facility, optionally filtered by inclusive ISO date range and/or staff member.
     * Results are ordered by creditDate DESC, grantedAt DESC.
     *
     * @return list<OvertimeCreditRecord>
     */
    public function findByFacility(
        FacilityId $facilityId,
        ?string $fromDateIso = null,
        ?string $toDateIso = null,
        ?StaffId $staffId = null,
    ): array;

    public function findById(FacilityId $facilityId, string $creditId): ?OvertimeCreditRecord;

    public function save(OvertimeCreditRecord $record): void;
}
