<?php

declare(strict_types=1);

namespace App\Contracts\Security;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;

interface LeadApprovalPolicyInterface
{
    /**
     * Returns true ONLY if facility exists, has a non-null carrierId, AND lead_approval_required = true.
     */
    public function isLeadApprovalRequiredForFacility(FacilityId $facilityId): bool;

    /**
     * True if $staffId is linked to at least one ROLE_LEITUNG account of $facilityId.
     */
    public function isStaffLinkedToFacilityLead(FacilityId $facilityId, StaffId $staffId): bool;

    /**
     * True if $requesterUserId belongs to a ROLE_LEITUNG account of $facilityId.
     */
    public function isUserFacilityLead(FacilityId $facilityId, UserId $requesterUserId): bool;

    /**
     * Combined check: isLeadApprovalRequiredForFacility($facilityId) && isStaffLinkedToFacilityLead($facilityId, $staffId).
     */
    public function requiresLeadApprovalForStaff(FacilityId $facilityId, StaffId $staffId): bool;

    /**
     * Returns ONLY currently effectively active, eligible approver UserIds from facility_lead_approvers:
     * - ROLE_CARRIER with carrierId === facility.carrierId, OR
     * - ROLE_REGIONAL_LEAD with carrierId === facility.carrierId AND assigned to $facilityId in user_regional_facilities.
     *
     * @return list<UserId>
     */
    public function assignedApproverUserIds(FacilityId $facilityId): array;

    /**
     * Active ROLE_ADMIN and ROLE_SUPER_ADMIN user IDs used ONLY when lead_approval_required = true
     * and assignedApproverUserIds($facilityId) is empty (deadlock emergency fallback).
     *
     * @return list<UserId>
     */
    public function emergencyFallbackAdminUserIds(): array;

    /**
     * Checks if $actor is permitted to approve/reject a ROLE_LEITUNG request for $facilityId
     * when lead_approval_required = true.
     */
    public function canActorApproveFacilityLeadRequest(AuthenticatedActorInterface $actor, FacilityId $facilityId): bool;

    /**
     * True when lead_approval_required = true AND assignedApproverUserIds($facilityId) === [].
     */
    public function isEmergencyFallbackActive(FacilityId $facilityId): bool;

    /**
     * True for ROLE_CARRIER (own carrier of facility), ROLE_ADMIN, ROLE_SUPER_ADMIN
     * ONLY when facility belongs to a carrier (carrier_id !== null).
     * STRICTLY false for ROLE_LEITUNG, ROLE_REGIONAL_LEAD, ROLE_PLANER, ROLE_MITARBEITER.
     */
    public function canConfigureFacilityLeadApproval(AuthenticatedActorInterface $actor, FacilityId $facilityId): bool;
}
