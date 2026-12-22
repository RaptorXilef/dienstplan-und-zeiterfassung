<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class ManagementAlertRecordInput
{
    public function __construct(
        public string $staffId,
        public string $staffDisplayName,
        public ?string $areaName,
        public string $workDateIso,
        public bool $statutoryBreakWarningTriggered,
        public int $spontaneousOvertimeMinutes,
        public ?string $spontaneousOvertimeReason = null,
        public int $earlyStartMinutes = 0,
        public ?string $earlyStartReason = null,
        public ?\DateTimeImmutable $firstStartAt = null,
        public ?\DateTimeImmutable $lastEndAt = null,
        public bool $isMinor = false,
    ) {
    }
}
