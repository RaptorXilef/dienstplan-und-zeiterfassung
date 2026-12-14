<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class ResolvedWeekContract
{
    /**
     * @param array<int, bool>             $dailyActive
     * @param array<int, ?string>          $dailyInactiveReason
     * @param array<int, ?string>          $dailyMaskedInactiveReason
     * @param array<int, ResolvedContract> $dailyContracts
     * @param array<int, float>            $dailyWeeklyHours
     * @param array<int, int>              $dailyTargetNetMinutes
     * @param array<int, bool>             $dailyIsMinor
     */
    public function __construct(
        public array $dailyActive,
        public array $dailyInactiveReason,
        public array $dailyMaskedInactiveReason,
        public array $dailyContracts,
        public array $dailyWeeklyHours,
        public array $dailyTargetNetMinutes,
        public array $dailyIsMinor,
        public bool $isWholeWeekInactive,
        public int $baseWeeklyWorkDays,
        public float $averageWeeklyHours,
        public bool $anyMinorInWeek,
        public bool $hasPhaseChangeInWeek,
    ) {
    }

    public function activeDayCount(): int
    {
        $count = 0;
        foreach ($this->dailyActive as $active) {
            if ($active) {
                ++$count;
            }
        }

        return $count;
    }

    public function primaryContract(): ResolvedContract
    {
        for ($d = 1; $d <= 5; ++$d) {
            if ($this->dailyActive[$d] ?? false) {
                return $this->dailyContracts[$d];
            }
        }

        return $this->dailyContracts[1];
    }
}
