<?php

declare(strict_types=1);

namespace App\Facility\Application\SwitchFacilityStorageMode;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityStorageModeSwitcherInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class FacilityStorageModeSwitcher implements FacilityStorageModeSwitcherInterface
{
    public function __construct(
        private SwitchFacilityStorageModeHandler $handler,
    ) {
    }

    public function switchStorageMode(FacilityId $facilityId, FacilityStorageMode $storageMode): void
    {
        $this->handler->handle(new SwitchFacilityStorageModeCommand(
            facilityId: $facilityId,
            storageMode: $storageMode,
        ));
    }
}
