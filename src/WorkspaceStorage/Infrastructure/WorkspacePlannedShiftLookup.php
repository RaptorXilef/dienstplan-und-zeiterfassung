<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure;

use App\Contracts\TimeTracking\PlannedShiftForDay;
use App\Contracts\TimeTracking\PlannedShiftLookupInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;

final readonly class WorkspacePlannedShiftLookup implements PlannedShiftLookupInterface
{
    public function __construct(
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
    ) {
    }

    public function findForEmployeeOnDate(
        FacilityId $facilityId,
        StaffId $staffId,
        string $dateIso,
    ): ?PlannedShiftForDay {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateIso, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $dateIso) {
            return null;
        }

        $dayOfWeek = (int) $date->format('N');
        if ($dayOfWeek > 5) {
            return null;
        }

        $isoWeek = IsoWeek::fromDate($date);
        $snapshot = $this->workspaceRepository->load($facilityId, $isoWeek->year);
        if ($snapshot === null) {
            return null;
        }

        foreach ($snapshot->weeks as $week) {
            if ($week->weekNumber !== $isoWeek->week) {
                continue;
            }

            foreach ($week->employeeRows as $row) {
                if (!$row->staffId->equals($staffId)) {
                    continue;
                }

                $day = $row->days[$dayOfWeek] ?? null;
                if ($day === null || $day->block1 === null) {
                    return null;
                }

                return new PlannedShiftForDay(
                    date: $dateIso,
                    block1StartHour: $day->block1->startHour,
                    block1StartMinute: $day->block1->startMinute,
                    block1EndHour: $day->block1->endHour,
                    block1EndMinute: $day->block1->endMinute,
                    block2StartHour: $day->block2?->startHour,
                    block2StartMinute: $day->block2?->startMinute,
                    block2EndHour: $day->block2?->endHour,
                    block2EndMinute: $day->block2?->endMinute,
                    dayNote: $day->dayNote,
                );
            }
        }

        return null;
    }
}
