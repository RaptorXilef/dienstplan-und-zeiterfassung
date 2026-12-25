<?php

declare(strict_types=1);

namespace App\Facility\Application\Port;

use App\Facility\Infrastructure\Persistence\Entity\ScheduleCodeTemplateEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;

interface ScheduleCodeTemplateRepositoryInterface
{
    public function findById(string $id): ?ScheduleCodeTemplateEntity;

    /**
     * @return list<ScheduleCodeTemplateEntity>
     */
    public function findByCarrierId(CarrierId $carrierId): array;

    /**
     * @return list<ScheduleCodeTemplateEntity>
     */
    public function findByFacilityId(FacilityId $facilityId): array;

    /**
     * @param list<CarrierId> $carrierIds
     *
     * @return array<string, list<ScheduleCodeTemplateEntity>> Keyed by CarrierId::toString()
     */
    public function findByCarrierIds(array $carrierIds): array;

    /**
     * @param list<FacilityId> $facilityIds
     *
     * @return array<string, list<ScheduleCodeTemplateEntity>> Keyed by FacilityId::toString()
     */
    public function findByFacilityIds(array $facilityIds): array;

    public function save(ScheduleCodeTemplateEntity $template): void;

    public function remove(ScheduleCodeTemplateEntity $template): void;
}
