<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Hub;

use App\AbsenceRequests\Domain\RemoteWorkRequestStatus;

final readonly class RemoteWorkRequestItemView
{
    public function __construct(
        public string $id,
        public string $staffId,
        public string $staffDisplayName,
        public ?string $areaName,
        public ?string $reason,
        public RemoteWorkRequestStatus $status,
        public ?string $decidedByDisplayName,
        public ?string $decisionReason,
        public ?string $decidedAtLabel,
        public string $createdAtLabel,
        public bool $canDecide = true,
        public bool $requiresLeadApproval = false,
    ) {
    }
}
