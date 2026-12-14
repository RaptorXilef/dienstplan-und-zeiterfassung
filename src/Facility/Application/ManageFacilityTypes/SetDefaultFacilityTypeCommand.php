<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageFacilityTypes;

final readonly class SetDefaultFacilityTypeCommand
{
    public function __construct(
        public string $facilityTypeId,
    ) {
    }
}
