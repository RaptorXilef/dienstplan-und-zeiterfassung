<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\ChangeProposal;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalType;

final readonly class SubmitShiftChangeProposalCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public AuthenticatedActorInterface $actor,
        public ShiftChangeProposalType $type,
        public string $workDateIso,
        public ?StaffId $initiatorStaffId,
        public ?StaffId $partnerStaffId,
        public string $initiatorBlock1Start,
        public string $initiatorBlock1End,
        public ?string $initiatorBlock2Start = null,
        public ?string $initiatorBlock2End = null,
        public ?string $partnerBlock1Start = null,
        public ?string $partnerBlock1End = null,
        public ?string $partnerBlock2Start = null,
        public ?string $partnerBlock2End = null,
        public ?string $reason = null,
        public bool $applyImmediately = false,
        public ?string $partnerWorkDateIso = null,
        public ?string $proposedInitiatorStartTime = null,
        public ?string $proposedInitiatorEndTime = null,
        public ?string $proposedPartnerStartTime = null,
        public ?string $proposedPartnerEndTime = null,
        public bool $adjustTimesEnabled = false,
        public bool $personalHomeOnly = false,
    ) {
    }
}
