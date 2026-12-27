<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface TimeTrackingDashboardProviderInterface
{
    public function summarizeForFacility(
        FacilityId $facilityId,
        \DateTimeImmutable $today,
        ?StaffId $forEmployeeStaffId,
        bool $includeManagementMetrics,
        ?WorkspaceSnapshot $workspaceSnapshot = null,
    ): TimeTrackingDashboardSummary;
}
