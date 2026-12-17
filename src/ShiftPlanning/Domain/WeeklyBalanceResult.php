<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;

final readonly class WeeklyBalanceResult
{
    /**
     * @param list<Minutes>             $dailyTargets
     * @param list<DailyWorkTimeResult> $dailyResults
     */
    public function __construct(
        public bool $isEmptyWeek,
        public int $effectiveWorkdays,
        public array $dailyTargets,
        public Minutes $weeklyTarget,
        public Minutes $weeklyActual,
        public Minutes $weeklyDelta,
        public Minutes $newOvertimeBalance,
        public array $dailyResults,
        public RollingAccounts $accounts,
        public AnnualCounters $annualCounters,
        public AnnualCounters $weeklyCounters,
        public Minutes $overtimeCredit = new Minutes(0),
    ) {
    }
}
