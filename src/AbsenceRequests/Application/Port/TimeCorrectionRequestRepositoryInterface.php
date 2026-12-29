<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Port;

use App\AbsenceRequests\Infrastructure\Persistence\Entity\TimeCorrectionRequestEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface TimeCorrectionRequestRepositoryInterface
{
    public function findById(string $id): ?TimeCorrectionRequestEntity;

    public function findByIdForUpdate(string $id): ?TimeCorrectionRequestEntity;

    /**
     * @return list<TimeCorrectionRequestEntity>
     */
    public function findByFacility(FacilityId $facilityId): array;

    /**
     * @return list<TimeCorrectionRequestEntity>
     */
    public function findByFacilityAndStaff(FacilityId $facilityId, StaffId $staffId): array;

    public function save(TimeCorrectionRequestEntity $request): void;
}
