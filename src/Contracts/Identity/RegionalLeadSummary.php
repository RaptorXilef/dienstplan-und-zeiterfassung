<?php

declare(strict_types=1);

namespace App\Contracts\Identity;

final readonly class RegionalLeadSummary
{
    /**
     * @param list<string> $assignedFacilityIds
     */
    public function __construct(
        public string $displayName,
        public bool $isActive,
        public array $assignedFacilityIds,
    ) {
    }
}
