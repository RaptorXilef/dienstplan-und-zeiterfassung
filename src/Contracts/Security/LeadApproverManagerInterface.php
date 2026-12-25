<?php

declare(strict_types=1);

namespace App\Contracts\Security;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;

interface LeadApproverManagerInterface
{
    /**
     * @return list<UserId> Raw persisted user IDs (for settings UI & cleanup auditing)
     */
    public function findPersistedApproverUserIds(FacilityId $facilityId): array;

    /**
     * Eligible active ROLE_CARRIER (of carrier) + ROLE_REGIONAL_LEAD (assigned to facility) candidates.
     *
     * @return list<array{id: string, displayName: string, email: string, roleValue: string, roleLabel: string}>
     */
    public function findEligibleApproverCandidates(FacilityId $facilityId): array;

    /**
     * Currently active & eligible assigned approvers for display in read-only or management UI.
     *
     * @return list<array{id: string, displayName: string, roleValue: string, roleLabel: string}>
     */
    public function findActiveApproverSummaries(FacilityId $facilityId): array;

    /**
     * Batch lookup returning facility ID strings among $facilityIds where $userId is an active,
     * eligible persisted approver (eliminates N+1 lookups on facility list views).
     *
     * @param list<FacilityId> $facilityIds
     *
     * @return list<string>
     */
    public function findActiveApproverFacilityIdsForUser(UserId $userId, array $facilityIds): array;

    /**
     * @param list<UserId> $userIds
     */
    public function replaceApprovers(FacilityId $facilityId, array $userIds): void;

    public function clearForFacility(FacilityId $facilityId): int;

    public function clearForUser(UserId $userId): int;

    /**
     * @param list<FacilityId> $retainedFacilityIds
     */
    public function clearForUserExceptFacilities(UserId $userId, array $retainedFacilityIds): int;
}
