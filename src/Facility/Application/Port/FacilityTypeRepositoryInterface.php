<?php

declare(strict_types=1);

namespace App\Facility\Application\Port;

use App\Facility\Infrastructure\Persistence\Entity\FacilityTypeEntity;

interface FacilityTypeRepositoryInterface
{
    public function findById(string $id): ?FacilityTypeEntity;

    public function findByCode(string $code): ?FacilityTypeEntity;

    public function findDefault(): ?FacilityTypeEntity;

    /**
     * @return list<FacilityTypeEntity>
     */
    public function findAllOrdered(): array;

    /**
     * @return array<string, int>
     */
    public function countAssignedFacilitiesByCode(): array;

    public function save(FacilityTypeEntity $facilityType): void;

    public function setAsDefault(FacilityTypeEntity $target): void;

    /**
     * Transactionally reassigns all facilities using $typeToDelete->getCode()
     * to $fallbackType->getCode() and removes $typeToDelete.
     *
     * @return int number of reassigned facilities
     */
    public function deleteAndReassignFacilities(FacilityTypeEntity $typeToDelete, FacilityTypeEntity $fallbackType): int;

    /**
     * Ensures the 3 default types (kita, hort, schule) exist on fresh schemas (e.g. SchemaTool tests).
     */
    public function ensureDefaultsSeeded(): void;
}
