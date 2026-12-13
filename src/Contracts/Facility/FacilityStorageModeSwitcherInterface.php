<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

use App\SharedKernel\Domain\FacilityId;

interface FacilityStorageModeSwitcherInterface
{
    public function switchStorageMode(FacilityId $facilityId, FacilityStorageMode $storageMode): void;
}
