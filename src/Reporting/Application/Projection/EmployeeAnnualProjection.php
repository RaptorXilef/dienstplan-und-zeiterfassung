<?php

declare(strict_types=1);

namespace App\Reporting\Application\Projection;

use App\Contracts\Workspace\OvertimeCreditRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\Minutes;
use App\ShiftPlanning\Domain\AnnualCounters;
use App\ShiftPlanning\Domain\RollingAccounts;
use App\ShiftPlanning\Domain\WeeklyBalanceResult;

final readonly class EmployeeAnnualProjection
{
    /**
     * @param array<string, ProjectedDay>        $daysByIsoDate
     * @param array<string, WeeklyBalanceResult> $weeklyResults        Keyed by YYYY-WW (sprintf('%04d-%02d', $isoWeek->year, $isoWeek->week))
     * @param list<OvertimeCreditRecord>         $overtimeCredits
     * @param array<string, float>               $customAnnualCounters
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
        public Minutes $totalOvertimeCreditTime = new Minutes(0),
        public array $overtimeCredits = [],
        public array $customAnnualCounters = [],
    ) {
    }

    public function findWeeklyResult(IsoWeek $isoWeek): ?WeeklyBalanceResult
    {
        return $this->weeklyResults[sprintf('%04d-%02d', $isoWeek->year, $isoWeek->week)] ?? null;
    }
}
