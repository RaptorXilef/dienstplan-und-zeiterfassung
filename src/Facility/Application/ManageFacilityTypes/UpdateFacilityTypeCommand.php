<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageFacilityTypes;

final readonly class UpdateFacilityTypeCommand
{
    public function __construct(
        public string $facilityTypeId,
        public string $name,
        public int $sortOrder,
    ) {
    }
}
