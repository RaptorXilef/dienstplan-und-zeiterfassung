<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageFacilityTypes;

use App\Facility\Application\Port\FacilityTypeRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityTypeEntity;

final readonly class SetDefaultFacilityTypeHandler
{
    public function __construct(
        private FacilityTypeRepositoryInterface $facilityTypeRepository,
    ) {
    }

    public function handle(SetDefaultFacilityTypeCommand $command): FacilityTypeEntity
    {
        $entity = $this->facilityTypeRepository->findById($command->facilityTypeId);
        if ($entity === null) {
            throw FacilityTypeNotFoundException::withId($command->facilityTypeId);
        }

        $this->facilityTypeRepository->setAsDefault($entity);

        return $entity;
    }
}
