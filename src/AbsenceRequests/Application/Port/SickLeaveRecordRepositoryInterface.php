<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Port;

use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\SharedKernel\Domain\FacilityId;

interface SickLeaveRecordRepositoryInterface
{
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
    public function findRecentByFacility(FacilityId $facilityId, int $limit = 30): array;

    public function save(SickLeaveRecordEntity $record): void;
}
