<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Hub;

use App\AbsenceRequests\Domain\TimeCorrectionRequestStatus;

final readonly class TimeCorrectionItemView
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
        public TimeCorrectionRequestStatus $status,
        public ?string $decidedByDisplayName,
        public ?string $decisionReason,
        public ?string $decidedAtLabel,
        public string $createdAtLabel,
        public bool $canDecide = true,
        public bool $requiresLeadApproval = false,
    ) {
    }
}
