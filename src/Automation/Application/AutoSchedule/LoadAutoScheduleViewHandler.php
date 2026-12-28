<?php

declare(strict_types=1);

namespace App\Automation\Application\AutoSchedule;

use App\Automation\Application\AutomationAccessPolicy;
use App\Automation\Domain\AutoSchedule\AutoScheduleDraftResult;
use App\Automation\Domain\AutoSchedule\AutoScheduleDraftWeek;
use App\Contracts\Automation\StaffingCoverageEvaluatorInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;

final readonly class LoadAutoScheduleViewHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private AutoScheduleDraftStoreInterface $draftStore,
        private StaffingCoverageEvaluatorInterface $coverageEvaluator,
        private AutomationAccessPolicy $accessPolicy = new AutomationAccessPolicy(),
    ) {
    }

    public function handle(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        ?int $requestedWeek = null,
        ?string $requestedDraftId = null,
    ): AutoSchedulePageView {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $facilityId->toString()));
        }

        $weeksInYear = IsoWeek::weeksInYear($facility->planningYear);
        $todayWeek = IsoWeek::fromDate(new \DateTimeImmutable('today'));
        $fallbackWeek = $todayWeek->year === $facility->planningYear ? $todayWeek->week : 1;
        $defaultWeek = $requestedWeek !== null
            ? max(1, min($weeksInYear, $requestedWeek))
            : $fallbackWeek;

        $areas = $this->facilityDirectory->findAreasByFacilityId($facility->id);
        $areaNamesById = [];
        foreach ($areas as $area) {
            $areaNamesById[$area->id->toString()] = $area->name;
        }

        $allowedAreaIds = $this->accessPolicy->allowedAreaIdsForActor($actor);
        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);

        if ($snapshot === null) {
            return new AutoSchedulePageView(
                facility: $facility,
                workspaceLoaded: false,
                isDirty: false,
                weeksInYear: $weeksInYear,
                defaultFromWeek: $defaultWeek,
                defaultToWeek: $defaultWeek,
                config: AutomationConfigRecord::withDefaultShiftTypes(),
                activeStaff: [],
                areaNamesById: $areaNamesById,
                activeDraftId: null,
                draft: null,
                isAreaScopedPlaner: $allowedAreaIds !== [],
            );
        }

        foreach ($snapshot->areas as $area) {
            $areaNamesById[$area->id->toString()] ??= $area->name;
        }

        $config = $snapshot->automationConfig ?? AutomationConfigRecord::withDefaultShiftTypes();
        $activeStaff = array_values(array_filter(
            $snapshot->staffMembers,
            static fn (StaffMemberRecord $staff): bool => $staff->isActive && $staff->isScheduledInRoster,
        ));
        if ($requestedDraftId !== null && trim($requestedDraftId) !== '') {
            $storedDraft = $this->draftStore->load($facility->id, $facility->planningYear, trim($requestedDraftId));
        } else {
            $storedDraft = $this->draftStore->loadLatest($facility->id, $facility->planningYear);
        }

        $draftResult = null;
        $activeDraftId = null;
        if ($storedDraft !== null) {
            $activeDraftId = $storedDraft->draftId;
            $draftWeeks = [];
            foreach ($storedDraft->weeks as $weekSchedule) {
                $coverageReport = $this->coverageEvaluator->evaluate(
                    weekSchedule: $weekSchedule,
                    staffMembers: $snapshot->staffMembers,
                    rules: $config->staffingRules,
                    areaNamesById: $areaNamesById,
                );
                $stats = $storedDraft->weekStatsByNumber[$weekSchedule->weekNumber] ?? [
                    'assignedShifts' => 0,
                    'preservedAbsences' => 0,
                    'preservedExistingShifts' => 0,
                ];
                $draftWeeks[] = new AutoScheduleDraftWeek(
                    weekNumber: $weekSchedule->weekNumber,
                    schedule: $weekSchedule,
                    coverageReport: $coverageReport,
                    assignedShifts: $stats['assignedShifts'],
                    preservedAbsences: $stats['preservedAbsences'],
                    preservedExistingShifts: $stats['preservedExistingShifts'],
                    notes: $storedDraft->weekNotesByNumber[$weekSchedule->weekNumber] ?? [],
                );
            }

            $draftResult = new AutoScheduleDraftResult(
                planningYear: $storedDraft->planningYear,
                fromWeek: $storedDraft->fromWeek,
                toWeek: $storedDraft->toWeek,
                conflictMode: $storedDraft->conflictMode,
                weeks: $draftWeeks,
                diagnostics: $storedDraft->diagnostics,
                variationSeed: $storedDraft->variationSeed,
                includeWeekend: $storedDraft->includeWeekend,
                planningMode: $storedDraft->planningMode,
            );
        }

        $rangeFrom = $draftResult->fromWeek ?? $defaultWeek;
        $rangeTo = $draftResult->toWeek ?? $defaultWeek;
        $existingAutoGeneratedCount = 0;
        foreach ($snapshot->weeks as $existingWeek) {
            if ($existingWeek->weekNumber < $rangeFrom || $existingWeek->weekNumber > $rangeTo) {
                continue;
            }
            foreach ($existingWeek->employeeRows as $row) {
                foreach ($row->days as $dayEntry) {
                    if ($dayEntry->autoGenerated) {
                        ++$existingAutoGeneratedCount;
                    }
                }
            }
        }

        return new AutoSchedulePageView(
            facility: $facility,
            workspaceLoaded: true,
            isDirty: $this->workspaceRepository->isDirty($facility->id, $facility->planningYear),
            weeksInYear: $weeksInYear,
            defaultFromWeek: $rangeFrom,
            defaultToWeek: $rangeTo,
            config: $config,
            activeStaff: $activeStaff,
            areaNamesById: $areaNamesById,
            activeDraftId: $activeDraftId,
            draft: $draftResult,
            isAreaScopedPlaner: $allowedAreaIds !== [],
            existingAutoGeneratedCount: $existingAutoGeneratedCount,
        );
    }
}
