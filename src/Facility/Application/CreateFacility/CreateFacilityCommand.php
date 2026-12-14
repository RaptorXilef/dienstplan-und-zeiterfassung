<?php

declare(strict_types=1);

namespace App\Facility\Application\CreateFacility;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\SharedKernel\Domain\CarrierId;

final readonly class CreateFacilityCommand
{
    public string $type;

    public function __construct(
        public string $name,
        FacilityType|string $type,
        public int $planningYear,
        public FacilityStorageMode $storageMode = FacilityStorageMode::Database,
        public string $breakCalculationMode = BreakCalculationSetting::MinuteExact->value,
        public int $defaultViewDetailLevel = 3,
        public ?CarrierId $carrierId = null,
    ) {
        $this->type = FacilityType::normalizeCode($type);
    }
}
