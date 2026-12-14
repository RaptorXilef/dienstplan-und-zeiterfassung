<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageFacilityTypes;

final readonly class CreateFacilityTypeCommand
{
    public function __construct(
        public string $name,
        public ?string $code = null,
        public int $sortOrder = 0,
    ) {
    }
}
