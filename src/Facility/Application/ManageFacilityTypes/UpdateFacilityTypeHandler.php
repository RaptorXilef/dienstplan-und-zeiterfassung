<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageFacilityTypes;

use App\Facility\Application\Port\FacilityTypeRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityTypeEntity;

final readonly class UpdateFacilityTypeHandler
{
    public function __construct(
        private FacilityTypeRepositoryInterface $facilityTypeRepository,
    ) {
    }

    public function handle(UpdateFacilityTypeCommand $command): FacilityTypeEntity
    {
        $entity = $this->facilityTypeRepository->findById($command->facilityTypeId);
        if ($entity === null) {
            throw FacilityTypeNotFoundException::withId($command->facilityTypeId);
        }

        $entity->updateDetails($command->name, $command->sortOrder);
        $this->facilityTypeRepository->save($entity);

        return $entity;
    }
}
