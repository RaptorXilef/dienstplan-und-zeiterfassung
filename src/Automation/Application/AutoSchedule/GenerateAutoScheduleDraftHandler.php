<?php

declare(strict_types=1);

namespace App\Automation\Application\AutoSchedule;

use App\Automation\Application\AutomationAccessPolicy;
use App\Automation\Domain\AutoSchedule\AutoScheduleRequest;
use App\Automation\Domain\AutoSchedule\AutoScheduleSolver;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class GenerateAutoScheduleDraftHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private AutoScheduleDraftStoreInterface $draftStore,
        private IdGeneratorInterface $idGenerator,
        private ClockInterface $clock,
        private AutoScheduleSolver $solver = new AutoScheduleSolver(),
        private AutomationAccessPolicy $accessPolicy = new AutomationAccessPolicy(),
    ) {
    }

    public function handle(GenerateAutoScheduleDraftCommand $command): StoredAutoScheduleDraft
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $command->facilityId->toString()));
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facility->id, $facility->planningYear);
        }

        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: $command->fromWeek,
            toWeek: $command->toWeek,
            conflictMode: $command->conflictMode,
            allowedAreaIds: $this->accessPolicy->allowedAreaIdsForActor($command->actor),
            includeWeekend: $command->includeWeekend,
        ));

        $weeks = [];
        $weekNotesByNumber = [];
        $weekStatsByNumber = [];
        foreach ($result->weeks as $draftWeek) {
            $weeks[] = $draftWeek->schedule;
            $weekNotesByNumber[$draftWeek->weekNumber] = $draftWeek->notes;
            $weekStatsByNumber[$draftWeek->weekNumber] = [
                'assignedShifts' => $draftWeek->assignedShifts,
                'preservedAbsences' => $draftWeek->preservedAbsences,
                'preservedExistingShifts' => $draftWeek->preservedExistingShifts,
            ];
        }

        $stored = new StoredAutoScheduleDraft(
            draftId: $this->idGenerator->generateUuidV7(),
            facilityId: $facility->id,
            planningYear: $facility->planningYear,
            fromWeek: $result->fromWeek,
            toWeek: $result->toWeek,
            conflictMode: $result->conflictMode,
            weeks: $weeks,
            weekNotesByNumber: $weekNotesByNumber,
            weekStatsByNumber: $weekStatsByNumber,
            diagnostics: $result->diagnostics,
            createdAtIso: $this->clock->now()->format(\DATE_ATOM),
        );

        // Draft is stored strictly in transient session - saved workspace is NOT mutated!
        $this->draftStore->save($stored);

        return $stored;
    }
}
