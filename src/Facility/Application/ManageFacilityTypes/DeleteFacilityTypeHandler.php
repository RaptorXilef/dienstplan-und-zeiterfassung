<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageFacilityTypes;

use App\Facility\Application\Port\FacilityTypeRepositoryInterface;

final readonly class DeleteFacilityTypeHandler
{
    public function __construct(
        private FacilityTypeRepositoryInterface $facilityTypeRepository,
    ) {
    }

    /**
     * @return array{deletedName: string, fallbackName: string, reassignedCount: int}
     */
    public function handle(DeleteFacilityTypeCommand $command): array
    {
        $entity = $this->facilityTypeRepository->findById($command->facilityTypeId);
        if ($entity === null) {
            throw FacilityTypeNotFoundException::withId($command->facilityTypeId);
        }

        if ($entity->isDefault()) {
            throw new \DomainException('Der aktive Standard-/Fallback-Typ kann nicht geloescht werden. Bitte zuerst einen anderen Typ als Standard festlegen.');
        }

        $fallback = $this->facilityTypeRepository->findDefault();
        if ($fallback === null || $fallback->getId() === $entity->getId()) {
            throw new \DomainException('Es steht kein gueltiger Standard-/Fallback-Typ fuer die Umstellung betroffener Einrichtungen zur Verfuegung.');
        }

        $deletedName = $entity->getName();
        $fallbackName = $fallback->getName();
        $reassignedCount = $this->facilityTypeRepository->deleteAndReassignFacilities($entity, $fallback);

        return [
            'deletedName' => $deletedName,
            'fallbackName' => $fallbackName,
            'reassignedCount' => $reassignedCount,
        ];
    }
}
