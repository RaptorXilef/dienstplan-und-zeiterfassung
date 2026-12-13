<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Hub;

final readonly class OwnBalanceSummaryView
{
    public function __construct(
        public string $staffId,
        public string $staffDisplayName,
        public ?string $areaName,
        public float $remainingLeaveDays,
        public float $remainingAzvDays,
        public float $remainingRegenerationDays,
        public int $overtimeBalanceMinutes,
        public string $overtimeBalanceFormatted,
    ) {
    }
}
