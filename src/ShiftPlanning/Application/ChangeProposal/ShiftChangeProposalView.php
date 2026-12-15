<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\ChangeProposal;

use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalStatus;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalType;

final readonly class ShiftChangeProposalView
{
    public function __construct(
        public string $id,
        public string $workDateIso,
        public string $workDateFormatted,
        public int $isoYear,
        public int $isoWeek,
        public ShiftChangeProposalType $type,
        public ShiftChangeProposalStatus $status,
        public string $initiatorStaffId,
        public string $initiatorName,
        public ?string $partnerStaffId,
        public ?string $partnerName,
        public string $initiatorOriginalSummary,
        public string $initiatorProposedSummary,
        public ?string $partnerOriginalSummary,
        public ?string $partnerProposedSummary,
        public ?string $reason,
        public ?string $coverageWarningSummary,
        public ?string $approvedByDisplayName,
        public ?string $decisionReason,
        public ?string $decidedAtFormatted,
        public string $createdAtFormatted,
        public bool $canPartnerAccept,
        public bool $canPlannerApprove,
        public bool $canReject,
        public bool $canCancel,
        public ?string $partnerWorkDateIso = null,
        public ?string $partnerWorkDateFormatted = null,
    ) {
    }
}
