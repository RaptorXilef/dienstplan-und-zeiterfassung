<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

final readonly class TerminologyPresetSummary
{
    public function __construct(
        public string $id,
        public string $code,
        public string $label,
        public string $orgSingular,
        public string $orgPlural,
        public string $regionSingular,
        public string $regionPlural,
        public string $unitSingular,
        public string $unitPlural,
        public int $sortOrder,
        public bool $isSystemDefault,
    ) {
    }

    public function toTerminology(): OrganizationTerminology
    {
        return new OrganizationTerminology(
            orgSingular: $this->orgSingular,
            orgPlural: $this->orgPlural,
            regionSingular: $this->regionSingular,
            regionPlural: $this->regionPlural,
            unitSingular: $this->unitSingular,
            unitPlural: $this->unitPlural,
        );
    }
}
