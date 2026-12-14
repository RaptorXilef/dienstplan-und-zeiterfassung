<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

final readonly class FacilityTypeSummary
{
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
        public int $sortOrder,
        public bool $isDefault,
        public int $assignedFacilityCount = 0,
    ) {
    }
}
