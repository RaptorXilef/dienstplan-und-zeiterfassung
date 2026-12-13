<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageAreas;

use App\SharedKernel\Domain\FacilityId;

final readonly class CreateAreaCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public string $name,
        public ?int $sortOrder = null,
    ) {
    }
}
