<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageFacilityTypes;

final readonly class DeleteFacilityTypeCommand
{
    public function __construct(
        public string $facilityTypeId,
    ) {
    }
}
