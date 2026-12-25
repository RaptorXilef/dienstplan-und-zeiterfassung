<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\ShiftPlanning\Application\View\DayScheduleView;
use App\ShiftPlanning\Application\View\EmployeeWeekView;
use App\ShiftPlanning\Application\View\ShiftBlockView;
use App\ShiftPlanning\Application\View\SimpleScheduleGroupView;
use App\ShiftPlanning\Application\View\SimpleScheduleRowView;
use App\ShiftPlanning\Application\View\SimpleScheduleView;
use App\ShiftPlanning\Application\View\WeekScheduleView;
use App\ShiftPlanning\Domain\SimpleScheduleCell;
use App\ShiftPlanning\Domain\SimpleScheduleCellFormatter;

/**
 * Pure projection helper that transforms a calculated WeekScheduleView into a
 * privacy-neutralized "Schlicht / Aushang" view.
 */
final readonly class SimpleScheduleViewBuilder
{
    public const string UNASSIGNED_AREA_LABEL = 'Ohne Bereich';

    public function build(
        WeekScheduleView $schedule,
        AuthenticatedActorInterface $actor,
        bool $compactNames = false,
        ?ScheduleCodeCatalog $customCatalog = null,
    ): SimpleScheduleView {
        $formatter = SimpleScheduleCellFormatter::withScheduleCodeCatalog($customCatalog);
        $isEmployeeViewer = $actor->highestRole() === UserRole::Mitarbeiter;
        $isAreaRestrictedPlanner = $actor->highestRole() === UserRole::Planer && $actor->getAllowedAreaIds() !== [];

        /** @var array<string, true> $allowedAreaLookup */
        $allowedAreaLookup = [];
        if ($isAreaRestrictedPlanner) {
            foreach ($actor->getAllowedAreaIds() as $allowedAreaId) {
                $allowedAreaLookup[$allowedAreaId->toString()] = true;
            }
        }

        /** @var list<array{id: string, name: string}> $visibleAreas */
        $visibleAreas = [];
        /** @var array<string, string> $areaNameById */
        $areaNameById = [];
        foreach ($schedule->areas as $area) {
            if ($isAreaRestrictedPlanner && !isset($allowedAreaLookup[$area['id']])) {
                continue;
            }
            $visibleAreas[] = $area;
            $areaNameById[$area['id']] = $area['name'];
        }

        $activeAreaName = 'Alle Bereiche';
        if ($schedule->selectedAreaId !== null && isset($areaNameById[$schedule->selectedAreaId])) {
            $activeAreaName = $areaNameById[$schedule->selectedAreaId];
        }

        /** @var array<string, list<SimpleScheduleRowView>> $rowsByAreaId */
        $rowsByAreaId = [];
        /** @var list<SimpleScheduleRowView> $unassignedRows */
        $unassignedRows = [];

        foreach ($schedule->rows as $employeeRow) {
            if ($isAreaRestrictedPlanner) {
                if ($employeeRow->areaId === null || !isset($allowedAreaLookup[$employeeRow->areaId])) {
                    continue;
                }
            }

            $simpleRow = $this->buildRow(
                employeeRow: $employeeRow,
                schedule: $schedule,
                isEmployeeViewer: $isEmployeeViewer,
                compactNames: $compactNames,
                formatter: $formatter,
            );

            if ($employeeRow->areaId !== null && isset($areaNameById[$employeeRow->areaId])) {
                $rowsByAreaId[$employeeRow->areaId][] = $simpleRow;
            } else {
                $unassignedRows[] = $simpleRow;
            }
        }

        /** @var list<SimpleScheduleGroupView> $areaGroups */
        $areaGroups = [];
        foreach ($visibleAreas as $area) {
            $groupRows = $rowsByAreaId[$area['id']] ?? [];
            if ($groupRows === []) {
                continue;
            }

            $areaGroups[] = new SimpleScheduleGroupView(
                areaId: $area['id'],
                areaName: $area['name'],
                rows: $groupRows,
            );
        }

        if ($unassignedRows !== [] && $schedule->selectedAreaId === null && !$isAreaRestrictedPlanner) {
            $areaGroups[] = new SimpleScheduleGroupView(
                areaId: null,
                areaName: self::UNASSIGNED_AREA_LABEL,
                rows: $unassignedRows,
            );
        }

        return new SimpleScheduleView(
            activeAreaName: $activeAreaName,
            compactNames: !$isEmployeeViewer && $compactNames,
            areas: $visibleAreas,
            areaGroups: $areaGroups,
        );
    }

    private function buildRow(
        EmployeeWeekView $employeeRow,
        WeekScheduleView $schedule,
        bool $isEmployeeViewer,
        bool $compactNames,
        SimpleScheduleCellFormatter $formatter,
    ): SimpleScheduleRowView {
        if ($isEmployeeViewer) {
            // WeekScheduleCalculatorService already sets colleague displayName to publicScheduleName().
            $visibleName = $employeeRow->displayName;
        } elseif ($compactNames && $employeeRow->shortName !== null && trim($employeeRow->shortName) !== '') {
            $visibleName = trim($employeeRow->shortName);
        } else {
            $visibleName = $employeeRow->displayName;
        }

        /** @var array<int, SimpleScheduleCell> $cells */
        $cells = [];
        foreach ($schedule->weekdays as $dayMeta) {
            $dayOfWeek = $dayMeta['dayOfWeek'];
            $dayView = $employeeRow->days[$dayOfWeek] ?? null;

            $cells[$dayOfWeek] = $dayView !== null
                ? $this->formatDayView($dayView, $formatter)
                : SimpleScheduleCell::empty();
        }

        return new SimpleScheduleRowView(
            staffId: $employeeRow->staffId,
            displayName: $visibleName,
            isOwnRow: $employeeRow->isOwnRow,
            days: $cells,
        );
    }

    private function formatDayView(
        DayScheduleView $dayView,
        SimpleScheduleCellFormatter $formatter,
    ): SimpleScheduleCell {
        if ($dayView->isSecondedOut) {
            return SimpleScheduleCell::absent();
        }

        if ($dayView->isOutsideSecondmentRange) {
            return SimpleScheduleCell::empty();
        }

        $plannedBlocks = [];
        foreach ([$dayView->block1, $dayView->block2, ...$dayView->additionalBlocks] as $block) {
            $formatted = $this->formatBlockView($block);
            if ($formatted !== null) {
                $plannedBlocks[] = $formatted;
            }
        }

        return $formatter->format(
            formattedPlannedBlocks: $plannedBlocks,
            dayNote: $dayView->dayNote,
            isInactiveDay: $dayView->isInactiveDay,
            hasActiveAbsenceBadge: $dayView->absenceBadge !== null,
            isFlextimeDay: $dayView->isFlextimeDay,
        );
    }

    private function formatBlockView(?ShiftBlockView $block): ?string
    {
        if ($block === null) {
            return null;
        }

        $start = $block->start !== null ? trim($block->start) : '';
        $end = $block->end !== null ? trim($block->end) : '';
        if ($start === '' || $end === '') {
            return null;
        }

        return sprintf('%s - %s', $start, $end);
    }
}
