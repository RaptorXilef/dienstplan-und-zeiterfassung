<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageAreas;

use App\Facility\Application\FacilityNotFoundException;
use App\Facility\Application\Port\FacilityRepositoryInterface;

final readonly class ReorderAreasHandler
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
    ) {
    }

    public function handle(ReorderAreasCommand $command): void
    {
        $facility = $this->facilityRepository->findById($command->facilityId);
        if ($facility === null) {
            throw FacilityNotFoundException::withId($command->facilityId);
        }

        $facility->reorderAreas($command->orderedAreaIds);
        $this->facilityRepository->save($facility);
    }
}
