<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class ContractualClockTargetResult
{
    public function __construct(
        public ClockTargetSource $targetSource,
        public int $dailyTargetNetMinutes,
        public ?string $targetSourceNote,
        public WeeklyClockProgressView $weeklyProgress,
    ) {
    }
}
