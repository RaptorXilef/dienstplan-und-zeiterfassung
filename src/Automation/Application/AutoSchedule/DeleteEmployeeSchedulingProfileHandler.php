<?php

declare(strict_types=1);

namespace App\Automation\Application\AutoSchedule;

use App\Automation\Application\AutomationAccessDeniedException;
use App\Automation\Application\AutomationAccessPolicy;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\EmployeeSchedulingProfileRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\StaffId;

final readonly class DeleteEmployeeSchedulingProfileHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private IdGeneratorInterface $idGenerator,
        private AutomationAccessPolicy $accessPolicy = new AutomationAccessPolicy(),
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    public function handle(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        StaffId $staffId,
    ): void {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $facilityId->toString()));
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facility->id, $facility->planningYear);
        }

        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($staffId) && !$this->accessPolicy->isStaffEditableByActor($actor, $member)) {
                throw new AutomationAccessDeniedException('Mitarbeiter liegt ausserhalb Ihrer freigegebenen Bereiche.');
            }
        }

        $config = $snapshot->automationConfig ?? AutomationConfigRecord::withDefaultShiftTypes($this->idGenerator);
        $remaining = array_values(array_filter(
            $config->employeeProfiles,
            static fn (EmployeeSchedulingProfileRecord $profile): bool => !$profile->staffId->equals($staffId),
        ));

        $updatedConfig = $config->withEmployeeProfiles($remaining);
        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter !== null) {
            $scopedWriter->saveAutomationConfig($facility->id, $facility->planningYear, $updatedConfig);
        } else {
            $this->workspaceRepository->save($snapshot->withAutomationConfig($updatedConfig));
        }
    }
}
