<?php

declare(strict_types=1);

namespace App\Facility\Application\ListFacilities;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;

final readonly class ListFacilitiesForActorHandler
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
        private ?RegionalLeadScopeLookupInterface $regionalLeadScopeLookup = null,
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

        if ($actor->highestRole() === UserRole::Carrier) {
            $carrierId = $actor->carrierId();
            if ($carrierId === null) {
                return [];
            }

            return $this->facilityRepository->findByCarrierId($carrierId);
        }

        if ($actor->highestRole() === UserRole::RegionalLead) {
            $carrierId = $actor->carrierId();
            if ($carrierId === null || $this->regionalLeadScopeLookup === null) {
                return [];
            }

            $assignedIds = $this->regionalLeadScopeLookup->findAssignedFacilityIds($actor->getActorUserId());
            if ($assignedIds === []) {
                return [];
            }

            return array_values(array_filter(
                $this->facilityRepository->findByIds($assignedIds),
                static fn (FacilityEntity $facility): bool => $facility->getCarrierId() !== null
                    && $facility->getCarrierId()->equals($carrierId),
            ));
        }

        $facilityId = $actor->getFacilityId();
        if ($facilityId === null) {
            return [];
        }

        $facility = $this->facilityRepository->findById($facilityId);

        return $facility !== null ? [$facility] : [];
    }
}
