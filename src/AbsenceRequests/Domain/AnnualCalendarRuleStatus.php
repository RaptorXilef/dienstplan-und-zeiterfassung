<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

final readonly class AnnualCalendarRuleStatus
{
    public function __construct(
        public string $ruleName,
        public ?string $startDateIso,
        public ?string $endDateIso,
        public int $areaCurrentCount,
        public int $areaMaxAllowed,
        public ?string $areaName,
        public bool $isAreaReached,
        public bool $isAreaTight,
        public int $facilityCurrentCount,
        public int $facilityMaxAllowed,
        public bool $isFacilityReached,
        public bool $isFacilityTight,
    ) {
    }

    public function areaRemainingSlots(): int
    {
        return max(0, $this->areaMaxAllowed - $this->areaCurrentCount);
    }

    public function facilityRemainingSlots(): int
    {
        return max(0, $this->facilityMaxAllowed - $this->facilityCurrentCount);
    }
}
