<?php

declare(strict_types=1);

namespace App\Reporting\Application\Port;

use App\Reporting\Infrastructure\Persistence\Entity\TimesheetSignatureEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface TimesheetSignatureRepositoryInterface
{
    public function findActiveForMonth(
        FacilityId $facilityId,
        StaffId $staffId,
        int $year,
        int $month,
    ): ?TimesheetSignatureEntity;

    public function findActiveForMonthForUpdate(
        FacilityId $facilityId,
        StaffId $staffId,
        int $year,
        int $month,
    ): ?TimesheetSignatureEntity;

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function runInTransaction(callable $operation): mixed;

    public function findByRevisionForMonth(
        FacilityId $facilityId,
        StaffId $staffId,
        int $year,
        int $month,
        int $revision,
    ): ?TimesheetSignatureEntity;

    /**
     * @return list<TimesheetSignatureEntity>
     */
    public function findAllForMonth(
        FacilityId $facilityId,
        StaffId $staffId,
        int $year,
        int $month,
    ): array;

    /**
     * @return array<string, TimesheetSignatureEntity> Keyed by staffId string
     */
    public function findActiveForFacilityMonth(
        FacilityId $facilityId,
        int $year,
        int $month,
    ): array;

    /**
     * @param list<array{year: int, month: int}> $yearMonths
     *
     * @return array<string, TimesheetSignatureEntity> Keyed by "YYYY-MM"
     */
    public function findActiveForStaffMonths(
        FacilityId $facilityId,
        StaffId $staffId,
        array $yearMonths,
    ): array;

    /**
     * @return list<TimesheetSignatureEntity>
     */
    public function findAllActiveForStaff(
        FacilityId $facilityId,
        StaffId $staffId,
    ): array;

    /**
     * @return list<TimesheetSignatureEntity>
     */
    public function findAllActiveForFacility(
        FacilityId $facilityId,
    ): array;

    public function save(TimesheetSignatureEntity $signature): void;
}
