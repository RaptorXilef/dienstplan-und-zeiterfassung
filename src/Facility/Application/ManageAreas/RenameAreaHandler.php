<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageAreas;

use App\Facility\Application\FacilityNotFoundException;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityAreaEntity;

final readonly class RenameAreaHandler
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
    ) {
    }

    public function handle(RenameAreaCommand $command): FacilityAreaEntity
    {
        $facility = $this->facilityRepository->findById($command->facilityId);
        if ($facility === null) {
            throw FacilityNotFoundException::withId($command->facilityId);
        }

        $area = $facility->findArea($command->areaId);
        if ($area === null) {
            throw new \InvalidArgumentException(sprintf('Area "%s" was not found in facility "%s".', $command->areaId->toString(), $command->facilityId->toString()));
        }

        $area->rename($command->name);
        $this->facilityRepository->save($facility);

        return $area;
    }
}
