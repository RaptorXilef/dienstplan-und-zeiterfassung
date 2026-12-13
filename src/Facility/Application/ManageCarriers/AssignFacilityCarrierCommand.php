<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageCarriers;

use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;

final readonly class AssignFacilityCarrierCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public ?CarrierId $carrierId,
    ) {
    }
}
