<?php

declare(strict_types=1);

namespace App\Facility\Application\ListFacilities;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;

final readonly class ListFacilitiesForActorHandler
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
    ) {
    }

    /**
     * @return list<FacilityEntity>
     */
    public function handle(AuthenticatedActorInterface $actor): array
    {
        if (!$actor->isActive()) {
            return [];
        }

        if ($actor->isSystemAdmin()) {
            return $this->facilityRepository->findAllOrdered();
        }

        $facilityId = $actor->getFacilityId();
        if ($facilityId === null) {
            return [];
        }

        $facility = $this->facilityRepository->findById($facilityId);

        return $facility !== null ? [$facility] : [];
    }
}
