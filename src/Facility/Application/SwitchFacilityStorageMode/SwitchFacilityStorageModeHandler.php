<?php

declare(strict_types=1);

namespace App\Facility\Application\SwitchFacilityStorageMode;

use App\Facility\Application\FacilityNotFoundException;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;

final readonly class SwitchFacilityStorageModeHandler
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
    ) {
    }

    public function handle(SwitchFacilityStorageModeCommand $command): FacilityEntity
    {
        $facility = $this->facilityRepository->findById($command->facilityId);
        if ($facility === null) {
            throw FacilityNotFoundException::withId($command->facilityId);
        }

        $facility->switchStorageMode($command->storageMode);
        $this->facilityRepository->save($facility);

        return $facility;
    }
}
