<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain\ChangeProposal;

use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeRange;

final readonly class ShiftChangeProposalValidationInput
{
    public function __construct(
        public ShiftChangeProposalType $type,
        public \DateTimeImmutable $workDate,
        public StaffId $initiatorStaffId,
        public ?StaffId $partnerStaffId,
        public ?TimeRange $initiatorBlock1,
        public ?TimeRange $initiatorBlock2 = null,
        public ?TimeRange $partnerBlock1 = null,
        public ?TimeRange $partnerBlock2 = null,
        public ?string $partnerExistingDayNote = null,
        public ?string $reason = null,
        public bool $submittedByPlannerOrManager = false,
        public ?\DateTimeImmutable $partnerWorkDate = null,
    ) {
    }
}
