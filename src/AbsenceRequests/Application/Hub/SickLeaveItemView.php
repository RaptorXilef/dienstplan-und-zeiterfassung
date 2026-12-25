<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Hub;

use App\AbsenceRequests\Domain\SickLeaveType;

final readonly class SickLeaveItemView
{
    public function __construct(
        public string $id,
        public string $staffDisplayName,
        public ?string $areaName,
        public SickLeaveType $sickLeaveType,
        public string $dateRangeLabel,
        public ?string $note,
        public string $createdAtLabel,
        public string $staffId = '',
        public string $startDateIso = '',
        public string $endDateIso = '',
        public string $source = 'management',
        public bool $isSelfService = false,
        public bool $isCertificateRequested = false,
        public ?string $certificateRequestedAtLabel = null,
        public ?string $certificateRequestedByDisplayName = null,
        public ?string $certificateRequestNote = null,
        public bool $canDecide = true,
        public bool $requiresLeadApproval = false,
    ) {
    }
}
