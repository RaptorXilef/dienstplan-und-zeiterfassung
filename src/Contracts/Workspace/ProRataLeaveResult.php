<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class ProRataLeaveResult
{
    public function __construct(
        public float $fullAnnualLeaveDays,
        public int $planningYear,
        public int $employedMonths,
        public float $suggestedDays,
        public string $legalHint,
    ) {
    }
}
