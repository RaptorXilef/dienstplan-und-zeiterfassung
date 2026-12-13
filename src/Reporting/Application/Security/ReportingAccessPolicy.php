<?php

declare(strict_types=1);

namespace App\Reporting\Application\Security;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class ReportingAccessPolicy
{
    public const string MASKED_ABSENCE_LABEL = 'Abwesend';

    public function canAccessFacility(AuthenticatedActorInterface $actor, FacilityId $facilityId): bool
    {
        if (!$actor->isActive()) {
            return false;
        }

        if ($actor->isSystemAdmin()) {
            return true;
        }

        $actorFacilityId = $actor->getFacilityId();

        return $actorFacilityId !== null && $actorFacilityId->equals($facilityId);
    }

    public function canViewSensitiveReports(AuthenticatedActorInterface $actor, FacilityId $facilityId): bool
    {
        if (!$this->canAccessFacility($actor, $facilityId)) {
            return false;
        }

        return in_array($actor->getPrimaryRole(), [UserRole::Admin, UserRole::Leitung], true);
    }

    public function canViewTimesheet(AuthenticatedActorInterface $actor, FacilityId $facilityId, StaffId $staffId): bool
    {
        if (!$this->canAccessFacility($actor, $facilityId)) {
            return false;
        }

        if ($this->canViewSensitiveReports($actor, $facilityId)) {
            return true;
        }

        if ($actor->getPrimaryRole() !== UserRole::Mitarbeiter) {
            return false;
        }

        $linkedStaffId = $actor->getLinkedStaffId();

        return $linkedStaffId !== null && $linkedStaffId->equals($staffId);
    }

    public function canEditTimesheetRemarks(AuthenticatedActorInterface $actor, FacilityId $facilityId): bool
    {
        return $this->canViewSensitiveReports($actor, $facilityId);
    }

    public function canViewEmployeePeriodSchedule(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        StaffMemberRecord $staff,
    ): bool {
        if (!$this->canAccessFacility($actor, $facilityId)) {
            return false;
        }

        return match ($actor->getPrimaryRole()) {
            UserRole::Admin, UserRole::Leitung => true,
            UserRole::Mitarbeiter => $this->isOwnStaff($actor, $staff->id),
            UserRole::Planer => $this->isAreaAllowedForPlaner($actor, $staff->areaId),
        };
    }

    public function canViewAreaInAreaSchedule(AuthenticatedActorInterface $actor, FacilityId $facilityId, ?AreaId $areaId): bool
    {
        if (!$this->canAccessFacility($actor, $facilityId)) {
            return false;
        }

        if ($actor->getPrimaryRole() !== UserRole::Planer) {
            return true;
        }

        return $this->isAreaAllowedForPlaner($actor, $areaId);
    }

    public function isOwnStaff(AuthenticatedActorInterface $actor, StaffId $staffId): bool
    {
        $linkedStaffId = $actor->getLinkedStaffId();

        return $linkedStaffId !== null && $linkedStaffId->equals($staffId);
    }

    public function shouldMaskSensitiveNote(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        StaffMemberRecord $staff,
    ): bool {
        if ($this->canViewSensitiveReports($actor, $facilityId)) {
            return false;
        }

        if ($this->isOwnStaff($actor, $staff->id)) {
            return false;
        }

        if ($actor->getPrimaryRole() === UserRole::Mitarbeiter) {
            return true;
        }

        return !$this->isAreaAllowedForPlaner($actor, $staff->areaId);
    }

    private function isAreaAllowedForPlaner(AuthenticatedActorInterface $actor, ?AreaId $areaId): bool
    {
        $allowedAreaIds = $actor->getAllowedAreaIds();
        if ($allowedAreaIds === []) {
            return true;
        }

        if ($areaId === null) {
            return false;
        }

        foreach ($allowedAreaIds as $allowedAreaId) {
            if ($allowedAreaId->equals($areaId)) {
                return true;
            }
        }

        return false;
    }
}
