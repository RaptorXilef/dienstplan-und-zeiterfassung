<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Port;

use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface AbsenceRequestRepositoryInterface
{
    public function findById(string $id): ?AbsenceRequestEntity;

    public function findByIdForUpdate(string $id): ?AbsenceRequestEntity;

    /**
     * @return list<AbsenceRequestEntity>
     */
    public function findByFacility(FacilityId $facilityId): array;

    /**
     * @return list<AbsenceRequestEntity>
     */
    public function findByFacilityAndStaff(FacilityId $facilityId, StaffId $staffId): array;

    /**
     * @return list<AbsenceRequestEntity>
     */
    public function findApprovedOverlappingRange(
        FacilityId $facilityId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
    ): array;

    /**
     * Batch-loads all facility absence requests overlapping [fromDate..toDate] matching any of the given statuses.
     *
     * @param list<AbsenceRequestStatus> $statuses
     *
     * @return list<AbsenceRequestEntity>
     */
    public function findOverlappingRangeByStatuses(
        FacilityId $facilityId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
        array $statuses,
    ): array;

    /**
     * @return list<AbsenceRequestEntity>
     */
    public function findActiveOverlappingForStaff(
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
    ): array;

    public function save(AbsenceRequestEntity $request): void;
}
