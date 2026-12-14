<?php

declare(strict_types=1);

namespace App\Automation\Application\DayEventTemplates;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEventTemplateRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class DeleteDayEventTemplateHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private IdGeneratorInterface $idGenerator,
    ) {
    }

    public function handle(FacilityId $facilityId, string $templateId): void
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
        $existingTemplates = $config->effectiveDayEventTemplates();

        $remaining = array_values(array_filter(
            $existingTemplates,
            static fn (DayEventTemplateRecord $item): bool => $item->id !== $templateId,
        ));

        $this->workspaceRepository->save($snapshot->withAutomationConfig($config->withDayEventTemplates($remaining)));
    }
}
