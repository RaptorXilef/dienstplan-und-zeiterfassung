<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

final readonly class ResolvedQuotaCaps
{
    public function __construct(
        public ?string $facilityRuleName,
        public ?int $facilityMaxAllowed,
        public ?string $areaRuleName,
        public ?int $areaMaxAllowed,
        public bool $isAreaSpecificOverride = false,
        public ?string $startDateIso = null,
        public ?string $endDateIso = null,
    ) {
    }

    public function combinedRuleName(): string
    {
        $names = [];
        foreach ([$this->areaRuleName, $this->facilityRuleName] as $name) {
            if ($name !== null && trim($name) !== '' && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return implode(' / ', $names);
    }
}
