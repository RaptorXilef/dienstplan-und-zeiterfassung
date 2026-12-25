<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\Mobility;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class CreateStaffSecondmentCommand
{
    public function __construct(
        public AuthenticatedActorInterface $actor,
        public FacilityId $sourceFacilityId,
        public StaffId $staffId,
        public FacilityId $targetFacilityId,
        public ?AreaId $targetAreaId,
        public string $startDateIso,
        public string $endDateIso,
        public ?string $note = null,
    ) {
    }
}
