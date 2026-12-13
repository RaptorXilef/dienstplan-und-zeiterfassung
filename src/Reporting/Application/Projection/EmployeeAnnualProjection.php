<?php

declare(strict_types=1);

namespace App\Reporting\Application\Projection;

use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\Minutes;
use App\ShiftPlanning\Domain\AnnualCounters;
use App\ShiftPlanning\Domain\RollingAccounts;
use App\ShiftPlanning\Domain\WeeklyBalanceResult;

final readonly class EmployeeAnnualProjection
{
    /**
     * @param array<string, ProjectedDay>     $daysByIsoDate
     * @param array<int, WeeklyBalanceResult> $weeklyResults
     */
    public function __construct(
        public StaffMemberRecord $staff,
        public ?string $areaName,
        public array $daysByIsoDate,
        public array $weeklyResults,
        public Minutes $totalTargetTime,
        public Minutes $totalNetTime,
        public Minutes $startOvertimeBalance,
        public Minutes $endOvertimeBalance,
        public RollingAccounts $startAccounts,
        public RollingAccounts $endAccounts,
        public AnnualCounters $annualCounters,
    ) {
    }
}
