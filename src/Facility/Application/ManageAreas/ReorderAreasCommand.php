<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageAreas;

use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;

final readonly class ReorderAreasCommand
{
    /**
     * @param list<AreaId> $orderedAreaIds
     */
    public function __construct(
        public FacilityId $facilityId,
        public array $orderedAreaIds,
    ) {
    }
}
