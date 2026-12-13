<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageAreas;

use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;

final readonly class DeleteAreaCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public AreaId $areaId,
    ) {
    }
}
