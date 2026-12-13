<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\LoadWeekSchedule;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\SharedKernel\Domain\IsoWeek;
use App\ShiftPlanning\Application\ScheduleFacilityNotFoundException;
use App\ShiftPlanning\Application\View\WeekScheduleView;
use App\ShiftPlanning\Application\WeekScheduleCalculatorService;

final readonly class LoadWeekScheduleHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private WeekScheduleCalculatorService $calculatorService = new WeekScheduleCalculatorService(),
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
        $snapshot = $this->workspaceRepository->load($query->facilityId, $query->year);

        if ($snapshot === null) {
            return $this->calculatorService->buildUnloadedView(
                facility: $facility,
                areas: $areas,
                isoWeek: $isoWeek,
                actor: $query->actor,
                selectedAreaId: $query->areaId,
                requestedDetailLevel: $query->requestedDetailLevel,
            );
        }

        $isDirty = $this->workspaceRepository->isDirty($query->facilityId, $query->year);

        return $this->calculatorService->calculateWeekView(
            facility: $facility,
            areas: $areas,
            snapshot: $snapshot,
            isoWeek: $isoWeek,
            actor: $query->actor,
            selectedAreaId: $query->areaId,
            requestedDetailLevel: $query->requestedDetailLevel,
            isDirty: $isDirty,
        );
    }
}
