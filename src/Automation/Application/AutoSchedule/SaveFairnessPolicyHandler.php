<?php

declare(strict_types=1);

namespace App\Automation\Application\AutoSchedule;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\FairnessPolicyRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class SaveFairnessPolicyHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private IdGeneratorInterface $idGenerator,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    public function handle(SaveFairnessPolicyCommand $command): FairnessPolicyRecord
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $command->facilityId->toString()));
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facility->id, $facility->planningYear);
        }

        $policy = new FairnessPolicyRecord(
            defaultTargetLateShiftsPerWeek: $command->defaultTargetLateShiftsPerWeek,
            defaultMaxLateShiftsPerWeek: $command->defaultMaxLateShiftsPerWeek,
            maxFridayLateShiftsPerRollingWeeks: $command->maxFridayLateShiftsPerRollingWeeks,
            fridayLateShiftRollingWindowWeeks: $command->fridayLateShiftRollingWindowWeeks,
            earlyShiftTypeCode: $command->earlyShiftTypeCode,
            lateShiftTypeCode: $command->lateShiftTypeCode,
            lateGapShiftTypeCode: $command->lateGapShiftTypeCode,
            enforceMinRestPeriod: $command->enforceMinRestPeriod,
            enforceMaxDailyWorkTime: $command->enforceMaxDailyWorkTime,
            defaultMaxLateShiftsPerMonth: $command->defaultMaxLateShiftsPerMonth,
            defaultMaxLateShiftsPerWeekdayInMonth: $command->defaultMaxLateShiftsPerWeekdayInMonth,
            defaultMaxEarlyShifts: $command->defaultMaxEarlyShifts,
            defaultEarlyShiftPeriod: $command->defaultEarlyShiftPeriod,
            defaultMaxLateShiftsLimit: $command->defaultMaxLateShiftsLimit,
            defaultLateShiftPeriod: $command->defaultLateShiftPeriod,
            fridayLateShiftPeriod: $command->fridayLateShiftPeriod,
            limitRules: $command->limitRules,
        );

        $config = $snapshot->automationConfig ?? AutomationConfigRecord::withDefaultShiftTypes($this->idGenerator);
        $updatedConfig = $config->withFairnessPolicy($policy);
        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter !== null) {
            $scopedWriter->saveAutomationConfig($facility->id, $facility->planningYear, $updatedConfig);
        } else {
            $this->workspaceRepository->save($snapshot->withAutomationConfig($updatedConfig));
        }

        return $policy;
    }
}
