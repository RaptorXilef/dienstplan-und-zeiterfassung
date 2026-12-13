<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;

final readonly class WeeklyCalculationInput
{
    public const int WORKDAYS_PER_WEEK = 5;

    /**
     * @param list<DailyShiftEntry> $days Exactly 5 daily entries (Monday to Friday)
     */
    public function __construct(
        public int $baseWorkdays,
        public float $contractWeeklyHours,
        public array $days,
        public bool $isYouth = false,
        public BreakCalculationMode $breakMode = BreakCalculationMode::MinuteExact,
        public Minutes $previousOvertimeBalance = new Minutes(0),
        public RollingAccounts $previousAccounts = new RollingAccounts(),
        public AnnualCounters $previousCounters = new AnnualCounters(),
    ) {
        if ($baseWorkdays < 1 || $baseWorkdays > self::WORKDAYS_PER_WEEK) {
            throw new \InvalidArgumentException(sprintf('Base workdays must be between 1 and 5, got %d.', $baseWorkdays));
        }

        if (!is_finite($contractWeeklyHours) || $contractWeeklyHours < 0.0) {
            throw new \InvalidArgumentException('Contract weekly hours must be a non-negative finite number.');
        }

        if (count($days) !== self::WORKDAYS_PER_WEEK) {
            throw new \InvalidArgumentException(sprintf('Weekly calculation requires exactly 5 daily entries (Monday-Friday), got %d.', count($days)));
        }
    }
}
