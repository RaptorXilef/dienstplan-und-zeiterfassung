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
     * Combined check: isLeadApprovalRequiredForFacility($facilityId) && staff is linked to a facility lead.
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
     * True for assigned ROLE_REGIONAL_LEAD, ROLE_CARRIER (own carrier of facility), ROLE_ADMIN, ROLE_SUPER_ADMIN
     * ONLY when facility belongs to a carrier (carrier_id !== null).
     * STRICTLY false for ROLE_LEITUNG, unassigned ROLE_REGIONAL_LEAD, ROLE_PLANER, ROLE_MITARBEITER.
     */
    public function canConfigureFacilityLeadApproval(AuthenticatedActorInterface $actor, FacilityId $facilityId): bool;

    /**
     * Batch-evaluates lead-approval permissions for a list of facilities in O(1) queries.
     *
     * @param list<FacilityId> $facilityIds
     *
     * @return array<string, array{canApprove: bool, canConfigure: bool}> Keyed by FacilityId::toString()
     */
    public function evaluatePermissionsForFacilities(AuthenticatedActorInterface $actor, array $facilityIds): array;
}
