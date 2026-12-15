<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageCustomCatalogs;

use App\SharedKernel\Domain\FacilityId;

final readonly class AddCustomQualificationCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public string $name,
        public bool $defaultCountsAsQualifiedSpecialist = false,
    ) {
    }
}
