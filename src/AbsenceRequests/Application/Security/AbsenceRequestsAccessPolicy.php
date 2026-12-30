<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Security;

use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Identity\StaffHomeFacilityLookupInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Infrastructure\Security\PersonalHomeFacilityGuard;

final readonly class AbsenceRequestsAccessPolicy
{
    public function __construct(
        private ?RegionalLeadScopeLookupInterface $regionalLeadScopeLookup = null,
        private ?LeadApprovalPolicyInterface $leadApprovalPolicy = null,
        private ?StaffHomeFacilityLookupInterface $staffHomeFacilityLookup = null,
        private ?FacilityDirectoryInterface $facilityDirectory = null,
    ) {
    }

    public function isWithinTenantScope(AuthenticatedActorInterface $actor, FacilitySummary $facility): bool
    {
        if (!$actor->isActive()) {
            return false;
        }

        if ($actor->isSystemAdmin()) {
            return true;
        }

        if ($actor->highestRole() === UserRole::Carrier) {
            $actorCarrierId = $actor->carrierId();

            return $actorCarrierId !== null
                && $facility->carrierId !== null
                && $actorCarrierId->equals($facility->carrierId);
        }

        if ($actor->highestRole() === UserRole::RegionalLead) {
            $actorCarrierId = $actor->carrierId();
            if (
                $actorCarrierId === null
                || $facility->carrierId === null
                || !$actorCarrierId->equals($facility->carrierId)
                || $this->regionalLeadScopeLookup === null
            ) {
                return false;
            }

            return $this->regionalLeadScopeLookup->isFacilityAssigned($actor->getActorUserId(), $facility->id);
        }

        $actorFacilityId = $actor->getFacilityId();

        return $actorFacilityId !== null && $actorFacilityId->equals($facility->id);
    }

    public function canActAsLeadApprover(AuthenticatedActorInterface $actor, FacilitySummary $facility): bool
    {
        return $this->isWithinTenantScope($actor, $facility)
            && ($this->leadApprovalPolicy?->canActorApproveFacilityLeadRequest($actor, $facility->id) ?? false);
    }

    public function canAccessApprovalsQueue(AuthenticatedActorInterface $actor, FacilitySummary $facility): bool
    {
        return $this->canManageRequests($actor, $facility)
            || $this->canActAsLeadApprover($actor, $facility);
    }

    public function canAccessHub(AuthenticatedActorInterface $actor, FacilitySummary $facility): bool
    {
        if ($this->canSubmitOwn($actor, $facility)) {
            return true;
        }

        if (!$this->isWithinTenantScope($actor, $facility)) {
            return false;
        }

        return $this->canManageRequests($actor, $facility)
            || $this->canDecideAnyTimeCorrection($actor, $facility)
            || $this->canActAsLeadApprover($actor, $facility)
            || $this->canAccessAnnualCalendar($actor, $facility);
    }

    public function canSubmitOwn(AuthenticatedActorInterface $actor, FacilitySummary $facility): bool
    {
        if (
            $this->isWithinTenantScope($actor, $facility)
            && $actor->hasEffectivePermission(Permission::AbsenceRequestSubmitOwn)
            && $actor->getLinkedStaffId() !== null
        ) {
            return true;
        }

        return (new PersonalHomeFacilityGuard($this->staffHomeFacilityLookup, $this->facilityDirectory))
            ->canPerformOwnSelfService(
                actor: $actor,
                facilityId: $facility->id,
                permission: Permission::AbsenceRequestSubmitOwn,
                facilityCarrierId: $facility->carrierId,
            );
    }

    public function canManageRequests(AuthenticatedActorInterface $actor, FacilitySummary $facility): bool
    {
        return $this->isWithinTenantScope($actor, $facility)
            && $actor->hasEffectivePermission(Permission::AbsenceRequestManage);
    }

    public function canAccessAnnualCalendar(AuthenticatedActorInterface $actor, FacilitySummary $facility): bool
    {
        if (!$this->isWithinTenantScope($actor, $facility)) {
            return false;
        }

        return $this->canManageRequests($actor, $facility)
            || $this->canActAsLeadApprover($actor, $facility)
            || $actor->hasEffectivePermission(Permission::ScheduleEdit);
    }

    public function isWithinPlanerAreaScope(AuthenticatedActorInterface $actor, ?AreaId $staffAreaId): bool
    {
        if ($actor->highestRole() !== UserRole::Planer) {
            return true;
        }

        $allowedAreaIds = $actor->getAllowedAreaIds();
        if ($allowedAreaIds === []) {
            return true;
        }

        if ($staffAreaId === null) {
            return false;
        }

        foreach ($allowedAreaIds as $allowedAreaId) {
            if ($allowedAreaId->equals($staffAreaId)) {
                return true;
            }
        }

        return false;
    }

    public function canRecordDirectAbsenceForStaff(
        AuthenticatedActorInterface $actor,
        FacilitySummary $facility,
        ?AreaId $staffAreaId,
        ?StaffId $staffId = null,
    ): bool {
        if (!$this->canManageRequests($actor, $facility)) {
            return false;
        }

        if (!$this->isWithinPlanerAreaScope($actor, $staffAreaId)) {
            return false;
        }

        if (
            $staffId !== null
            && $this->leadApprovalPolicy !== null
            && $this->leadApprovalPolicy->requiresLeadApprovalForStaff($facility->id, $staffId)
        ) {
            return $this->leadApprovalPolicy->canActorApproveFacilityLeadRequest($actor, $facility->id);
        }

        return true;
    }

    /**
     * Strict Four-Eyes principle: ONLY the affected employee (matching linkedStaffId) may confirm
     * or dispute a management-recorded absence, including cross-facility home leads via PersonalHomeFacilityGuard.
     */
    public function canRespondToAbsenceRequest(
        AuthenticatedActorInterface $actor,
        FacilitySummary $facility,
        AbsenceRequestEntity $request,
    ): bool {
        $isPersonalHome = (new PersonalHomeFacilityGuard($this->staffHomeFacilityLookup, $this->facilityDirectory))
            ->isPersonalHomeFacility($actor, $facility->id, $facility->carrierId);

        if (!$this->isWithinTenantScope($actor, $facility) && !$isPersonalHome) {
            return false;
        }

        if (!$request->getFacilityId()->equals($facility->id)) {
            return false;
        }

        $linkedStaffId = $actor->getLinkedStaffId();

        return $linkedStaffId !== null && $linkedStaffId->equals($request->getStaffId());
    }

    public function canDecideAbsenceRequestForStaff(
        AuthenticatedActorInterface $actor,
        FacilitySummary $facility,
        StaffId $staffId,
    ): bool {
        if (!$this->isWithinTenantScope($actor, $facility)) {
            return false;
        }

        if ($this->leadApprovalPolicy !== null && $this->leadApprovalPolicy->requiresLeadApprovalForStaff($facility->id, $staffId)) {
            return $this->leadApprovalPolicy->canActorApproveFacilityLeadRequest($actor, $facility->id);
        }

        return $this->canManageRequests($actor, $facility);
    }

    public function canDecideAnyTimeCorrection(AuthenticatedActorInterface $actor, FacilitySummary $facility): bool
    {
        if (!$this->isWithinTenantScope($actor, $facility)) {
            return false;
        }

        return $actor->hasEffectivePermission(Permission::AbsenceRequestManage)
            || $actor->hasEffectivePermission(Permission::TimeTrackingEditRetroactive)
            || $this->canActAsLeadApprover($actor, $facility);
    }

    public function canDecideTimeCorrectionForStaff(
        AuthenticatedActorInterface $actor,
        FacilitySummary $facility,
        ?AreaId $staffAreaId,
        ?StaffId $staffId = null,
    ): bool {
        if (!$this->isWithinTenantScope($actor, $facility)) {
            return false;
        }

        if (
            $staffId !== null
            && $this->leadApprovalPolicy !== null
            && $this->leadApprovalPolicy->requiresLeadApprovalForStaff($facility->id, $staffId)
        ) {
            return $this->leadApprovalPolicy->canActorApproveFacilityLeadRequest($actor, $facility->id);
        }

        if ($actor->hasEffectivePermission(Permission::AbsenceRequestManage)) {
            return true;
        }

        if (!$actor->hasEffectivePermission(Permission::TimeTrackingEditRetroactive)) {
            return false;
        }

        if ($actor->highestRole() !== UserRole::Planer) {
            return true;
        }

        $allowedAreaIds = $actor->getAllowedAreaIds();
        if ($allowedAreaIds === []) {
            return true;
        }

        if ($staffAreaId === null) {
            return false;
        }

        foreach ($allowedAreaIds as $allowedAreaId) {
            if ($allowedAreaId->equals($staffAreaId)) {
                return true;
            }
        }

        return false;
    }
}
