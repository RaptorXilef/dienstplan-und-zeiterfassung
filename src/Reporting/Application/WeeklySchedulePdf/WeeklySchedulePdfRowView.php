<?php

declare(strict_types=1);

namespace App\Reporting\Application\WeeklySchedulePdf;

final readonly class WeeklySchedulePdfRowView
{
    /**
     * @param array<int, WeeklySchedulePdfCellView> $days
     */
    public function __construct(
        public string $staffId,
        public string $displayName,
        public ?string $areaName,
        public array $days,
        public ?int $weeklyBreakMinutes = null,
        public ?string $weeklyActualFormatted = null,
        public ?string $weeklyTargetFormatted = null,
        public ?string $weeklyDeltaFormatted = null,
        public ?string $overtimeBalanceFormatted = null,
        public ?float $remainingLeaveDays = null,
        public ?float $remainingAzvDays = null,
        public ?float $remainingRegenerationDays = null,
        public ?int $counterBu = null,
        public ?int $counterK = null,
        public ?int $counterKk = null,
        public ?int $counterKa = null,
        public ?int $counterKo = null,
    ) {
    }
}
