<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Port;

use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface SickLeaveRecordRepositoryInterface
{
    public function findById(string $id): ?SickLeaveRecordEntity;

    public function findByIdForUpdate(string $id): ?SickLeaveRecordEntity;

    /**
     * @return list<SickLeaveRecordEntity>
     */
    public function findByFacilityAndStaff(FacilityId $facilityId, StaffId $staffId): array;

    /**
     * @return list<SickLeaveRecordEntity>
     */
    public function findActiveKarenzByFacility(FacilityId $facilityId): array;

    /**
     * @return list<SickLeaveRecordEntity>
     */
    public function findOverlappingRange(
        FacilityId $facilityId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
    ): array;

    /**
     * @return list<SickLeaveRecordEntity>
     */
    public function findOverlappingForStaff(
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
    ): array;

    /**
     * @return list<SickLeaveRecordEntity>
     */
    public function findRecentByFacility(FacilityId $facilityId, int $limit = 30): array;

    public function save(SickLeaveRecordEntity $record): void;
}
