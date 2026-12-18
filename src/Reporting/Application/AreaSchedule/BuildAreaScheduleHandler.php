<?php

declare(strict_types=1);

namespace App\Reporting\Application\AreaSchedule;

use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Reporting\Application\Projection\MultiYearReportingWorkspaceResolver;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\TimeOfDay;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;

final readonly class BuildAreaScheduleHandler
{
    public const string UNASSIGNED_AREA_LABEL = 'Ohne Bereich';

    /** @var array<int, string> */
    private const array WEEKDAY_SHORT = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
        6 => 'Sa',
        7 => 'So',
    ];

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private AbsenceCodeCatalog $catalog = new AbsenceCodeCatalog(),
        private ReportingAccessPolicy $accessPolicy = new ReportingAccessPolicy(),
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function handle(BuildAreaScheduleQuery $query): AreaScheduleView
    {
        $isoWeek = new IsoWeek($query->year, $query->weekNumber);

        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);

        if (!$this->accessPolicy->canAccessFacility($query->actor, $query->facilityId, $facility?->carrierId)) {
            throw new ReportingAccessDeniedException('Kein Zugriff auf die Bereichsuebersicht dieser Einrichtung.');
        }

        if ($query->selectedAreaId !== null && !$this->accessPolicy->canViewAreaInAreaSchedule($query->actor, $query->facilityId, $query->selectedAreaId, $facility?->carrierId)) {
            throw new ReportingAccessDeniedException('Kein Zugriff auf den ausgewaehlten Bereich.');
        }

        if ($facility === null) {
            throw ReportingFacilityNotFoundException::forId($query->facilityId);
        }

        $allAreas = $this->facilityDirectory->findAreasByFacilityId($query->facilityId);
        /** @var list<FacilityAreaSummary> $allowedAreas */
        $allowedAreas = [];
        foreach ($allAreas as $area) {
            if ($this->accessPolicy->canViewAreaInAreaSchedule($query->actor, $query->facilityId, $area->id, $facility->carrierId)) {
                $allowedAreas[] = $area;
            }
        }

        $availableAreas = array_map(
            static fn (FacilityAreaSummary $area): array => [
                'id' => $area->id->toString(),
                'name' => $area->name,
            ],
            $allowedAreas,
        );

        $previous = $isoWeek->previous();
        $next = $isoWeek->next();

        $currentCalendarYear = $this->clock !== null ? (int) $this->clock->today()->format('Y') : $isoWeek->year;
        $resolver = new MultiYearReportingWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);
        $availableYears = $resolver->buildAvailableYears($facility, $isoWeek->year, $currentCalendarYear);

        $snapshot = $resolver->resolveForYear($facility, $allAreas, $query->year);
        $isDirty = $this->workspaceRepository->isDirty($query->facilityId, $query->year);
        $isPublicMaskedView = $query->actor->getPrimaryRole() === UserRole::Mitarbeiter;

        if ($snapshot === null) {
            $maxDay = $query->showWeekend ? 7 : 5;
            $weekdays = $this->buildWeekdays($isoWeek, $maxDay);
            $weekRangeLabel = sprintf(
                '%s - %s',
                $isoWeek->monday()->format('d.m.Y'),
                $query->showWeekend ? $isoWeek->sunday()->format('d.m.Y') : $isoWeek->friday()->format('d.m.Y'),
            );

            return new AreaScheduleView(
                facilityId: $facility->id->toString(),
                facilityName: $facility->name,
                storageMode: $facility->storageMode,
                workspaceLoaded: false,
                isDirty: false,
                year: $isoWeek->year,
                weekNumber: $isoWeek->week,
                weeksInYear: IsoWeek::weeksInYear($isoWeek->year),
                weekRangeLabel: $weekRangeLabel,
                previousYear: $previous->year,
                previousWeek: $previous->week,
                nextYear: $next->year,
                nextWeek: $next->week,
                weekdays: $weekdays,
                facilityDayNotices: [],
                availableAreas: $availableAreas,
                selectedAreaId: $query->selectedAreaId?->toString(),
                isPublicMaskedView: $isPublicMaskedView,
                areaGroups: [],
                useShortNames: $query->useShortNames,
                availableYears: $availableYears,
                hasWeekendEntries: false,
                showWeekend: $query->showWeekend,
            );
        }

        $isEmployeeViewer = $query->actor->highestRole() === UserRole::Mitarbeiter;
        $rawWeekRecord = $this->findWeekRecord($snapshot->weeks, $isoWeek->week);
        $weekRecord = $isEmployeeViewer
            ? $rawWeekRecord?->publishedAsWeekRecord()
            : $rawWeekRecord;
        $isWeekPublishedForViewer = !$isEmployeeViewer || $weekRecord !== null;

        $facilityNotices = $weekRecord->facilityDayNotices ?? [];
        $hasWeekendEntries = $weekRecord !== null && $weekRecord->hasWeekendEntries();
        $showWeekend = $hasWeekendEntries || $query->showWeekend;
        $maxDay = $showWeekend ? 7 : 5;
        $weekdays = $this->buildWeekdays($isoWeek, $maxDay);
        $weekRangeLabel = sprintf(
            '%s - %s',
            $isoWeek->monday()->format('d.m.Y'),
            $showWeekend ? $isoWeek->sunday()->format('d.m.Y') : $isoWeek->friday()->format('d.m.Y'),
        );

        if ($isEmployeeViewer && !$isWeekPublishedForViewer) {
            return new AreaScheduleView(
                facilityId: $facility->id->toString(),
                facilityName: $facility->name,
                storageMode: $facility->storageMode,
                workspaceLoaded: true,
                isDirty: $isDirty,
                year: $isoWeek->year,
                weekNumber: $isoWeek->week,
                weeksInYear: IsoWeek::weeksInYear($isoWeek->year),
                weekRangeLabel: $weekRangeLabel,
                previousYear: $previous->year,
                previousWeek: $previous->week,
                nextYear: $next->year,
                nextWeek: $next->week,
                weekdays: $weekdays,
                facilityDayNotices: [],
                availableAreas: $availableAreas,
                selectedAreaId: $query->selectedAreaId?->toString(),
                isPublicMaskedView: $isPublicMaskedView,
                areaGroups: [],
                useShortNames: $query->useShortNames,
                availableYears: $availableYears,
                hasWeekendEntries: false,
                showWeekend: $showWeekend,
                isWeekPublishedForViewer: false,
            );
        }

        /** @var array<string, EmployeeWeekRecord> $rowsByStaffId */
        $rowsByStaffId = [];
        if ($weekRecord !== null) {
            foreach ($weekRecord->employeeRows as $row) {
                $rowsByStaffId[$row->staffId->toString()] = $row;
            }
        }

        /** @var array<string, list<StaffMemberRecord>> $staffByAreaKey */
        $staffByAreaKey = [];
        /** @var list<StaffMemberRecord> $unassignedStaff */
        $unassignedStaff = [];

        /** @var array<string, string> $allAreaNamesById */
        $allAreaNamesById = [];
        foreach ($allAreas as $area) {
            $allAreaNamesById[$area->id->toString()] = $area->name;
        }

        /** @var array<string, FacilityAreaSummary> $allowedAreasById */
        $allowedAreasById = [];
        foreach ($allowedAreas as $area) {
            $allowedAreasById[$area->id->toString()] = $area;
            $staffByAreaKey[$area->id->toString()] = [];
        }

        $restrictToOwnStaffOnly = $isEmployeeViewer && !$facility->employeesCanViewTeamSchedule;

        $visibleStaffMembers = $restrictToOwnStaffOnly
            ? array_values(array_filter(
                $snapshot->staffMembers,
                fn (StaffMemberRecord $member): bool => $this->accessPolicy->isOwnStaff($query->actor, $member->id),
            ))
            : $snapshot->staffMembers;

        foreach ($visibleStaffMembers as $staff) {
            $staffRow = $rowsByStaffId[$staff->id->toString()] ?? null;
            if (!$staff->isActive && $staffRow === null) {
                continue;
            }

            if ($staff->areaId === null) {
                if ($query->selectedAreaId === null && $this->accessPolicy->canViewAreaInAreaSchedule($query->actor, $query->facilityId, null, $facility->carrierId)) {
                    $unassignedStaff[] = $staff;
                }
                continue;
            }

            $areaIdString = $staff->areaId->toString();
            if (!isset($allowedAreasById[$areaIdString])) {
                continue;
            }

            if ($query->selectedAreaId !== null && !$query->selectedAreaId->equals($staff->areaId)) {
                continue;
            }

            $staffByAreaKey[$areaIdString][] = $staff;
        }

        $activeCatalog = AbsenceCodeCatalog::withScheduleCodeCatalog(
            $facility->effectiveScheduleCodeCatalog($snapshot->scheduleCodeTemplates),
        );

        /** @var list<AreaGroupView> $areaGroups */
        $areaGroups = [];

        foreach ($allowedAreas as $area) {
            $areaIdString = $area->id->toString();
            if ($query->selectedAreaId !== null && !$query->selectedAreaId->equals($area->id)) {
                continue;
            }

            $members = $staffByAreaKey[$areaIdString] ?? [];
            if ($restrictToOwnStaffOnly && $members === []) {
                continue;
            }

            $areaGroups[] = $this->buildAreaGroup(
                areaId: $areaIdString,
                areaName: $area->name,
                staffMembers: $members,
                allStaffMembers: $visibleStaffMembers,
                allAreaNamesById: $allAreaNamesById,
                rowsByStaffId: $rowsByStaffId,
                query: $query,
                facilityCarrierId: $facility->carrierId,
                maxDay: $maxDay,
                activeCatalog: $activeCatalog,
            );
        }

        if ($unassignedStaff !== [] && $query->selectedAreaId === null) {
            $areaGroups[] = $this->buildAreaGroup(
                areaId: null,
                areaName: self::UNASSIGNED_AREA_LABEL,
                staffMembers: $unassignedStaff,
                allStaffMembers: $visibleStaffMembers,
                allAreaNamesById: $allAreaNamesById,
                rowsByStaffId: $rowsByStaffId,
                query: $query,
                facilityCarrierId: $facility->carrierId,
                maxDay: $maxDay,
                activeCatalog: $activeCatalog,
            );
        }

        return new AreaScheduleView(
            facilityId: $facility->id->toString(),
            facilityName: $facility->name,
            storageMode: $facility->storageMode,
            workspaceLoaded: true,
            isDirty: $isDirty,
            year: $isoWeek->year,
            weekNumber: $isoWeek->week,
            weeksInYear: IsoWeek::weeksInYear($isoWeek->year),
            weekRangeLabel: $weekRangeLabel,
            previousYear: $previous->year,
            previousWeek: $previous->week,
            nextYear: $next->year,
            nextWeek: $next->week,
            weekdays: $weekdays,
            facilityDayNotices: $facilityNotices,
            availableAreas: $availableAreas,
            selectedAreaId: $query->selectedAreaId?->toString(),
            isPublicMaskedView: $isPublicMaskedView,
            areaGroups: $areaGroups,
            useShortNames: $query->useShortNames,
            availableYears: $availableYears,
            hasWeekendEntries: $hasWeekendEntries,
            showWeekend: $showWeekend,
            isWeekPublishedForViewer: $isWeekPublishedForViewer,
        );
    }

    /**
     * @return list<array{dayOfWeek: int, shortLabel: string, dateLabel: string, isoDate: string}>
     */
    private function buildWeekdays(IsoWeek $isoWeek, int $maxDay): array
    {
        $weekdays = [];
        for ($d = 1; $d <= $maxDay; ++$d) {
            $date = $isoWeek->weekday($d);
            $weekdays[] = [
                'dayOfWeek' => $d,
                'shortLabel' => self::WEEKDAY_SHORT[$d],
                'dateLabel' => $date->format('d.m.'),
                'isoDate' => $date->format('Y-m-d'),
            ];
        }

        return $weekdays;
    }

    /**
     * @param list<StaffMemberRecord>           $staffMembers
     * @param list<StaffMemberRecord>           $allStaffMembers
     * @param array<string, string>             $allAreaNamesById
     * @param array<string, EmployeeWeekRecord> $rowsByStaffId
     */
    private function buildAreaGroup(
        ?string $areaId,
        string $areaName,
        array $staffMembers,
        array $allStaffMembers,
        array $allAreaNamesById,
        array $rowsByStaffId,
        BuildAreaScheduleQuery $query,
        ?CarrierId $facilityCarrierId = null,
        int $maxDay = 5,
        ?AbsenceCodeCatalog $activeCatalog = null,
    ): AreaGroupView {
        /** @var array<int, int> $dutyCountByDay */
        $dutyCountByDay = [];
        /** @var array<int, ?int> $earliestByDay */
        $earliestByDay = [];
        /** @var array<int, ?int> $latestByDay */
        $latestByDay = [];
        for ($d = 1; $d <= $maxDay; ++$d) {
            $dutyCountByDay[$d] = 0;
            $earliestByDay[$d] = null;
            $latestByDay[$d] = null;
        }

        /** @var list<AreaScheduleStaffEntryView> $entries */
        $entries = [];

        foreach ($staffMembers as $staff) {
            $weekRow = $rowsByStaffId[$staff->id->toString()] ?? null;
            $maskSensitive = $this->accessPolicy->shouldMaskSensitiveNote($query->actor, $query->facilityId, $staff, $facilityCarrierId);
            $canViewPrivateNote = $query->actor->hasEffectivePermission(Permission::ScheduleViewSensitive)
                || ($query->actor->getLinkedStaffId()?->equals($staff->id) ?? false);

            /** @var array<int, AreaScheduleDayCellView> $dayCells */
            $dayCells = [];

            for ($day = 1; $day <= $maxDay; ++$day) {
                $dayRecord = $weekRow?->days[$day] ?? null;
                $plannedBlocks = $dayRecord !== null ? $dayRecord->allPlannedBlocks() : [];
                $validBlocks = [];
                foreach ($plannedBlocks as $block) {
                    if ($this->isValidBlock($block)) {
                        $validBlocks[] = $block;
                    }
                }
                $isOnDuty = $validBlocks !== [];

                if ($isOnDuty) {
                    ++$dutyCountByDay[$day];

                    foreach ($validBlocks as $block) {
                        $startMinutes = ($block->startHour * 60) + $block->startMinute;
                        $endMinutes = ($block->endHour * 60) + $block->endMinute;

                        if ($earliestByDay[$day] === null || $startMinutes < $earliestByDay[$day]) {
                            $earliestByDay[$day] = $startMinutes;
                        }

                        if ($latestByDay[$day] === null || $endMinutes > $latestByDay[$day]) {
                            $latestByDay[$day] = $endMinutes;
                        }
                    }
                }

                $displayNote = $this->resolveDisplayNote($dayRecord, $maskSensitive, $activeCatalog);
                $dayEvents = $this->buildHomeDayEventViews(
                    events: $dayRecord->dayEvents ?? [],
                    homeAreaId: $areaId,
                    allAreaNamesById: $allAreaNamesById,
                    canViewPrivateNote: $canViewPrivateNote,
                );

                $block2Formatted = $this->formatBlock($dayRecord?->block2);
                if ($dayRecord !== null && $dayRecord->additionalBlocks !== []) {
                    $extraLabels = array_map(
                        fn (ShiftBlockRecord $extra): string => (string) $this->formatBlock($extra),
                        $dayRecord->additionalBlocks,
                    );
                    $block2Formatted = $block2Formatted !== null
                        ? $block2Formatted.', '.implode(', ', $extraLabels)
                        : implode(', ', $extraLabels);
                }

                $dayCells[$day] = new AreaScheduleDayCellView(
                    dayOfWeek: $day,
                    block1Formatted: $this->formatBlock($dayRecord?->block1),
                    block2Formatted: $block2Formatted,
                    displayNote: $displayNote,
                    isOnDuty: $isOnDuty,
                    dayEvents: $dayEvents,
                );
            }

            $isMaskedColleague = $query->actor->highestRole() === UserRole::Mitarbeiter
                && !$this->accessPolicy->isOwnStaff($query->actor, $staff->id);
            $visibleName = $isMaskedColleague ? $staff->publicScheduleName() : $staff->displayName;

            $entries[] = new AreaScheduleStaffEntryView(
                staffId: $staff->id->toString(),
                displayName: $visibleName,
                isActive: $staff->isActive,
                days: $dayCells,
                shortName: $isMaskedColleague ? $visibleName : $staff->shortName,
            );
        }

        /** @var list<AreaScheduleStaffEntryView> $incomingSupportEntries */
        $incomingSupportEntries = [];
        if ($areaId !== null) {
            foreach ($allStaffMembers as $guestStaff) {
                $guestHomeAreaId = $guestStaff->areaId?->toString();
                if ($guestHomeAreaId === $areaId) {
                    continue;
                }

                $guestWeekRow = $rowsByStaffId[$guestStaff->id->toString()] ?? null;
                if ($guestWeekRow === null) {
                    continue;
                }

                $hasAnyIncoming = false;
                /** @var array<int, AreaScheduleDayCellView> $guestDayCells */
                $guestDayCells = [];
                $homeLabel = $guestHomeAreaId !== null
                    ? ($allAreaNamesById[$guestHomeAreaId] ?? self::UNASSIGNED_AREA_LABEL)
                    : 'Springer';

                for ($day = 1; $day <= $maxDay; ++$day) {
                    $guestDayRecord = $guestWeekRow->days[$day] ?? null;
                    /** @var list<AreaScheduleDayEventView> $incomingEvents */
                    $incomingEvents = [];
                    foreach ($guestDayRecord->dayEvents ?? [] as $event) {
                        if (!$event->countsInGroupCoverage || $event->targetAreaId === null) {
                            continue;
                        }
                        if ($event->targetAreaId->toString() !== $areaId) {
                            continue;
                        }
                        $hasAnyIncoming = true;
                        $timeRange = $event->timeRangeFormatted();
                        $label = $timeRange !== null
                            ? sprintf('Aushilfe aus %s: %s', $homeLabel, $timeRange)
                            : sprintf('Aushilfe aus %s', $homeLabel);
                        $incomingEvents[] = new AreaScheduleDayEventView(
                            label: $label,
                            variant: 'incoming',
                            privateNote: null,
                            enteredByEmployee: $event->enteredByEmployee,
                        );
                    }

                    $guestDayCells[$day] = new AreaScheduleDayCellView(
                        dayOfWeek: $day,
                        block1Formatted: null,
                        block2Formatted: null,
                        displayNote: null,
                        isOnDuty: $incomingEvents !== [],
                        dayEvents: $incomingEvents,
                    );
                }

                if ($hasAnyIncoming) {
                    $isMaskedGuest = $query->actor->highestRole() === UserRole::Mitarbeiter
                        && !$this->accessPolicy->isOwnStaff($query->actor, $guestStaff->id);
                    $guestVisibleName = $isMaskedGuest ? $guestStaff->publicScheduleName() : $guestStaff->displayName;

                    $incomingSupportEntries[] = new AreaScheduleStaffEntryView(
                        staffId: $guestStaff->id->toString(),
                        displayName: $guestVisibleName,
                        isActive: $guestStaff->isActive,
                        days: $guestDayCells,
                        shortName: $isMaskedGuest ? $guestVisibleName : $guestStaff->shortName,
                    );
                }
            }
        }

        /** @var array<int, AreaDayCoverageView> $dailyCoverage */
        $dailyCoverage = [];
        for ($day = 1; $day <= $maxDay; ++$day) {
            $dailyCoverage[$day] = new AreaDayCoverageView(
                dayOfWeek: $day,
                staffOnDutyCount: $dutyCountByDay[$day],
                earliestArrival: $earliestByDay[$day] !== null ? TimeOfDay::fromMinutesSinceMidnight($earliestByDay[$day])->format() : null,
                latestDeparture: $latestByDay[$day] !== null ? TimeOfDay::fromMinutesSinceMidnight($latestByDay[$day])->format() : null,
            );
        }

        return new AreaGroupView(
            areaId: $areaId,
            areaName: $areaName,
            staffEntries: $entries,
            dailyCoverage: $dailyCoverage,
            incomingSupportEntries: $incomingSupportEntries,
        );
    }

    /**
     * @param list<DayEventRecord>  $events
     * @param array<string, string> $allAreaNamesById
     *
     * @return list<AreaScheduleDayEventView>
     */
    private function buildHomeDayEventViews(
        array $events,
        ?string $homeAreaId,
        array $allAreaNamesById,
        bool $canViewPrivateNote,
    ): array {
        $views = [];
        foreach ($events as $event) {
            $timeRange = $event->timeRangeFormatted();
            $targetAreaId = $event->targetAreaId?->toString();
            if ($event->countsInGroupCoverage && $targetAreaId !== null && $targetAreaId !== $homeAreaId) {
                $targetName = $allAreaNamesById[$targetAreaId] ?? 'anderer Bereich';
                $label = $timeRange !== null
                    ? sprintf('Aushilfe in %s: %s', $targetName, $timeRange)
                    : sprintf('Aushilfe in %s', $targetName);
                $variant = 'outgoing';
            } else {
                $label = $timeRange !== null
                    ? sprintf('%s %s', $event->title, $timeRange)
                    : $event->title;
                $variant = $event->countsInGroupCoverage ? 'neutral' : 'non-coverage';
            }

            $views[] = new AreaScheduleDayEventView(
                label: $label,
                variant: $variant,
                privateNote: $canViewPrivateNote ? $event->privateNote : null,
                enteredByEmployee: $event->enteredByEmployee,
            );
        }

        return $views;
    }

    /**
     * @param list<WeekScheduleRecord> $weeks
     */
    private function findWeekRecord(array $weeks, int $weekNumber): ?WeekScheduleRecord
    {
        foreach ($weeks as $week) {
            if ($week->weekNumber === $weekNumber) {
                return $week;
            }
        }

        return null;
    }

    private function resolveDisplayNote(
        ?DayEntryRecord $dayRecord,
        bool $maskSensitive,
        ?AbsenceCodeCatalog $catalogOverride = null,
    ): ?string {
        $rawNote = $dayRecord?->dayNote;
        if ($rawNote === null || trim($rawNote) === '') {
            return null;
        }

        $catalog = $catalogOverride ?? $this->catalog;
        if ($maskSensitive && $catalog->isSensitiveAbsenceNote($rawNote)) {
            return ReportingAccessPolicy::MASKED_ABSENCE_LABEL;
        }

        return $catalog->expandLabel($rawNote);
    }

    private function isValidBlock(?ShiftBlockRecord $block): bool
    {
        if ($block === null) {
            return false;
        }

        $startMinutes = ($block->startHour * 60) + $block->startMinute;
        $endMinutes = ($block->endHour * 60) + $block->endMinute;

        return $endMinutes > $startMinutes;
    }

    private function formatBlock(?ShiftBlockRecord $block): ?string
    {
        if ($block === null) {
            return null;
        }

        return sprintf('%02d:%02d - %02d:%02d', $block->startHour, $block->startMinute, $block->endHour, $block->endMinute);
    }
}
