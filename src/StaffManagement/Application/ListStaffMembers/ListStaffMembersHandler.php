<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\ListStaffMembers;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RoleDefaultPermissions;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\FacilityId;

final readonly class ListStaffMembersHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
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

        $areaNamesById = [];
        foreach ($this->facilityDirectory->findAreasByFacilityId($facility->id) as $area) {
            $areaNamesById[$area->id->toString()] = $area->name;
        }
        foreach ($snapshot->areas as $area) {
            if (!isset($areaNamesById[$area->id->toString()])) {
                $areaNamesById[$area->id->toString()] = $area->name;
            }
        }

        $isDirty = $this->workspaceRepository->isDirty($facility->id, $facility->planningYear);

        if ($includesSensitive) {
            $detailMembers = array_map(
                static fn (StaffMemberRecord $member): StaffMemberDetailView => new StaffMemberDetailView(
                    id: $member->id,
                    displayName: $member->displayName,
                    personnelNumber: $member->personnelNumber,
                    areaId: $member->areaId,
                    areaName: $member->areaId !== null ? ($areaNamesById[$member->areaId->toString()] ?? null) : null,
                    isMinor: $member->isMinor,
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
                        static fn (\App\SharedKernel\Domain\AreaId $areaId): ?string => $areaNamesById[$areaId->toString()] ?? null,
                        $member->secondaryAreaIds,
                    ), static fn (?string $name): bool => $name !== null)),
                ),
                $snapshot->staffMembers,
            );

            return new StaffListResult(
                workspaceLoaded: true,
                isDirty: $isDirty,
                includesSensitiveBalances: true,
                detailMembers: $detailMembers,
            );
        }

        $planningMembers = array_map(
            static fn (StaffMemberRecord $member): StaffMemberPlanningView => new StaffMemberPlanningView(
                id: $member->id,
                displayName: $member->displayName,
                areaId: $member->areaId,
                areaName: $member->areaId !== null ? ($areaNamesById[$member->areaId->toString()] ?? null) : null,
                isMinor: $member->isMinor,
                weeklyWorkDays: $member->weeklyWorkDays,
                weeklyHours: $member->weeklyHours,
                sortOrder: $member->sortOrder,
                isActive: $member->isActive,
                qualification: $member->qualification,
                isKeyHolder: $member->isKeyHolder,
                secondaryAreaIds: $member->secondaryAreaIds,
                secondaryAreaNames: array_values(array_filter(array_map(
                    static fn (\App\SharedKernel\Domain\AreaId $areaId): ?string => $areaNamesById[$areaId->toString()] ?? null,
                    $member->secondaryAreaIds,
                ), static fn (?string $name): bool => $name !== null)),
            ),
            $snapshot->staffMembers,
        );

        return new StaffListResult(
            workspaceLoaded: true,
            isDirty: $isDirty,
            includesSensitiveBalances: false,
            planningMembers: $planningMembers,
        );
    }
}
