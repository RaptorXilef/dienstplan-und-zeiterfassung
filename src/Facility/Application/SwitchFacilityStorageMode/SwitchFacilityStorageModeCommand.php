<?php

declare(strict_types=1);

namespace App\Facility\Application\SwitchFacilityStorageMode;

use App\Contracts\Facility\FacilityStorageMode;
use App\SharedKernel\Domain\FacilityId;

final readonly class SwitchFacilityStorageModeCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public FacilityStorageMode $storageMode,
    ) {
    }
}
