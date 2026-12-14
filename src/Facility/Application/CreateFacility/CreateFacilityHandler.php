<?php

declare(strict_types=1);

namespace App\Facility\Application\CreateFacility;

use App\Facility\Application\ManageCarriers\CarrierNotFoundException;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Application\Port\FacilityTypeRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class CreateFacilityHandler
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
        private CarrierRepositoryInterface $carrierRepository,
        private FacilityTypeRepositoryInterface $facilityTypeRepository,
        private IdGeneratorInterface $idGenerator,
    ) {
    }

    public function handle(CreateFacilityCommand $command): FacilityEntity
    {
        if ($command->carrierId !== null && $this->carrierRepository->findById($command->carrierId) === null) {
            throw CarrierNotFoundException::withId($command->carrierId);
        }

        $facilityType = $this->facilityTypeRepository->findByCode($command->type);
        if ($facilityType === null) {
            throw new \InvalidArgumentException(sprintf('Unbekannter Einrichtungstyp "%s".', $command->type));
        }

        $facility = new FacilityEntity(
            id: $this->idGenerator->generateFacilityId(),
            name: $command->name,
            type: $facilityType->getCode(),
            planningYear: $command->planningYear,
            storageMode: $command->storageMode,
            breakCalculationMode: $command->breakCalculationMode,
            defaultViewDetailLevel: $command->defaultViewDetailLevel,
            carrierId: $command->carrierId,
        );

        $this->facilityRepository->save($facility);

        return $facility;
    }
}
