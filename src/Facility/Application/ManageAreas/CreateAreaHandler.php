<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageAreas;

use App\Facility\Application\FacilityNotFoundException;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityAreaEntity;
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class CreateAreaHandler
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
        private IdGeneratorInterface $idGenerator,
    ) {
    }

    public function handle(CreateAreaCommand $command): FacilityAreaEntity
    {
        $facility = $this->facilityRepository->findById($command->facilityId);
        if ($facility === null) {
            throw FacilityNotFoundException::withId($command->facilityId);
        }

        $area = $facility->addArea(
            areaId: $this->idGenerator->generateAreaId(),
            name: $command->name,
            sortOrder: $command->sortOrder,
        );

        $this->facilityRepository->save($facility);

        return $area;
    }
}
