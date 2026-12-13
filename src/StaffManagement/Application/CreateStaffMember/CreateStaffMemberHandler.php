<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\CreateStaffMember;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class CreateStaffMemberHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private IdGeneratorInterface $idGenerator,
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
            qualification: $command->qualification,
            isKeyHolder: $command->isKeyHolder,
            secondaryAreaIds: $command->secondaryAreaIds,
        );

        $staffMembers = $snapshot->staffMembers;
        $staffMembers[] = $created;

        $this->workspaceRepository->save($snapshot->withStaffMembers($staffMembers));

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
