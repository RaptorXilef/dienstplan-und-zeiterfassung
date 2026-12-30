<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\CreateStaffMember;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\StaffManagement\Application\Support\CrossYearStaffSynchronizer;

final readonly class CreateStaffMemberHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private IdGeneratorInterface $idGenerator,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
    ) {
    }

    public function handle(CreateStaffMemberCommand $command): StaffMemberRecord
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

        $nextSortOrder = 0;
        foreach ($snapshot->staffMembers as $existing) {
            if ($existing->sortOrder >= $nextSortOrder) {
                $nextSortOrder = $existing->sortOrder + 1;
            }
        }

        $legacyQualification = $command->educationStatus?->toLegacyQualification() ?? $command->qualification;

        $created = new StaffMemberRecord(
            id: $this->idGenerator->generateStaffId(),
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
            sortOrder: $nextSortOrder,
            isActive: $command->isActive,
            qualification: $legacyQualification,
            isKeyHolder: $command->isKeyHolder,
            secondaryAreaIds: $command->secondaryAreaIds,
            shortName: $command->shortName,
            birthDate: $command->birthDate,
            educationStatus: $command->educationStatus,
            educationSpecialization: $command->educationSpecialization,
            countsAsQualifiedSpecialist: $command->countsAsQualifiedSpecialist,
            entryDate: $command->entryDate,
            exitDate: $command->exitDate,
            contractEndDate: $command->contractEndDate,
            probationEndDate: $command->probationEndDate,
            additionalLeaveDays: $command->additionalLeaveDays,
            contractPhases: $command->contractPhases,
            nonFacilityDayRule: $command->nonFacilityDayRule,
            kitaRoles: $command->kitaRoles,
            inactivePeriods: $command->inactivePeriods,
            qualifications: $command->qualifications,
            flextimeConfig: $command->flextimeConfig,
            remoteWorkAllowed: $command->remoteWorkAllowed,
            defaultDistributionMode: $command->defaultDistributionMode,
            defaultFixedWeekdayHours: $command->defaultFixedWeekdayHours,
            isScheduledInRoster: $command->isScheduledInRoster,
            defaultFlexibleDailyHourPool: $command->defaultFlexibleDailyHourPool,
        );

        $staffMembers = $snapshot->staffMembers;
        $staffMembers[] = $created;

        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter !== null) {
            $scopedWriter->saveStaffMembers($facility->id, $facility->planningYear, $staffMembers);
        } else {
            $this->workspaceRepository->save($snapshot->withStaffMembers($staffMembers));
        }

        (new CrossYearStaffSynchronizer(
            $this->workspaceCatalog,
            $this->workspaceRepository,
            $scopedWriter,
        ))->syncAfterCreate($facility, $created);

        return $created;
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
