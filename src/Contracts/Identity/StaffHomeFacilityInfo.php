<?php

declare(strict_types=1);

namespace App\Contracts\Identity;

use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;

final readonly class StaffHomeFacilityInfo
{
    public function __construct(
        public FacilityId $facilityId,
        public ?CarrierId $carrierId,
        public bool $isScheduledInRoster,
    ) {
    }
}
