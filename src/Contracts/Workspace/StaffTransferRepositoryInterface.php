<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface StaffTransferRepositoryInterface
{
    public function recordTransfer(StaffTransferRecord $record): void;

    public function findById(string $id): ?StaffTransferRecord;

    public function findByStaffId(StaffId $staffId): ?StaffTransferRecord;

    /**
     * @return list<StaffTransferRecord>
     */
    public function findPendingUserRelinks(\DateTimeImmutable $asOfDate): array;

    public function markUserRelinked(string $transferId, \DateTimeImmutable $relinkedAt): void;

    /**
     * @return list<StaffTransferRecord>
     */
    public function findByFacilityId(FacilityId $facilityId): array;
}
