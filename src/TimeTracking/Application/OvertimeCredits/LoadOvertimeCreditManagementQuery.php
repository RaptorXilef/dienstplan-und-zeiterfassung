<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\OvertimeCredits;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class LoadOvertimeCreditManagementQuery
{
    public function __construct(
        public FacilityId $facilityId,
        public AuthenticatedActorInterface $actor,
        public ?int $requestedEndYear = null,
        public ?StaffId $selectedStaffId = null,
    ) {
    }
}
