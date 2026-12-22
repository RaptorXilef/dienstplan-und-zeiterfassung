<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Hub;

use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\AbsenceRequestType;

final readonly class AbsenceRequestItemView
{
    public function __construct(
        public string $id,
        public string $staffId,
        public string $staffDisplayName,
        public ?string $areaName,
        public AbsenceRequestType $type,
        public string $startDateIso,
        public string $endDateIso,
        public string $dateRangeLabel,
        public ?string $hourlyWindow,
        public ?string $employeeNote,
        public AbsenceRequestStatus $status,
        public bool $quotaExceededAtSubmission,
        public ?string $quotaWarningSummary,
        public ?string $decidedByDisplayName,
        public ?string $decisionReason,
        public ?string $decidedAtLabel,
        public string $createdAtLabel,
        public ?string $cancellationRequestedAtLabel = null,
        public ?string $cancellationReason = null,
        public ?string $cancellationDecidedByDisplayName = null,
        public ?string $cancellationDecisionReason = null,
        public ?string $cancellationDecidedAtLabel = null,
    ) {
    }
}
