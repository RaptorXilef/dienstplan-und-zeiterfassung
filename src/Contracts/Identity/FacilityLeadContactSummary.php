<?php

declare(strict_types=1);

namespace App\Contracts\Identity;

final readonly class FacilityLeadContactSummary
{
    public function __construct(
        public string $displayName,
        public bool $isActive,
    ) {
    }
}
