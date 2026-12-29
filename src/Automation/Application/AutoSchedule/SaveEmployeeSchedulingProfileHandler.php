<?php

declare(strict_types=1);

namespace App\Automation\Application\AutoSchedule;

use App\Automation\Application\AutomationAccessDeniedException;
use App\Automation\Application\AutomationAccessPolicy;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\EmployeeSchedulingProfileRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\TimeOfDay;

final readonly class SaveEmployeeSchedulingProfileHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private IdGeneratorInterface $idGenerator,
        private AutomationAccessPolicy $accessPolicy = new AutomationAccessPolicy(),
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    public function handle(SaveEmployeeSchedulingProfileCommand $command): EmployeeSchedulingProfileRecord
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $command->facilityId->toString()));
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facility->id, $facility->planningYear);
        }

        $staff = null;
        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($command->staffId)) {
                $staff = $member;
                break;
            }
        }
        if ($staff === null) {
            throw new \InvalidArgumentException('Ausgewaehlter Mitarbeiter wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->isStaffEditableByActor($command->actor, $staff)) {
            throw new AutomationAccessDeniedException('Mitarbeiter liegt ausserhalb Ihrer freigegebenen Bereiche.');
        }

        $earliest = TimeOfDay::fromString($command->earliestStartTime);
        $latest = TimeOfDay::fromString($command->latestEndTime);
        $preferred = ($command->preferredStartTime !== null && trim($command->preferredStartTime) !== '')
            ? TimeOfDay::fromString($command->preferredStartTime)
            : null;

        $config = $snapshot->automationConfig ?? AutomationConfigRecord::withDefaultShiftTypes($this->idGenerator);

        foreach ($command->shiftAllowances as $allowance) {
            if ($config->findShiftTypeById($allowance->shiftTypeId) === null) {
                throw new \InvalidArgumentException('Schichttyp fuer Schichtfreigabe wurde nicht gefunden.');
            }
        }

        $existingProfile = $config->findEmployeeProfile($staff->id);

        $profile = new EmployeeSchedulingProfileRecord(
            staffId: $staff->id,
            autoScheduleEnabled: $command->autoScheduleEnabled,
            allowedWeekdays: $command->allowedWeekdays,
            earliestStartHour: $earliest->hour,
            earliestStartMinute: $earliest->minute,
            latestEndHour: $latest->hour,
            latestEndMinute: $latest->minute,
            preferredStartHour: $preferred?->hour,
            preferredStartMinute: $preferred?->minute,
            allowSecondaryAreas: $command->allowSecondaryAreas,
            shiftAllowances: $command->shiftAllowances,
            assignedRuleTemplateIds: $existingProfile->assignedRuleTemplateIds ?? [],
        );

        $updatedProfiles = [];
        $replaced = false;
        foreach ($config->employeeProfiles as $existing) {
            if ($existing->staffId->equals($profile->staffId)) {
                $updatedProfiles[] = $profile;
                $replaced = true;
            } else {
                $updatedProfiles[] = $existing;
            }
        }
        if (!$replaced) {
            $updatedProfiles[] = $profile;
        }

        $updatedConfig = $config->withEmployeeProfiles($updatedProfiles);
        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter !== null) {
            $scopedWriter->saveAutomationConfig($facility->id, $facility->planningYear, $updatedConfig);
        } else {
            $this->workspaceRepository->save($snapshot->withAutomationConfig($updatedConfig));
        }

        return $profile;
    }
}
