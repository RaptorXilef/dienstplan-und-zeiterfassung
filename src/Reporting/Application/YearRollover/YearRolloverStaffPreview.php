<?php

declare(strict_types=1);

namespace App\Reporting\Application\YearRollover;

final readonly class YearRolloverStaffPreview
{
    public function __construct(
        public string $staffId,
        public string $displayName,
        public ?string $areaName,
        public bool $isActive,
        public bool $included,
        public float $annualLeaveDays,
        public float $sourceEndLeaveDays,
        public float $targetCarryoverLeaveDays,
        public int $sourceEndOvertimeMinutes,
        public string $sourceEndOvertimeFormatted,
        public int $targetOvertimeCarryoverMinutes,
        public string $targetOvertimeCarryoverFormatted,
        public float $sourceEndAzvDays,
        public float $contractAzvDays,
        public float $targetAzvDays,
        public float $sourceEndRegenerationDays,
        public float $contractRegenerationDays,
        public float $targetRegenerationDays,
    ) {
    }
}
