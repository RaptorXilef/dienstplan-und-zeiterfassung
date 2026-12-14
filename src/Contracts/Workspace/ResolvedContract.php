<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class ResolvedContract
{
    /**
     * @param array<int, float> $fixedWeekdayHours
     * @param list<float>       $flexibleDailyHourPool
     */
    public function __construct(
        public float $weeklyHours,
        public int $weeklyWorkDays,
        public DailyDistributionMode $distributionMode = DailyDistributionMode::Even,
        public array $fixedWeekdayHours = [],
        public array $flexibleDailyHourPool = [],
        public bool $fromPhase = false,
    ) {
    }

    public function targetNetHoursForWeekday(int $dayOfWeek): float
    {
        if ($this->distributionMode === DailyDistributionMode::CustomFixed) {
            return $this->fixedWeekdayHours[$dayOfWeek] ?? 0.0;
        }

        if ($this->weeklyWorkDays <= 0) {
            return 0.0;
        }

        return round($this->weeklyHours / $this->weeklyWorkDays, 4);
    }
}
