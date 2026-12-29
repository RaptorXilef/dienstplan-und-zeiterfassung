<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\LoadWeekSchedule;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IsoWeek;
use App\ShiftPlanning\Application\MultiYearScheduleWorkspaceResolver;
use App\ShiftPlanning\Application\ScheduleFacilityNotFoundException;
use App\ShiftPlanning\Application\View\WeekScheduleView;
use App\ShiftPlanning\Application\WeekScheduleCalculatorService;

final readonly class LoadWeekScheduleHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private WeekScheduleCalculatorService $calculatorService = new WeekScheduleCalculatorService(),
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function handle(LoadWeekScheduleQuery $query): WeekScheduleView
    {
        $isoWeek = new IsoWeek($query->year, $query->weekNumber);

        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);
        if ($facility === null) {
            throw ScheduleFacilityNotFoundException::forId($query->facilityId);
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($query->facilityId);
        $currentCalendarYear = $this->clock !== null ? (int) $this->clock->now()->format('Y') : $query->year;
        $resolver = new MultiYearScheduleWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);
        $resolved = $resolver->resolveForWeek($facility, $areas, $isoWeek, $currentCalendarYear);

        if ($resolved === null) {
            $persistedYears = $this->workspaceCatalog?->listAvailableYears($facility->id) ?? [];

            return $this->calculatorService->buildUnloadedView(
                facility: $facility,
                areas: $areas,
                isoWeek: $isoWeek,
                actor: $query->actor,
                selectedAreaId: $query->areaId,
                requestedDetailLevel: $query->requestedDetailLevel,
                availableYears: $resolver->buildAvailableYears($persistedYears, $query->year, $currentCalendarYear, $facility->planningYear),
                requestedShowWeekend: $query->requestedShowWeekend,
            );
        }

        return $this->calculatorService->calculateWeekView(
            facility: $facility,
            areas: $areas,
            snapshot: $resolved['snapshot'],
            isoWeek: $isoWeek,
            actor: $query->actor,
            selectedAreaId: $query->areaId,
            requestedDetailLevel: $query->requestedDetailLevel,
            isDirty: $resolved['isDirty'],
            snapshotsByYear: $resolved['snapshotsByYear'],
            availableYears: $resolved['availableYears'],
            requestedShowWeekend: $query->requestedShowWeekend,
            personalHomeOnly: $query->personalHomeOnly,
            today: $this->clock?->today(),
            now: $this->clock?->now(),
        );
    }
}
