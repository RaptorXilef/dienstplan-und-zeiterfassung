<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\Port;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;

interface TimeRecordRepositoryInterface
{
    public function findById(string $id): ?TimeRecordEntity;

    public function findByFacilityStaffAndDate(
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $workDate,
    ): ?TimeRecordEntity;

    public function findByFacilityStaffAndDateForUpdate(
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $workDate,
    ): ?TimeRecordEntity;

    public function lockForUpdate(TimeRecordEntity $record): void;

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function runInTransaction(callable $operation): mixed;

    /**
     * @return list<TimeRecordEntity>
     */
    public function findByFacilityAndStaffInRange(
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
    ): array;

    /**
     * @return list<TimeRecordEntity>
     */
    public function findPendingOrDisputedForStaff(
        FacilityId $facilityId,
        StaffId $staffId,
    ): array;

    /**
     * @return list<TimeRecordEntity>
     */
    public function findByFacilityInRange(
        FacilityId $facilityId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
    ): array;

    /**
     * @return list<TimeRecordEntity>
     */
    public function findCheckedOutByFacilityInDateRange(
        FacilityId $facilityId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
    ): array;

    /**
     * @return list<TimeRecordEntity>
     */
    public function findOpenBeforeDateForStaff(
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $beforeDate,
    ): array;

    /**
     * @return list<TimeRecordEntity>
     */
    public function findOpenBeforeDateByFacility(
        FacilityId $facilityId,
        \DateTimeImmutable $beforeDate,
    ): array;

    public function save(TimeRecordEntity $record): void;
}
