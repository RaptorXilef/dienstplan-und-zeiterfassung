<?php

declare(strict_types=1);

namespace App\Contracts\ShiftPlanning;

use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface ShiftChangeDashboardProviderInterface
{
    /**
     * @param list<AreaId> $allowedAreaIds
     */
    public function summarizeForFacility(
        FacilityId $facilityId,
        ?StaffId $forEmployeeStaffId,
        array $allowedAreaIds,
        bool $includeManagementMetrics,
        ?\DateTimeImmutable $referenceDate = null,
    ): ShiftChangeDashboardSummary;
}
