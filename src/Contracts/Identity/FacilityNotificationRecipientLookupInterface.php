<?php

declare(strict_types=1);

namespace App\Contracts\Identity;

use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;

interface FacilityNotificationRecipientLookupInterface
{
    public function findUserIdForLinkedStaff(FacilityId $facilityId, StaffId $staffId): ?UserId;

    /**
     * Batch-resolves active linked user IDs for a list of staff members within a facility
     * in a single query, keyed by staffId string.
     *
     * @param list<StaffId> $staffIds
     *
     * @return array<string, UserId>
     */
    public function findUserIdsForLinkedStaffIds(FacilityId $facilityId, array $staffIds): array;

    /**
     * Returns active ROLE_LEITUNG users of the facility plus active ROLE_PLANER
     * users of the facility whose allowedAreaIds is empty or contains $areaId,
     * plus active system admins who explicitly opted into routine facility notifications.
     *
     * @return list<UserId>
     */
    public function findPlannerAndLeitungUserIds(FacilityId $facilityId, ?AreaId $areaId): array;

    /**
     * Returns active facility users authorized to receive sensitive Art. 9 schedule/health
     * notifications (requires effective Permission::ScheduleViewSensitive; for ROLE_PLANER
     * additionally scoped to allowedAreaIds empty or containing $areaId). Never includes
     * out-of-facility global admins.
     *
     * @return list<UserId>
     */
    public function findSensitiveFacilityRecipientIds(FacilityId $facilityId, ?AreaId $areaId): array;

    /**
     * Returns active ROLE_ADMIN and ROLE_SUPER_ADMIN users who explicitly enabled
     * the routine facility notifications opt-in toggle (default OFF).
     *
     * @return list<UserId>
     */
    public function findOptInAdminUserIds(): array;
}
