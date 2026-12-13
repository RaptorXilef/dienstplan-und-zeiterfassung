<?php

declare(strict_types=1);

namespace App\Facility\Application\CreateFacility;

use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class CreateFacilityHandler
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
        private IdGeneratorInterface $idGenerator,
    ) {
    }

    public function handle(CreateFacilityCommand $command): FacilityEntity
    {
        $facility = new FacilityEntity(
            id: $this->idGenerator->generateFacilityId(),
            name: $command->name,
            type: $command->type,
            planningYear: $command->planningYear,
            storageMode: $command->storageMode,
            breakCalculationMode: $command->breakCalculationMode,
            defaultViewDetailLevel: $command->defaultViewDetailLevel,
        );

        $this->facilityRepository->save($facility);

        return $facility;
    }
}
