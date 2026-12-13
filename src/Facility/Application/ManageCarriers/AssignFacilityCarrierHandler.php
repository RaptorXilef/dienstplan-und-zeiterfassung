<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageCarriers;

use App\Facility\Application\FacilityNotFoundException;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;

final readonly class AssignFacilityCarrierHandler
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
        private CarrierRepositoryInterface $carrierRepository,
    ) {
    }

    public function handle(AssignFacilityCarrierCommand $command): FacilityEntity
    {
        $facility = $this->facilityRepository->findById($command->facilityId);
        if ($facility === null) {
            throw FacilityNotFoundException::withId($command->facilityId);
        }

        if ($command->carrierId !== null && $this->carrierRepository->findById($command->carrierId) === null) {
            throw CarrierNotFoundException::withId($command->carrierId);
        }

        $facility->assignCarrier($command->carrierId);
        $this->facilityRepository->save($facility);

        return $facility;
    }
}
