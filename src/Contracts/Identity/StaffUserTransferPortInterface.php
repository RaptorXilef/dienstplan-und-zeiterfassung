<?php

declare(strict_types=1);

namespace App\Contracts\Identity;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;

interface StaffUserTransferPortInterface
{
    public function findLinkedUserSummaryByStaff(FacilityId $facilityId, StaffId $staffId): ?LinkedUserTransferSummary;

    /**
     * Atomically rebinds a linked user account from source facility/staff to target facility/staff
     * while preserving credentials, MFA/TOTP, passkeys, fictional-email flag, and UI preferences.
     * Clears stale planner allowed_area_ids that belong to the previous facility.
     */
    public function relinkUserToTransferredStaff(
        FacilityId $sourceFacilityId,
        StaffId $sourceStaffId,
        FacilityId $targetFacilityId,
        StaffId $targetStaffId,
    ): ?UserId;
}
