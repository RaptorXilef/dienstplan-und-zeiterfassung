<?php

declare(strict_types=1);

namespace App\Contracts\AbsenceRequests;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface AbsenceRequestsDashboardProviderInterface
{
    public function summarizeForFacility(
        FacilityId $facilityId,
        ?StaffId $forEmployeeStaffId,
        bool $includeManagementMetrics,
        ?\DateTimeImmutable $referenceDate = null,
    ): AbsenceRequestsDashboardSummary;
}
