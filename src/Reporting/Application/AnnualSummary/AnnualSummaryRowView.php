<?php

declare(strict_types=1);

namespace App\Reporting\Application\AnnualSummary;

final readonly class AnnualSummaryRowView
{
    /**
     * @param array<string, float> $customCounterValues
     */
    public function __construct(
        public string $staffId,
        public string $displayName,
        public ?string $personnelNumber,
        public ?string $areaName,
        public bool $isActive,
        public bool $isMinor,
        public float $weeklyHours,
        public int $weeklyWorkDays,
        public int $totalTargetMinutes,
        public string $totalTargetFormatted,
        public float $totalTargetDecimal,
        public int $totalNetMinutes,
        public string $totalNetFormatted,
        public float $totalNetDecimal,
        public int $startOvertimeMinutes,
        public string $startOvertimeFormatted,
        public float $startOvertimeDecimal,
        public int $endOvertimeMinutes,
        public string $endOvertimeFormatted,
        public float $endOvertimeDecimal,
        public float $startLeaveDays,
        public float $endLeaveDays,
        public float $startAzvDays,
        public float $endAzvDays,
        public float $startRegenerationDays,
        public float $endRegenerationDays,
        public int $buCount,
        public int $kCount,
        public int $kkCount,
        public int $kaCount,
        public int $koCount,
        public float $additionalLeaveDays = 0.0,
        public int $totalOvertimeCreditMinutes = 0,
        public string $totalOvertimeCreditFormatted = '+00:00',
        public float $totalOvertimeCreditDecimal = 0.0,
        public array $customCounterValues = [],
    ) {
    }
}
