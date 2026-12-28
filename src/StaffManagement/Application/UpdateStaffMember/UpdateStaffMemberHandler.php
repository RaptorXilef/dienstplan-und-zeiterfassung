<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\UpdateStaffMember;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\StaffManagement\Application\StaffMemberNotFoundException;

final readonly class UpdateStaffMemberHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
    ) {
    }

    public function handle(UpdateStaffMemberCommand $command): StaffMemberRecord
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $command->facilityId->toString()));
        }

        if ($command->areaId !== null) {
            $this->assertAreaBelongsToFacility($facility->id, $command->areaId);
        }

        foreach ($command->secondaryAreaIds as $secondaryAreaId) {
            $this->assertAreaBelongsToFacility($facility->id, $secondaryAreaId);
            if ($command->areaId !== null && $command->areaId->equals($secondaryAreaId)) {
                throw new \InvalidArgumentException('Ein zusaetzlicher Einsatzbereich darf nicht mit dem Hauptbereich identisch sein.');
            }
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facility->id, $facility->planningYear);
        }

        $legacyQualification = $command->educationStatus?->toLegacyQualification() ?? $command->qualification;

        $updatedRecord = null;
        $updatedStaff = [];
        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($command->staffId)) {
                $updatedRecord = new StaffMemberRecord(
                    id: $member->id,
                    displayName: $command->displayName,
                    personnelNumber: $command->personnelNumber,
                    areaId: $command->areaId,
                    isMinor: $command->isMinor,
                    weeklyWorkDays: $command->weeklyWorkDays,
                    weeklyHours: $command->weeklyHours,
                    annualLeaveDays: $command->annualLeaveDays,
                    carryoverLeaveDays: $command->carryoverLeaveDays,
                    overtimeCarryoverMinutes: $command->overtimeCarryoverMinutes,
                    azvDays: $command->azvDays,
                    regenerationDays: $command->regenerationDays,
                    sortOrder: $member->sortOrder,
                    isActive: $command->isActive,
                    qualification: $legacyQualification,
                    isKeyHolder: $command->isKeyHolder,
                    secondaryAreaIds: $command->secondaryAreaIds,
                    shortName: $command->shortName,
                    birthDate: $command->preserveConfidentialFields ? $member->birthDate : $command->birthDate,
                    educationStatus: $command->educationStatus,
                    educationSpecialization: $command->educationSpecialization,
                    countsAsQualifiedSpecialist: $command->countsAsQualifiedSpecialist,
                    entryDate: $command->entryDate,
                    exitDate: $command->exitDate,
                    contractEndDate: $command->preserveConfidentialFields ? $member->contractEndDate : $command->contractEndDate,
                    probationEndDate: $command->preserveConfidentialFields ? $member->probationEndDate : $command->probationEndDate,
                    additionalLeaveDays: $command->preserveConfidentialFields ? $member->additionalLeaveDays : $command->additionalLeaveDays,
                    contractPhases: $command->contractPhases,
                    nonFacilityDayRule: $command->nonFacilityDayRule,
                    kitaRoles: $command->kitaRoles,
                    inactivePeriods: $command->preserveConfidentialFields ? $member->inactivePeriods : $command->inactivePeriods,
                    qualifications: $command->qualifications,
                    flextimeConfig: $command->flextimeConfig,
                    remoteWorkAllowed: $command->remoteWorkAllowed,
                    defaultDistributionMode: $command->defaultDistributionMode,
                    defaultFixedWeekdayHours: $command->defaultFixedWeekdayHours,
                    shiftTimeTemplates: $member->shiftTimeTemplates,
                    isScheduledInRoster: $command->isScheduledInRoster,
                );
                $updatedStaff[] = $updatedRecord;
            } else {
                $updatedStaff[] = $member;
            }
        }

        if ($updatedRecord === null) {
            throw StaffMemberNotFoundException::withId($command->staffId);
        }

        $this->workspaceRepository->save($snapshot->withStaffMembers($updatedStaff));

        return $updatedRecord;
    }

    private function assertAreaBelongsToFacility(FacilityId $facilityId, AreaId $areaId): void
    {
        foreach ($this->facilityDirectory->findAreasByFacilityId($facilityId) as $area) {
            if ($area->id->equals($areaId)) {
                return;
            }
        }

        throw new \InvalidArgumentException(sprintf('Der gewaehlte Bereich "%s" gehoert nicht zu dieser Einrichtung.', $areaId->toString()));
    }
}
