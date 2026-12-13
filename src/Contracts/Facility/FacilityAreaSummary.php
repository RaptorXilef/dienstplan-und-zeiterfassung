<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;

final readonly class FacilityAreaSummary
{
    public function __construct(
        public AreaId $id,
        public FacilityId $facilityId,
        public string $name,
        public int $sortOrder,
    ) {
    }
}
