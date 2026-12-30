<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Hub;

use App\AbsenceRequests\Domain\AbsenceEmployeeConfirmationStatus;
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
        public ?string $customCode = null,
        public ?string $customCodeLabel = null,
        public bool $canDecide = true,
        public bool $requiresLeadApproval = false,
        public bool $recordedByManagement = false,
        public AbsenceEmployeeConfirmationStatus $employeeConfirmationStatus = AbsenceEmployeeConfirmationStatus::NotRequired,
        public ?string $employeeConfirmedAtLabel = null,
        public ?string $employeeConfirmationNote = null,
    ) {
    }

    public function displayLabel(): string
    {
        if ($this->type === AbsenceRequestType::CustomCode) {
            if ($this->customCodeLabel !== null && $this->customCode !== null) {
                return mb_strtolower($this->customCodeLabel, 'UTF-8') === mb_strtolower($this->customCode, 'UTF-8')
                    ? $this->customCodeLabel
                    : sprintf('%s (%s)', $this->customCodeLabel, $this->customCode);
            }

            return $this->customCodeLabel ?? $this->customCode ?? $this->type->label();
        }

        return $this->type->label();
    }
}
