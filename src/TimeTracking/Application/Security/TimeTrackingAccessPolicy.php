<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\Security;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Identity\StaffHomeFacilityLookupInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Infrastructure\Security\PersonalHomeFacilityGuard;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;

final readonly class TimeTrackingAccessPolicy
{
    public function __construct(
        private ?RegionalLeadScopeLookupInterface $regionalLeadScopeLookup = null,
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

    public function canAccessDashboard(AuthenticatedActorInterface $actor, FacilitySummary $facility): bool
    {
        if ($this->isWithinTenantScope($actor, $facility)) {
            return $actor->hasEffectivePermission(Permission::FacilityView)
                || $actor->hasEffectivePermission(Permission::TimeTrackingClockOwn)
                || $actor->hasEffectivePermission(Permission::TimeTrackingViewAll);
        }

        return (new PersonalHomeFacilityGuard($this->staffHomeFacilityLookup, $this->facilityDirectory))
            ->canPerformOwnSelfService(
                actor: $actor,
                facilityId: $facility->id,
                permission: Permission::TimeTrackingClockOwn,
                facilityCarrierId: $facility->carrierId,
            );
    }

    public function canClockOwn(AuthenticatedActorInterface $actor, FacilitySummary $facility): bool
    {
        if (
            $this->isWithinTenantScope($actor, $facility)
            && $actor->hasEffectivePermission(Permission::TimeTrackingClockOwn)
            && $actor->getLinkedStaffId() !== null
        ) {
            return true;
        }

        return (new PersonalHomeFacilityGuard($this->staffHomeFacilityLookup, $this->facilityDirectory))
            ->canPerformOwnSelfService(
                actor: $actor,
                facilityId: $facility->id,
                permission: Permission::TimeTrackingClockOwn,
                facilityCarrierId: $facility->carrierId,
            );
    }

    public function canViewAll(AuthenticatedActorInterface $actor, FacilitySummary $facility): bool
    {
        if (!$this->isWithinTenantScope($actor, $facility)) {
            return false;
        }

        return $actor->hasEffectivePermission(Permission::TimeTrackingViewAll);
    }

    public function canViewStaffInOverview(
        AuthenticatedActorInterface $actor,
        FacilitySummary $facility,
        ?AreaId $staffAreaId,
    ): bool {
        if (!$this->canViewAll($actor, $facility)) {
            return false;
        }

        return $this->isWithinPlanerAreaScope($actor, $staffAreaId);
    }

    public function canEditAnyRetroactive(AuthenticatedActorInterface $actor, FacilitySummary $facility): bool
    {
        if (!$this->isWithinTenantScope($actor, $facility)) {
            return false;
        }

        return $actor->hasEffectivePermission(Permission::TimeTrackingEditRetroactive);
    }

    public function canManageOvertimeCredits(AuthenticatedActorInterface $actor, FacilitySummary $facility): bool
    {
        if (!$this->isWithinTenantScope($actor, $facility)) {
            return false;
        }

        return $actor->hasEffectivePermission(Permission::OvertimeCreditManage);
    }

    public function canEditRetroactiveForStaff(
        AuthenticatedActorInterface $actor,
        FacilitySummary $facility,
        ?AreaId $staffAreaId,
    ): bool {
        if (!$this->canEditAnyRetroactive($actor, $facility)) {
            return false;
        }

        return $this->isWithinPlanerAreaScope($actor, $staffAreaId);
    }

    /**
     * Strict Four-Eyes principle: ONLY the affected employee (matching linkedStaffId) may confirm or dispute an edit.
     */
    public function canRespondToRecord(
        AuthenticatedActorInterface $actor,
        FacilitySummary $facility,
        TimeRecordEntity $record,
    ): bool {
        if (!$this->isWithinTenantScope($actor, $facility) && !$this->isPersonalHomeFacilityAccess($actor, $facility)) {
            return false;
        }

        if (!$record->getFacilityId()->equals($facility->id)) {
            return false;
        }

        $linkedStaffId = $actor->getLinkedStaffId();

        return $linkedStaffId !== null && $linkedStaffId->equals($record->getStaffId());
    }

    private function isPersonalHomeFacilityAccess(AuthenticatedActorInterface $actor, FacilitySummary $facility): bool
    {
        return (new PersonalHomeFacilityGuard($this->staffHomeFacilityLookup, $this->facilityDirectory))
            ->isPersonalHomeFacility($actor, $facility->id, $facility->carrierId);
    }

    private function isWithinPlanerAreaScope(AuthenticatedActorInterface $actor, ?AreaId $staffAreaId): bool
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
}
