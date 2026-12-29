<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Port;

use App\AbsenceRequests\Infrastructure\Persistence\Entity\RemoteWorkAuthorizationRequestEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface RemoteWorkRequestRepositoryInterface
{
    public function findById(string $id): ?RemoteWorkAuthorizationRequestEntity;

    public function findByIdForUpdate(string $id): ?RemoteWorkAuthorizationRequestEntity;

    /**
     * @return list<RemoteWorkAuthorizationRequestEntity>
     */
    public function findByFacility(FacilityId $facilityId): array;

    /**
     * @return list<RemoteWorkAuthorizationRequestEntity>
     */
    public function findByFacilityAndStaff(FacilityId $facilityId, StaffId $staffId): array;

    public function hasPendingForStaff(FacilityId $facilityId, StaffId $staffId): bool;

    public function save(RemoteWorkAuthorizationRequestEntity $entity): void;
}
