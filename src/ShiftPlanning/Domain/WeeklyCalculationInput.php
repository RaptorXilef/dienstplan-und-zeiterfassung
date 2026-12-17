<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;

final readonly class WeeklyCalculationInput
{
    public const int WORKDAYS_PER_WEEK = 5;
    public const int DAYS_PER_WEEK = 7;

    /**
     * @param list<DailyShiftEntry> $days 5 (Monday to Friday) or 7 (Monday to Sunday) daily entries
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
        public int $overtimeCreditMinutes = 0,
    ) {
        if ($baseWorkdays < 1 || $baseWorkdays > self::WORKDAYS_PER_WEEK) {
            throw new \InvalidArgumentException(sprintf('Base workdays must be between 1 and 5, got %d.', $baseWorkdays));
        }

        if (!is_finite($contractWeeklyHours) || $contractWeeklyHours < 0.0) {
            throw new \InvalidArgumentException('Contract weekly hours must be a non-negative finite number.');
        }

        if ($overtimeCreditMinutes < 0) {
            throw new \InvalidArgumentException(sprintf('Overtime credit minutes must be non-negative, got %d.', $overtimeCreditMinutes));
        }

        $dayCount = count($days);
        if ($dayCount !== self::WORKDAYS_PER_WEEK && $dayCount !== self::DAYS_PER_WEEK) {
            throw new \InvalidArgumentException(sprintf('Weekly calculation requires 5 (Monday-Friday) or 7 (Monday-Sunday) daily entries, got %d.', $dayCount));
        }
    }
}
