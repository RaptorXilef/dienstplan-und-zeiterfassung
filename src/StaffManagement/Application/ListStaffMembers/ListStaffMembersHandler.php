<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\ListStaffMembers;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RoleDefaultPermissions;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\KitaRoleAssignmentRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class ListStaffMembersHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ?ClockInterface $clock = null,
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
    ) {
    }

    public function handle(FacilityId $facilityId, UserRole|AuthenticatedActorInterface $actorOrRole): StaffListResult
    {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $facilityId->toString()));
        }

        $includesSensitive = $actorOrRole instanceof AuthenticatedActorInterface
            ? $actorOrRole->hasEffectivePermission(Permission::StaffViewSensitiveData)
            : in_array(Permission::StaffViewSensitiveData, RoleDefaultPermissions::forRole($actorOrRole), true);

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);

        if ($snapshot === null) {
            return new StaffListResult(
                workspaceLoaded: false,
                isDirty: false,
                includesSensitiveBalances: $includesSensitive,
            );
        }

        $allowedAreaIdSet = null;
        if (
            $actorOrRole instanceof AuthenticatedActorInterface
            && $actorOrRole->highestRole() === UserRole::Planer
            && $actorOrRole->getAllowedAreaIds() !== []
        ) {
            $allowedAreaIdSet = [];
            foreach ($actorOrRole->getAllowedAreaIds() as $allowedAreaId) {
                $allowedAreaIdSet[$allowedAreaId->toString()] = true;
            }
        }

        $areaNamesById = [];
        $areaOptions = [];
        foreach ($this->facilityDirectory->findAreasByFacilityId($facility->id) as $area) {
            $areaIdStr = $area->id->toString();
            $areaNamesById[$areaIdStr] = $area->name;
            if ($allowedAreaIdSet === null || isset($allowedAreaIdSet[$areaIdStr])) {
                $areaOptions[] = ['id' => $areaIdStr, 'name' => $area->name];
            }
        }
        foreach ($snapshot->areas as $area) {
            $areaIdStr = $area->id->toString();
            if (!isset($areaNamesById[$areaIdStr])) {
                $areaNamesById[$areaIdStr] = $area->name;
                if ($allowedAreaIdSet === null || isset($allowedAreaIdSet[$areaIdStr])) {
                    $areaOptions[] = ['id' => $areaIdStr, 'name' => $area->name];
                }
            }
        }

        $visibleStaffMembers = $allowedAreaIdSet === null
            ? $snapshot->staffMembers
            : array_values(array_filter(
                $snapshot->staffMembers,
                static fn (StaffMemberRecord $member): bool => $member->areaId !== null
                    && isset($allowedAreaIdSet[$member->areaId->toString()]),
            ));

        $isDirty = $this->workspaceRepository->isDirty($facility->id, $facility->planningYear);
        $today = $this->clock?->today() ?? new \DateTimeImmutable('today');

        if ($includesSensitive) {
            $detailMembers = array_map(
                fn (StaffMemberRecord $member): StaffMemberDetailView => new StaffMemberDetailView(
                    id: $member->id,
                    displayName: $member->displayName,
                    personnelNumber: $member->personnelNumber,
                    areaId: $member->areaId,
                    areaName: $member->areaId !== null ? ($areaNamesById[$member->areaId->toString()] ?? null) : null,
                    isMinor: $this->employmentResolver->isMinorOnDate($member, $today),
                    weeklyWorkDays: $member->weeklyWorkDays,
                    weeklyHours: $member->weeklyHours,
                    annualLeaveDays: $member->annualLeaveDays,
                    carryoverLeaveDays: $member->carryoverLeaveDays,
                    overtimeCarryoverMinutes: $member->overtimeCarryoverMinutes,
                    azvDays: $member->azvDays,
                    regenerationDays: $member->regenerationDays,
                    sortOrder: $member->sortOrder,
                    isActive: $member->isActive,
                    qualification: $member->qualification,
                    isKeyHolder: $member->isKeyHolder,
                    secondaryAreaIds: $member->secondaryAreaIds,
                    secondaryAreaNames: array_values(array_filter(array_map(
                        static fn (AreaId $areaId): ?string => $areaNamesById[$areaId->toString()] ?? null,
                        $member->secondaryAreaIds,
                    ), static fn (?string $name): bool => $name !== null)),
                    shortName: $member->shortName,
                    birthDate: $member->birthDate,
                    educationStatus: $member->effectiveEducationStatus(),
                    educationSpecialization: $member->educationSpecialization,
                    countsAsQualifiedSpecialist: $member->effectiveCountsAsQualifiedSpecialist(),
                    entryDate: $member->entryDate,
                    exitDate: $member->exitDate,
                    contractEndDate: $member->contractEndDate,
                    probationEndDate: $member->probationEndDate,
                    additionalLeaveDays: $member->additionalLeaveDays,
                    contractPhases: $member->contractPhases,
                    nonFacilityDayRule: $member->nonFacilityDayRule,
                    kitaRoleBadges: array_map(
                        static fn (KitaRoleAssignmentRecord $role): array => [
                            'label' => $role->roleLabel,
                            'validUntil' => $role->validUntil,
                            'isExpired' => $role->isExpiredOn($today),
                            'isExpiringSoon' => $role->isExpiringSoonOn($today, 60),
                        ],
                        $member->kitaRoles,
                    ),
                    inactivePeriods: $member->inactivePeriods,
                    currentInactiveReason: $this->employmentResolver->inactiveReasonOnDate($member, $today, false),
                    qualifications: $this->employmentResolver->effectiveQualifications($member),
                    flextimeConfig: $member->flextimeConfig,
                    remoteWorkAllowed: $member->remoteWorkAllowed,
                    isScheduledInRoster: $member->isScheduledInRoster,
                ),
                $visibleStaffMembers,
            );

            return new StaffListResult(
                workspaceLoaded: true,
                isDirty: $isDirty,
                includesSensitiveBalances: true,
                detailMembers: $detailMembers,
                areas: $areaOptions,
            );
        }

        $planningMembers = array_map(
            fn (StaffMemberRecord $member): StaffMemberPlanningView => new StaffMemberPlanningView(
                id: $member->id,
                displayName: $member->displayName,
                areaId: $member->areaId,
                areaName: $member->areaId !== null ? ($areaNamesById[$member->areaId->toString()] ?? null) : null,
                isMinor: $this->employmentResolver->isMinorOnDate($member, $today),
                weeklyWorkDays: $member->weeklyWorkDays,
                weeklyHours: $member->weeklyHours,
                sortOrder: $member->sortOrder,
                isActive: $member->isActive,
                qualification: $member->qualification,
                isKeyHolder: $member->isKeyHolder,
                secondaryAreaIds: $member->secondaryAreaIds,
                secondaryAreaNames: array_values(array_filter(array_map(
                    static fn (AreaId $areaId): ?string => $areaNamesById[$areaId->toString()] ?? null,
                    $member->secondaryAreaIds,
                ), static fn (?string $name): bool => $name !== null)),
                shortName: $member->shortName,
                educationStatus: $member->effectiveEducationStatus(),
                educationSpecialization: $member->educationSpecialization,
                countsAsQualifiedSpecialist: $member->effectiveCountsAsQualifiedSpecialist(),
                entryDate: $member->entryDate,
                exitDate: $member->exitDate,
                contractPhases: $member->contractPhases,
                nonFacilityDayRule: $member->nonFacilityDayRule,
                kitaRoleLabels: array_map(
                    static fn (KitaRoleAssignmentRecord $role): string => $role->roleLabel,
                    $member->kitaRoles,
                ),
                currentInactiveStatus: $this->employmentResolver->inactiveReasonOnDate($member, $today, true),
                qualifications: $this->employmentResolver->effectiveQualifications($member),
                flextimeConfig: $member->flextimeConfig,
                remoteWorkAllowed: $member->remoteWorkAllowed,
                isScheduledInRoster: $member->isScheduledInRoster,
            ),
            $visibleStaffMembers,
        );

        return new StaffListResult(
            workspaceLoaded: true,
            isDirty: $isDirty,
            includesSensitiveBalances: false,
            planningMembers: $planningMembers,
            areas: $areaOptions,
        );
    }
}
