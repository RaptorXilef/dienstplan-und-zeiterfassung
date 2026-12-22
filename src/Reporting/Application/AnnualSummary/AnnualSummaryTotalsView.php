<?php

declare(strict_types=1);

namespace App\Reporting\Application\AnnualSummary;

final readonly class AnnualSummaryTotalsView
{
    /**
     * @param array<string, float> $customCounterTotals
     */
    public function __construct(
        public int $staffCount,
        public int $activeStaffCount,
        public int $totalTargetMinutes,
        public string $totalTargetFormatted,
        public float $totalTargetDecimal,
        public int $totalNetMinutes,
        public string $totalNetFormatted,
        public float $totalNetDecimal,
        public int $totalStartOvertimeMinutes,
        public string $totalStartOvertimeFormatted,
        public float $totalStartOvertimeDecimal,
        public int $totalEndOvertimeMinutes,
        public string $totalEndOvertimeFormatted,
        public float $totalEndOvertimeDecimal,
        public float $totalStartLeaveDays,
        public float $totalEndLeaveDays,
        public float $totalStartAzvDays,
        public float $totalEndAzvDays,
        public float $totalStartRegenerationDays,
        public float $totalEndRegenerationDays,
        public int $totalBuCount,
        public int $totalKCount,
        public int $totalKkCount,
        public int $totalKaCount,
        public int $totalKoCount,
        public int $totalOvertimeCreditMinutes = 0,
        public string $totalOvertimeCreditFormatted = '+00:00',
        public float $totalOvertimeCreditDecimal = 0.0,
        public array $customCounterTotals = [],
    ) {
    }
}
