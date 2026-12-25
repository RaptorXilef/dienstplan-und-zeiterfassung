<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface StaffSecondmentLookupInterface
{
    /**
     * @return list<StaffSecondmentRecord>
     */
    public function findActiveForSourceFacilityInRange(FacilityId $sourceFacilityId, string $fromIso, string $toIso): array;

    /**
     * @return list<StaffSecondmentRecord>
     */
    public function findActiveForTargetFacilityInRange(FacilityId $targetFacilityId, string $fromIso, string $toIso): array;

    public function findActiveForStaffOnDate(StaffId $staffId, string $dateIso): ?StaffSecondmentRecord;

    /**
     * @return list<StaffSecondmentRecord>
     */
    public function findActiveForStaffInRange(StaffId $staffId, string $fromIso, string $toIso): array;

    /**
     * @return list<StaffSecondmentRecord>
     */
    public function listForFacility(FacilityId $facilityId): array;
}
