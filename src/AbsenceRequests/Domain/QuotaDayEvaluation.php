<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

final readonly class QuotaDayEvaluation
{
    public function __construct(
        public string $date,
        public ?string $activeRuleName,
        public int $areaCurrentCount,
        public ?int $areaMaxAllowed,
        public int $facilityCurrentCount,
        public ?int $facilityMaxAllowed,
        public bool $isAreaOverQuota,
        public bool $isFacilityOverQuota,
        public bool $isOverQuota,
    ) {
    }
}
