<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\Mobility;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class TransferStaffMemberCommand
{
    public function __construct(
        public AuthenticatedActorInterface $actor,
        public FacilityId $sourceFacilityId,
        public StaffId $sourceStaffId,
        public FacilityId $targetFacilityId,
        public ?AreaId $targetAreaId,
        public string $effectiveDateIso,
        public float $carryoverLeaveDays = 0.0,
        public int $overtimeCarryoverMinutes = 0,
        public float $azvDays = 0.0,
        public float $regenerationDays = 0.0,
        public ?string $note = null,
        public ?float $annualLeaveDays = null,
        public ?float $additionalLeaveDays = null,
    ) {
    }
}
