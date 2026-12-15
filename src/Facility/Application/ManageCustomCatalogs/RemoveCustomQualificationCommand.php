<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageCustomCatalogs;

use App\SharedKernel\Domain\FacilityId;

final readonly class RemoveCustomQualificationCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public string $code,
    ) {
    }
}
