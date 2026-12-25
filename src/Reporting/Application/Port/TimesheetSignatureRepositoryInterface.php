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

    public function save(TimesheetSignatureEntity $signature): void;
}
