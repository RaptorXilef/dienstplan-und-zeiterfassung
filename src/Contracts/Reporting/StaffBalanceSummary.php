<?php

declare(strict_types=1);

namespace App\Contracts\Reporting;

final readonly class StaffBalanceSummary
{
    public function __construct(
        public float $remainingLeaveDays,
        public float $remainingAzvDays,
        public float $remainingRegenerationDays,
        public int $overtimeBalanceMinutes,
        public string $overtimeBalanceFormatted,
    ) {
    }
}
