<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\FacilityTypeDirectoryInterface;
use App\Contracts\Facility\FacilityTypeSummary;
use App\Facility\Application\Port\FacilityTypeRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityTypeEntity;

final readonly class DoctrineFacilityTypeDirectory implements FacilityTypeDirectoryInterface
{
    public function __construct(
        private FacilityTypeRepositoryInterface $facilityTypeRepository,
    ) {
    }

    public function listAll(): array
    {
        $counts = $this->facilityTypeRepository->countAssignedFacilitiesByCode();

        return array_map(
            static fn (FacilityTypeEntity $entity): FacilityTypeSummary => new FacilityTypeSummary(
                id: $entity->getId(),
                code: $entity->getCode(),
                name: $entity->getName(),
                sortOrder: $entity->getSortOrder(),
                isDefault: $entity->isDefault(),
                assignedFacilityCount: $counts[$entity->getCode()] ?? 0,
            ),
            $this->facilityTypeRepository->findAllOrdered(),
        );
    }

    public function findByCode(string $code): ?FacilityTypeSummary
    {
        $entity = $this->facilityTypeRepository->findByCode($code);
        if ($entity === null) {
            return null;
        }

        $counts = $this->facilityTypeRepository->countAssignedFacilitiesByCode();

        return new FacilityTypeSummary(
            id: $entity->getId(),
            code: $entity->getCode(),
            name: $entity->getName(),
            sortOrder: $entity->getSortOrder(),
            isDefault: $entity->isDefault(),
            assignedFacilityCount: $counts[$entity->getCode()] ?? 0,
        );
    }

    public function getDefault(): FacilityTypeSummary
    {
        $default = $this->facilityTypeRepository->findDefault();
        if ($default === null) {
            throw new \RuntimeException('Es ist kein Standard-Einrichtungstyp konfiguriert.');
        }

        $counts = $this->facilityTypeRepository->countAssignedFacilitiesByCode();

        return new FacilityTypeSummary(
            id: $default->getId(),
            code: $default->getCode(),
            name: $default->getName(),
            sortOrder: $default->getSortOrder(),
            isDefault: $default->isDefault(),
            assignedFacilityCount: $counts[$default->getCode()] ?? 0,
        );
    }

    public function resolveLabel(string $code): string
    {
        $found = $this->facilityTypeRepository->findByCode($code);
        if ($found !== null) {
            return $found->getName();
        }

        return FacilityType::fallbackLabel($code);
    }
}
