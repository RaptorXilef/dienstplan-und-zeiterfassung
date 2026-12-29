<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Security;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\StaffHomeFacilityLookupInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\DelegationCeiling;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

/**
 * Narrow, defense-in-depth guard checking whether a facility is the actor's
 * personal home facility via linkedStaffId (within the same carrier).
 *
 * IMPORTANT: Never use this guard to grant management, planner, or sensitive
 * facility-wide permissions. Only strictly own personal self-service routes
 * (own punching, own timesheet/EES, own absence/day-event/swap requests, own
 * personal schedule row, own personal dashboard section) may rely on it.
 */
final readonly class PersonalHomeFacilityGuard
{
    public function __construct(
        private ?StaffHomeFacilityLookupInterface $staffHomeFacilityLookup = null,
        private ?FacilityDirectoryInterface $facilityDirectory = null,
    ) {
    }

    public function isPersonalHomeFacility(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        if (!$actor->isActive()) {
            return false;
        }

        $linkedStaffId = $actor->getLinkedStaffId();
        if ($linkedStaffId === null || $this->staffHomeFacilityLookup === null) {
            return false;
        }

        $homeInfo = $this->staffHomeFacilityLookup->findByStaffId($linkedStaffId);
        if ($homeInfo === null || !$homeInfo->facilityId->equals($facilityId)) {
            return false;
        }

        if ($actor->isSystemAdmin()) {
            return true;
        }

        $resolvedHomeCarrierId = $homeInfo->carrierId ?? $facilityCarrierId;

        if ($actor->highestRole() === UserRole::Carrier || $actor->highestRole() === UserRole::RegionalLead) {
            $actorCarrierId = $actor->carrierId();

            return $actorCarrierId !== null
                && $resolvedHomeCarrierId !== null
                && $actorCarrierId->equals($resolvedHomeCarrierId);
        }

        $actorFacilityId = $actor->getFacilityId();
        if ($actorFacilityId === null) {
            return false;
        }

        if ($actorFacilityId->equals($facilityId)) {
            return true;
        }

        if ($actor->highestRole() !== UserRole::Leitung || $resolvedHomeCarrierId === null) {
            return false;
        }

        $actorFacility = $this->facilityDirectory?->findSummaryById($actorFacilityId);

        return $actorFacility?->carrierId !== null
            && $actorFacility->carrierId->equals($resolvedHomeCarrierId);
    }

    /**
     * Checks whether the actor may perform one of the 4 strictly-own personal self-service
     * actions on their verified same-carrier personal home facility.
     *
     * Respects custom PermissionGroups whenever the permission is part of the role's
     * DelegationCeiling; grants strictly-own access for roles whose ceiling does not include
     * employee-only permission flags (e.g. Leitung for EmployeeViewOwnRecords, or linked
     * Carrier/RegionalLead accounts on their own staff record).
     */
    public function canPerformOwnSelfService(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        Permission $permission,
        ?CarrierId $facilityCarrierId = null,
        ?StaffId $targetStaffId = null,
    ): bool {
        if (!in_array($permission, [
            Permission::TimeTrackingClockOwn,
            Permission::AbsenceRequestSubmitOwn,
            Permission::DayEventSubmitOwn,
            Permission::EmployeeViewOwnRecords,
            Permission::ScheduleViewPublic,
        ], true)) {
            return false;
        }

        if (!$this->isPersonalHomeFacility($actor, $facilityId, $facilityCarrierId)) {
            return false;
        }

        $linkedStaffId = $actor->getLinkedStaffId();
        if ($linkedStaffId === null) {
            return false;
        }

        if ($targetStaffId !== null && !$linkedStaffId->equals($targetStaffId)) {
            return false;
        }

        if ($permission === Permission::EmployeeViewOwnRecords && $targetStaffId === null) {
            return false;
        }

        if ($actor->hasEffectivePermission($permission)) {
            return true;
        }

        return !DelegationCeiling::isAllowedForRole($actor->highestRole(), $permission);
    }
}
