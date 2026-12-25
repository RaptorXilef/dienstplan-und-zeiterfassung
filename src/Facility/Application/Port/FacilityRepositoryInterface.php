<?php

declare(strict_types=1);

namespace App\Facility\Application\Port;

use App\Facility\Infrastructure\Persistence\Entity\FacilityAreaEntity;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;

interface FacilityRepositoryInterface
{
    public function findById(FacilityId $id): ?FacilityEntity;

    public function findByKioskCode(string $kioskCode): ?FacilityEntity;

    /**
     * @return list<FacilityEntity>
     */
    public function findAllOrdered(): array;

    /**
     * @return list<FacilityEntity>
     */
    public function findByCarrierId(CarrierId $carrierId): array;

    /**
     * @param list<FacilityId> $ids
     *
     * @return list<FacilityEntity>
     */
    public function findByIds(array $ids): array;

    public function findAreaById(AreaId $areaId): ?FacilityAreaEntity;

    public function save(FacilityEntity $facility): void;

    public function delete(FacilityEntity $facility): void;
}
