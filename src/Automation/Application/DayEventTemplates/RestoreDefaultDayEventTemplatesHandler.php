<?php

declare(strict_types=1);

namespace App\Automation\Application\DayEventTemplates;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEventTemplateRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class RestoreDefaultDayEventTemplatesHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private IdGeneratorInterface $idGenerator,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    /**
     * @return list<DayEventTemplateRecord>
     */
    public function handle(FacilityId $facilityId): array
    {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $facilityId->toString()));
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facility->id, $facility->planningYear);
        }

        $config = $snapshot->automationConfig ?? AutomationConfigRecord::withDefaultShiftTypes($this->idGenerator);
        $defaults = DayEventTemplateRecord::defaultTemplates(
            fn (): string => $this->idGenerator->generateUuidV7(),
        );

        $updatedConfig = $config->withDayEventTemplates($defaults);
        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter !== null) {
            $scopedWriter->saveAutomationConfig($facility->id, $facility->planningYear, $updatedConfig);
        } else {
            $this->workspaceRepository->save($snapshot->withAutomationConfig($updatedConfig));
        }

        return $defaults;
    }
}
