<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

final readonly class CarrierRegionalLeadRowView
{
    /**
     * @param list<string> $assignedFacilityNames
     */
    public function __construct(
        public string $displayName,
        public bool $isActive,
        public array $assignedFacilityNames,
    ) {
    }
}
