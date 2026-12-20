<?php

declare(strict_types=1);

namespace App\Contracts\ShiftPlanning;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface ShiftChangeExportProviderInterface
{
    /**
     * Returns strictly facility-scoped shift swap / change proposals.
     * When $staffId is set (DSGVO Art. 15/20 SingleEmployee export), colleague personal identifiers
     * and colleague shift details are strictly stripped.
     *
     * @return list<array<string, mixed>>
     */
    public function exportForFacility(
        FacilityId $facilityId,
        ?StaffId $staffId = null,
        ?string $fromDateIso = null,
        ?string $toDateIso = null,
    ): array;
}
