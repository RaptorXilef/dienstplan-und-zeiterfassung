<?php

declare(strict_types=1);

namespace App\Contracts\AbsenceRequests;

final readonly class TimeCorrectionSummaryDto
{
    public function __construct(
        public string $id,
        public string $staffId,
        public string $staffDisplayName,
        public ?string $areaName,
        public string $workDateIso,
        public string $workDateLabel,
        public string $proposedTimeRange,
        public int $proposedBreakMinutes,
        public string $reason,
        public string $statusValue,
        public string $statusLabel,
        public ?string $decidedByDisplayName,
        public ?string $decisionReason,
        public ?string $decidedAtLabel,
        public string $createdAtLabel,
        public bool $proposedEndsNextDay = false,
        public bool $canDecide = true,
        public bool $requiresLeadApproval = false,
    ) {
    }
}
