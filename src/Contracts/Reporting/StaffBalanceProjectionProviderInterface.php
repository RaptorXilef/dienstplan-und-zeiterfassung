<?php

declare(strict_types=1);

namespace App\Contracts\Reporting;

use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\StaffId;

interface StaffBalanceProjectionProviderInterface
{
    /**
     * Projects the full annual-period leave, AZV, regeneration, and overtime balances
     * for a single staff member using the canonical Reporting projection engine
     * (including additionalLeaveDays, overtimeCredits, tracked time, contract phases,
     * annual summary cutoff periods, and per-day 18th-birthday minor cutovers).
     *
     * @param array<int, WorkspaceSnapshot> $preloadedSnapshotsByYear
     */
    public function projectForStaff(
        FacilitySummary $facility,
        StaffId $staffId,
        ?\DateTimeImmutable $referenceDate = null,
        array $preloadedSnapshotsByYear = [],
    ): ?StaffBalanceSummary;
}
