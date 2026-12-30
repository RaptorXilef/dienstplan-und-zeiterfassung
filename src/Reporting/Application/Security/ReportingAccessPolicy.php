<?php

declare(strict_types=1);

namespace App\Reporting\Application\Security;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\StaffHomeFacilityLookupInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\DelegationCeiling;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Infrastructure\Security\PersonalHomeFacilityGuard;

final readonly class ReportingAccessPolicy
{
    public const string MASKED_ABSENCE_LABEL = 'Abwesend';

    public function __construct(
        private ?RegionalLeadScopeLookupInterface $regionalLeadScopeLookup = null,
        private ?StaffHomeFacilityLookupInterface $staffHomeFacilityLookup = null,
        private ?FacilityDirectoryInterface $facilityDirectory = null,
    ) {
    }

    public function canAccessPersonalHomeFacility(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        return $this->personalHomeGuard()->isPersonalHomeFacility($actor, $facilityId, $facilityCarrierId);
    }

    private function personalHomeGuard(): PersonalHomeFacilityGuard
    {
        return new PersonalHomeFacilityGuard($this->staffHomeFacilityLookup, $this->facilityDirectory);
    }

    public function canAccessFacility(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        if (!$actor->isActive()) {
            return false;
        }

        if ($actor->isSystemAdmin()) {
            return true;
        }

        if ($actor->highestRole() === UserRole::Carrier) {
            $actorCarrierId = $actor->carrierId();

            return $actorCarrierId !== null
                && $facilityCarrierId !== null
                && $actorCarrierId->equals($facilityCarrierId);
        }

        if ($actor->highestRole() === UserRole::RegionalLead) {
            $actorCarrierId = $actor->carrierId();
            if (
                $actorCarrierId === null
                || $facilityCarrierId === null
                || !$actorCarrierId->equals($facilityCarrierId)
                || $this->regionalLeadScopeLookup === null
            ) {
                return false;
            }

            return $this->regionalLeadScopeLookup->isFacilityAssigned($actor->getActorUserId(), $facilityId);
        }

        $actorFacilityId = $actor->getFacilityId();

        return $actorFacilityId !== null && $actorFacilityId->equals($facilityId);
    }

    public function canViewSensitiveReports(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        if (!$this->canAccessFacility($actor, $facilityId, $facilityCarrierId)) {
            return false;
        }

        return $actor->hasEffectivePermission(Permission::ScheduleViewSensitive);
    }

    public function canViewAnnualSummary(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        if (!$this->canAccessFacility($actor, $facilityId, $facilityCarrierId)) {
            return false;
        }

        return $actor->hasEffectivePermission(Permission::ReportViewAnnual);
    }

    public function canRunYearRollover(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        if (!$this->canAccessFacility($actor, $facilityId, $facilityCarrierId)) {
            return false;
        }

        return $actor->hasEffectivePermission(Permission::ReportRunYearRollover);
    }

    public function canViewTimesheet(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        StaffId $staffId,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        if ($this->canAccessFacility($actor, $facilityId, $facilityCarrierId)) {
            if ($this->canViewSensitiveReports($actor, $facilityId, $facilityCarrierId)) {
                return true;
            }

            if (!$actor->hasEffectivePermission(Permission::EmployeeViewOwnRecords)) {
                return false;
            }

            return $this->isOwnStaff($actor, $staffId);
        }

        return (new PersonalHomeFacilityGuard($this->staffHomeFacilityLookup, $this->facilityDirectory))
            ->canPerformOwnSelfService(
                actor: $actor,
                facilityId: $facilityId,
                permission: Permission::EmployeeViewOwnRecords,
                facilityCarrierId: $facilityCarrierId,
                targetStaffId: $staffId,
            );
    }

    public function canViewBulkMonthlyTimesheet(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        if (!$this->canViewSensitiveReports($actor, $facilityId, $facilityCarrierId)) {
            return false;
        }

        return in_array(
            $actor->highestRole(),
            [UserRole::Leitung, UserRole::RegionalLead, UserRole::Carrier, UserRole::Admin, UserRole::SuperAdmin],
            true,
        );
    }

    public function canExportWeeklySchedulePdf(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        if (!$this->canAccessFacility($actor, $facilityId, $facilityCarrierId)) {
            return false;
        }

        return in_array(
            $actor->highestRole(),
            [UserRole::Planer, UserRole::Leitung, UserRole::RegionalLead, UserRole::Carrier, UserRole::Admin, UserRole::SuperAdmin],
            true,
        );
    }

    public function canViewDraftWeeklySchedulePdf(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        if (!$this->canAccessFacility($actor, $facilityId, $facilityCarrierId)) {
            return false;
        }

        if ($actor->highestRole() === UserRole::Mitarbeiter) {
            return false;
        }

        return $actor->hasEffectivePermission(Permission::ScheduleEdit)
            || $actor->hasEffectivePermission(Permission::ScheduleViewSensitive);
    }

    public function canExportEmployeeTeamWeeklySchedulePdf(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        bool $employeesCanViewTeamSchedule,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        if (!$employeesCanViewTeamSchedule) {
            return false;
        }

        if (!$this->canAccessFacility($actor, $facilityId, $facilityCarrierId)) {
            return false;
        }

        return $actor->highestRole() === UserRole::Mitarbeiter;
    }

    public function canExportPersonalWeeklySchedulePdfForTarget(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        StaffId $targetStaffId,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        if (!$actor->isActive()) {
            return false;
        }

        if ($actor->highestRole() === UserRole::Mitarbeiter) {
            if (!$this->isOwnStaff($actor, $targetStaffId)) {
                return false;
            }

            if ($this->canAccessFacility($actor, $facilityId, $facilityCarrierId)) {
                return $actor->hasEffectivePermission(Permission::ScheduleViewPublic);
            }

            return $this->personalHomeGuard()->canPerformOwnSelfService(
                actor: $actor,
                facilityId: $facilityId,
                permission: Permission::ScheduleViewPublic,
                facilityCarrierId: $facilityCarrierId,
                targetStaffId: $targetStaffId,
            );
        }

        if ($this->canAccessFacility($actor, $facilityId, $facilityCarrierId)) {
            return true;
        }

        return $this->personalHomeGuard()->canPerformOwnSelfService(
            actor: $actor,
            facilityId: $facilityId,
            permission: Permission::ScheduleViewPublic,
            facilityCarrierId: $facilityCarrierId,
            targetStaffId: $targetStaffId,
        );
    }

    public function canViewFacilityFunctions(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        if (!$this->canAccessFacility($actor, $facilityId, $facilityCarrierId)) {
            return false;
        }

        if (!in_array(
            $actor->highestRole(),
            [UserRole::Planer, UserRole::Leitung, UserRole::RegionalLead, UserRole::Carrier, UserRole::Admin, UserRole::SuperAdmin],
            true,
        )) {
            return false;
        }

        return $actor->hasEffectivePermission(Permission::StaffViewPlanningData);
    }

    public function canViewRegionalFunctions(AuthenticatedActorInterface $actor): bool
    {
        return $actor->isActive()
            && $actor->highestRole() === UserRole::RegionalLead
            && $actor->carrierId() !== null
            && $actor->hasEffectivePermission(Permission::StaffViewPlanningData);
    }

    public function canViewCarrierFunctions(
        AuthenticatedActorInterface $actor,
        CarrierId $carrierId,
    ): bool {
        if (!$actor->isActive() || !$actor->hasEffectivePermission(Permission::StaffViewPlanningData)) {
            return false;
        }

        if ($actor->isSystemAdmin()) {
            return true;
        }

        return $actor->highestRole() === UserRole::Carrier
            && $actor->carrierId() !== null
            && $actor->carrierId()->equals($carrierId);
    }

    public function canViewRegionalDashboard(AuthenticatedActorInterface $actor): bool
    {
        return $actor->isActive()
            && $actor->highestRole() === UserRole::RegionalLead
            && $actor->carrierId() !== null
            && $actor->hasEffectivePermission(Permission::FacilityView);
    }

    public function canViewCarrierDashboard(
        AuthenticatedActorInterface $actor,
        CarrierId $carrierId,
    ): bool {
        if (!$actor->isActive() || !$actor->hasEffectivePermission(Permission::FacilityView)) {
            return false;
        }

        if ($actor->isSystemAdmin()) {
            return true;
        }

        return $actor->highestRole() === UserRole::Carrier
            && $actor->carrierId() !== null
            && $actor->carrierId()->equals($carrierId);
    }

    public function canIncludeStaffInFunctionOverview(
        AuthenticatedActorInterface $actor,
        StaffMemberRecord $staff,
    ): bool {
        if ($actor->highestRole() !== UserRole::Planer) {
            return true;
        }

        return $this->isAreaAllowedForPlaner($actor, $staff->areaId);
    }

    public function maxWeeklySchedulePdfDetailLevel(AuthenticatedActorInterface $actor): int
    {
        if ($actor->hasEffectivePermission(Permission::ScheduleViewSensitive)) {
            return 6;
        }

        if ($actor->hasEffectivePermission(Permission::StaffViewPlanningData)) {
            return 3;
        }

        return 1;
    }

    public function canEditTimesheetRemarks(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        return $this->canViewSensitiveReports($actor, $facilityId, $facilityCarrierId)
            && $actor->hasEffectivePermission(Permission::ScheduleEdit);
    }

    public function canEditEmployeeOwnTimesheetRemarks(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        StaffId $staffId,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        if ($this->canAccessFacility($actor, $facilityId, $facilityCarrierId)) {
            if ($this->canEditTimesheetRemarks($actor, $facilityId, $facilityCarrierId)) {
                return true;
            }

            return $actor->hasEffectivePermission(Permission::EmployeeViewOwnRecords)
                && $this->isOwnStaff($actor, $staffId);
        }

        return (new PersonalHomeFacilityGuard($this->staffHomeFacilityLookup, $this->facilityDirectory))
            ->canPerformOwnSelfService(
                actor: $actor,
                facilityId: $facilityId,
                permission: Permission::EmployeeViewOwnRecords,
                facilityCarrierId: $facilityCarrierId,
                targetStaffId: $staffId,
            );
    }

    public function canViewEmployeePeriodSchedule(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        StaffMemberRecord $staff,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        if (!$this->canAccessFacility($actor, $facilityId, $facilityCarrierId)) {
            return $this->personalHomeGuard()->canPerformOwnSelfService(
                actor: $actor,
                facilityId: $facilityId,
                permission: Permission::EmployeeViewOwnRecords,
                facilityCarrierId: $facilityCarrierId,
                targetStaffId: $staff->id,
            );
        }

        if ($actor->hasEffectivePermission(Permission::ScheduleViewSensitive)) {
            return true;
        }

        return match ($actor->highestRole()) {
            UserRole::Mitarbeiter => $this->isOwnStaff($actor, $staff->id)
                && $actor->hasEffectivePermission(Permission::EmployeeViewOwnRecords),
            UserRole::Planer => $this->isAreaAllowedForPlaner($actor, $staff->areaId)
                || ($this->isOwnStaff($actor, $staff->id) && $actor->hasEffectivePermission(Permission::EmployeeViewOwnRecords)),
            default => false,
        };
    }

    public function canViewPersonalCalendar(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        StaffMemberRecord $staff,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        if (!$this->canAccessFacility($actor, $facilityId, $facilityCarrierId)) {
            return $this->personalHomeGuard()->canPerformOwnSelfService(
                actor: $actor,
                facilityId: $facilityId,
                permission: Permission::EmployeeViewOwnRecords,
                facilityCarrierId: $facilityCarrierId,
                targetStaffId: $staff->id,
            );
        }

        if ($actor->hasEffectivePermission(Permission::ScheduleViewSensitive)) {
            return true;
        }

        if ($this->isOwnStaff($actor, $staff->id)) {
            return $actor->hasEffectivePermission(Permission::EmployeeViewOwnRecords)
                || !DelegationCeiling::isAllowedForRole($actor->highestRole(), Permission::EmployeeViewOwnRecords);
        }

        return match ($actor->highestRole()) {
            UserRole::Planer => $this->isAreaAllowedForPlaner($actor, $staff->areaId),
            default => false,
        };
    }

    public function canViewAreaInAreaSchedule(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        ?AreaId $areaId,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        if (!$this->canAccessFacility($actor, $facilityId, $facilityCarrierId)) {
            return false;
        }

        if ($actor->highestRole() !== UserRole::Planer) {
            return true;
        }

        return $this->isAreaAllowedForPlaner($actor, $areaId);
    }

    public function isOwnStaff(AuthenticatedActorInterface $actor, StaffId $staffId): bool
    {
        $linkedStaffId = $actor->getLinkedStaffId();

        return $linkedStaffId !== null && $linkedStaffId->equals($staffId);
    }

    public function canPerformOwnSelfServiceAction(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        Permission $permission,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        if ($this->canAccessFacility($actor, $facilityId, $facilityCarrierId) && $actor->hasEffectivePermission($permission)) {
            return true;
        }

        return $this->personalHomeGuard()->canPerformOwnSelfService(
            actor: $actor,
            facilityId: $facilityId,
            permission: $permission,
            facilityCarrierId: $facilityCarrierId,
            targetStaffId: $actor->getLinkedStaffId(),
        );
    }

    public function shouldMaskSensitiveNote(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        StaffMemberRecord $staff,
        ?CarrierId $facilityCarrierId = null,
    ): bool {
        if ($this->canViewSensitiveReports($actor, $facilityId, $facilityCarrierId)) {
            return false;
        }

        if ($this->isOwnStaff($actor, $staff->id)) {
            return false;
        }

        if ($actor->highestRole() === UserRole::Planer && $actor->hasEffectivePermission(Permission::ScheduleEdit)) {
            return !$this->isAreaAllowedForPlaner($actor, $staff->areaId);
        }

        return true;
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
