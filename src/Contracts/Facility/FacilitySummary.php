<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

use App\SharedKernel\Domain\FacilityId;

final readonly class FacilitySummary
{
    public function __construct(
        public FacilityId $id,
        public string $name,
        public FacilityType $type,
        public int $planningYear,
        public FacilityStorageMode $storageMode,
        public BreakCalculationSetting $breakCalculationSetting = BreakCalculationSetting::MinuteExact,
    ) {
    }
}
