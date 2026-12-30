<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

final readonly class QuotaDayEvaluation
{
    public function __construct(
        public ?string $activeRuleName,
        public int $areaCurrentCount,
        public ?int $areaMaxAllowed,
        public int $facilityCurrentCount,
        public ?int $facilityMaxAllowed,
        public bool $isAreaOverQuota,
        public bool $isFacilityOverQuota,
        public ?string $areaRuleName = null,
        public ?string $facilityRuleName = null,
        public bool $isAreaOverride = false,
    ) {
    }
}
