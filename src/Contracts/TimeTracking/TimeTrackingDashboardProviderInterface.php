<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface TimeTrackingDashboardProviderInterface
{
    public function summarizeForFacility(
        FacilityId $facilityId,
        \DateTimeImmutable $today,
        ?StaffId $forEmployeeStaffId,
        bool $includeManagementMetrics,
    ): TimeTrackingDashboardSummary;
}
