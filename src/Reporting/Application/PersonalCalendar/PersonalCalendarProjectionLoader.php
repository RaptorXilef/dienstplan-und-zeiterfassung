<?php

declare(strict_types=1);

namespace App\Reporting\Application\PersonalCalendar;

use App\Contracts\AbsenceRequests\ApprovedAbsenceLookupInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\Projection\AnnualWorkspaceProjectionService;
use App\Reporting\Application\Projection\MultiYearReportingWorkspaceResolver;
use App\Reporting\Application\Projection\ProjectedDay;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\Reporting\Application\ReportingStaffNotFoundException;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\Timeline\DayWorkTimelineBuilder;
use App\SharedKernel\Domain\Timeline\DayWorkTimelineView;
use App\SharedKernel\Domain\Timeline\TimelineBlock;
use App\SharedKernel\Domain\Timeline\TimelineSegment;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;

final readonly class PersonalCalendarProjectionLoader
{
    /** @var array<int, string> */
    public const array MONTH_NAMES = [
        1 => 'Januar',
        2 => 'Februar',
        3 => 'Maerz',
        4 => 'April',
        5 => 'Mai',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'August',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Dezember',
    ];

    /** @var array<int, string> */
    public const array MONTH_SHORT_NAMES = [
        1 => 'Jan',
        2 => 'Feb',
        3 => 'Mrz',
        4 => 'Apr',
        5 => 'Mai',
        6 => 'Jun',
        7 => 'Jul',
        8 => 'Aug',
        9 => 'Sep',
        10 => 'Okt',
        11 => 'Nov',
        12 => 'Dez',
    ];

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

    /** @var array<int, string> */
    private const array WEEKDAY_LONG = [
        1 => 'Montag',
        2 => 'Dienstag',
        3 => 'Mittwoch',
        4 => 'Donnerstag',
        5 => 'Freitag',
        6 => 'Samstag',
        7 => 'Sonntag',
    ];

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ClockInterface $clock,
        private AnnualWorkspaceProjectionService $projectionService = new AnnualWorkspaceProjectionService(),
        private ReportingAccessPolicy $accessPolicy = new ReportingAccessPolicy(),
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private ?ApprovedAbsenceLookupInterface $approvedAbsenceLookup = null,
        private CalendarDayClassifier $classifier = new CalendarDayClassifier(),
        private DayWorkTimelineBuilder $timelineBuilder = new DayWorkTimelineBuilder(),
    ) {
    }

    public function load(
        FacilityId $facilityId,
        int $year,
        StaffId $staffId,
        AuthenticatedActorInterface $actor,
    ): PersonalCalendarContext {
        if ($year < WorkspaceSnapshot::MIN_PLANNING_YEAR || $year > WorkspaceSnapshot::MAX_PLANNING_YEAR) {
            throw new \InvalidArgumentException(sprintf('Planungsjahr muss zwischen %d und %d liegen, erhalten: %d.', WorkspaceSnapshot::MIN_PLANNING_YEAR, WorkspaceSnapshot::MAX_PLANNING_YEAR, $year));
        }

        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        $hasFacilityAccess = $this->accessPolicy->canAccessFacility($actor, $facilityId, $facility?->carrierId);
        $hasPersonalHomeAccess = !$hasFacilityAccess
            && $this->accessPolicy->canAccessPersonalHomeFacility($actor, $facilityId, $facility?->carrierId)
            && $this->accessPolicy->isOwnStaff($actor, $staffId);
        if (!$hasFacilityAccess && !$hasPersonalHomeAccess) {
            throw new ReportingAccessDeniedException('Kein Zugriff auf diese Einrichtung.');
        }

        if ($facility === null) {
            throw ReportingFacilityNotFoundException::forId($facilityId);
        }

        $today = $this->clock->today()->setTime(0, 0, 0);
        $areas = $this->facilityDirectory->findAreasByFacilityId($facilityId);
        $period = AnnualCutoffDate::calendarYear()->resolvePeriodByEndYear($year);
        $resolver = new MultiYearReportingWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);
        $availableYears = $resolver->buildAvailableYears($facility, $year, (int) $today->format('Y'));
        $resolved = $resolver->resolveForPeriod($facility, $areas, $period);

        $isOwnStaff = $this->accessPolicy->isOwnStaff($actor, $staffId);
        $publishedOnly = $actor->highestRole() === UserRole::Mitarbeiter;
        $canViewTimesheet = $this->accessPolicy->canViewTimesheet($actor, $facilityId, $staffId, $facility->carrierId);
        $canAccessAbsenceRequests = (
            ($this->accessPolicy->canPerformOwnSelfServiceAction($actor, $facilityId, Permission::AbsenceRequestSubmitOwn, $facility->carrierId) && $actor->getLinkedStaffId() !== null)
            || ($hasFacilityAccess && $actor->hasEffectivePermission(Permission::AbsenceRequestManage))
        );

        if ($resolved === null) {
            if ($publishedOnly && !$isOwnStaff) {
                throw new ReportingAccessDeniedException('Kein Zugriff auf den Kalender anderer Mitarbeitender.');
            }

            return new PersonalCalendarContext(
                facility: $facility,
                workspaceLoaded: false,
                staffId: $staffId->toString(),
                staffDisplayName: '',
                areaName: null,
                flextimeModeLabel: null,
                availableYears: $availableYears,
                today: $today,
                isOwnCalendar: $isOwnStaff,
                canSwitchStaff: false,
                selectableStaff: [],
                canViewTimesheet: $canViewTimesheet,
                canAccessAbsenceRequests: $canAccessAbsenceRequests,
                timeTrackingEnabled: $facility->timeTrackingEnabled,
                publishedOnly: $publishedOnly,
                employeeProjection: null,
                absenceCatalog: new AbsenceCodeCatalog($facility->effectiveScheduleCodeCatalog()),
                approvedAbsencesByDate: [],
                extraOwnEventsByDate: [],
            );
        }

        $primarySnapshot = $resolved['primarySnapshot'];
        $staff = $this->findStaff($primarySnapshot->staffMembers, $staffId);
        if ($staff === null) {
            throw ReportingStaffNotFoundException::forId($staffId);
        }

        if (!$this->accessPolicy->canViewPersonalCalendar($actor, $facilityId, $staff, $facility->carrierId)) {
            throw new ReportingAccessDeniedException('Kein Zugriff auf den Kalender dieses Mitarbeiters.');
        }

        $scheduleCodeCatalog = $facility->effectiveScheduleCodeCatalog($primarySnapshot->scheduleCodeTemplates);
        $absenceCatalog = new AbsenceCodeCatalog($scheduleCodeCatalog);
        $useTrackedTime = $facility->timeTrackingEnabled;

        $projection = $this->projectionService->projectPeriod(
            period: $period,
            primarySnapshot: $primarySnapshot,
            snapshotsByYear: $resolved['snapshotsByYear'],
            areasOverride: $areas,
            useTrackedTime: $useTrackedTime,
            publishedOnly: $publishedOnly,
            scheduleCodeCatalog: $scheduleCodeCatalog,
            timeTrackingEnabled: $facility->timeTrackingEnabled,
            timeTrackingEnabledFrom: $facility->timeTrackingEnabledFrom,
            today: $today,
        );

        $employeeProjection = $projection->findEmployee($staffId);
        if ($employeeProjection === null) {
            throw ReportingStaffNotFoundException::forId($staffId);
        }

        $approvedAll = $this->approvedAbsenceLookup?->findForWeek(
            $facilityId,
            sprintf('%04d-01-01', $year),
            sprintf('%04d-12-31', $year),
        ) ?? [];
        $approvedAbsencesByDate = $approvedAll[$staffId->toString()] ?? [];

        $extraOwnEventsByDate = ($publishedOnly && $isOwnStaff)
            ? $this->collectOwnSubmittedEvents($resolved['snapshotsByYear'], $staffId)
            : [];

        $selectableStaff = [];
        foreach ($primarySnapshot->staffMembers as $member) {
            if ($this->accessPolicy->canViewPersonalCalendar($actor, $facilityId, $member, $facility->carrierId)) {
                $selectableStaff[] = [
                    'id' => $member->id->toString(),
                    'displayName' => $member->displayName,
                ];
            }
        }
        usort(
            $selectableStaff,
            static fn (array $a, array $b): int => strnatcasecmp($a['displayName'], $b['displayName']),
        );

        $flextimeModeLabel = match (true) {
            $staff->flextimeConfig->isFullFlextime() => 'Voll-Gleitzeit',
            $staff->flextimeConfig->isHybridFlextime() => 'Hybrid-Gleitzeit',
            default => null,
        };

        return new PersonalCalendarContext(
            facility: $facility,
            workspaceLoaded: true,
            staffId: $staff->id->toString(),
            staffDisplayName: $staff->displayName,
            areaName: $employeeProjection->areaName,
            flextimeModeLabel: $flextimeModeLabel,
            availableYears: $availableYears,
            today: $today,
            isOwnCalendar: $isOwnStaff,
            canSwitchStaff: count($selectableStaff) > 1,
            selectableStaff: $selectableStaff,
            canViewTimesheet: $canViewTimesheet,
            canAccessAbsenceRequests: $canAccessAbsenceRequests,
            timeTrackingEnabled: $facility->timeTrackingEnabled,
            publishedOnly: $publishedOnly,
            employeeProjection: $employeeProjection,
            absenceCatalog: $absenceCatalog,
            approvedAbsencesByDate: $approvedAbsencesByDate,
            extraOwnEventsByDate: $extraOwnEventsByDate,
        );
    }

    public function buildDayCell(
        PersonalCalendarContext $context,
        \DateTimeImmutable $date,
        bool $includeTimeline = false,
    ): CalendarDayCellView {
        $isoDate = $date->format('Y-m-d');
        $todayIso = $context->today->format('Y-m-d');
        $dayOfMonth = (int) $date->format('j');
        $dayOfWeek = (int) $date->format('N');
        $isoWeek = IsoWeek::fromDate($date);
        $isToday = $isoDate === $todayIso;
        $isPast = $isoDate < $todayIso;
        $isWeekend = $dayOfWeek >= 6;

        $projected = $context->employeeProjection?->daysByIsoDate[$isoDate] ?? null;
        $approvedAbsence = $context->approvedAbsencesByDate[$isoDate] ?? null;

        $classification = $this->classifier->classify(
            projected: $projected,
            dayOfWeek: $dayOfWeek,
            isoDate: $isoDate,
            todayIso: $todayIso,
            catalog: $context->absenceCatalog,
            timeTrackingEnabled: $context->timeTrackingEnabled,
            approvedAbsence: $approvedAbsence,
        );

        $status = $classification['status'];
        $statusLabel = $classification['label'];
        $hasRemoteWork = $classification['hasRemoteWork'];

        $plannedBlocks = $this->extractPlannedBlocks($projected);
        $plannedBlockLabels = array_map($this->formatShiftBlock(...), $plannedBlocks);

        $actualSegments = $this->extractActualSegments($projected);

        // Build concise Plan summary
        $plannedSummary = null;
        if ($plannedBlockLabels !== []) {
            $plannedSummary = implode(', ', $plannedBlockLabels);
        } elseif (
            $projected !== null
            && $projected->isFlextimeDay
            && !$status->isAbsence()
            && $status !== CalendarDayStatus::Holiday
            && $status !== CalendarDayStatus::Inactive
            && $status !== CalendarDayStatus::Weekend
        ) {
            $flexTarget = $projected->effectiveDailyTarget->isPositive()
                ? $projected->effectiveDailyTarget->toInt()
                : $projected->plannedDailyTargetNetMinutes;
            $plannedSummary = $flexTarget > 0
                ? sprintf('Gleitzeit %s', Minutes::fromInt($flexTarget)->format())
                : 'Gleitzeit';
        }

        // Build concise Ist summary
        $actualSummary = null;
        if ($actualSegments !== []) {
            $actualSummary = implode(', ', array_map(
                static fn (CalendarTrackedSegmentView $seg): string => $seg->rangeLabel,
                $actualSegments,
            ));
        }

        // Merge day events (stripping privateNote strictly whenever not viewing own calendar!)
        $events = $this->mergeEvents($projected->dayEvents ?? [], $context->extraOwnEventsByDate[$isoDate] ?? [], $context->isOwnCalendar);

        $targetMinutes = $projected !== null ? $projected->effectiveDailyTarget : Minutes::zero();
        $netMinutes = $projected !== null ? $projected->netTime : Minutes::zero();
        $deltaMinutes = $projected !== null ? $projected->dailyDelta : Minutes::zero();
        $breakMinutes = $projected !== null ? $projected->breakMinutes : 0;

        $scheduleNote = ($projected !== null && trim($projected->expandedScheduleNote) !== '')
            ? trim($projected->expandedScheduleNote)
            : null;
        $facilityNotice = ($projected !== null && $projected->facilityDayNotice !== null && trim($projected->facilityDayNotice) !== '')
            ? trim($projected->facilityDayNotice)
            : null;

        $tooltipParts = [sprintf('%s, %s', self::WEEKDAY_SHORT[$dayOfWeek], $date->format('d.m.Y'))];
        if ($status !== CalendarDayStatus::Weekend && $status !== CalendarDayStatus::NonWorking) {
            $tooltipParts[] = $statusLabel;
        }
        if ($plannedSummary !== null) {
            $tooltipParts[] = 'Plan: '.$plannedSummary;
        }
        if ($actualSummary !== null) {
            $actualTooltip = 'Ist: '.$actualSummary.($hasRemoteWork ? ' [HO]' : '');
            if ($projected !== null && $projected->continuesNextDay) {
                $actualTooltip .= ' (Nachtuebergreifend Folgetag)';
            }
            if ($projected !== null && $projected->continuesFromPreviousDay) {
                $actualTooltip .= ' (Nachtuebergreifend Vortag)';
            }
            $tooltipParts[] = $actualTooltip;
        }
        foreach ($events as $event) {
            $tooltipParts[] = $event->timeRange !== null
                ? sprintf('%s (%s)', $event->title, $event->timeRange)
                : $event->title;
        }

        $timeline = $includeTimeline
            ? $this->buildDayTimeline($projected, $status, $plannedBlocks, $actualSegments)
            : null;

        return new CalendarDayCellView(
            isoDate: $isoDate,
            dayOfMonth: $dayOfMonth,
            dayOfWeek: $dayOfWeek,
            weekdayShort: self::WEEKDAY_SHORT[$dayOfWeek],
            weekdayLong: self::WEEKDAY_LONG[$dayOfWeek],
            dateGerman: $date->format('d.m.Y'),
            isoYear: $isoWeek->year,
            isoWeek: $isoWeek->week,
            isToday: $isToday,
            isPast: $isPast,
            isWeekend: $isWeekend,
            status: $status,
            statusCssClass: $status->cssClass(),
            statusLabel: $statusLabel,
            showCompactStatusPill: $status->showsCompactPill(),
            hasRemoteWork: $hasRemoteWork,
            plannedSummary: $plannedSummary,
            actualSummary: $actualSummary,
            plannedBlockLabels: $plannedBlockLabels,
            actualSegments: $actualSegments,
            breakMinutes: $breakMinutes,
            targetFormatted: $targetMinutes->format(),
            netFormatted: $netMinutes->format(),
            deltaFormatted: $deltaMinutes->formatSigned(),
            deltaMinutes: $deltaMinutes->toInt(),
            scheduleNote: $scheduleNote,
            facilityNotice: $facilityNotice,
            employeeTimesheetNote: $projected?->employeeTimesheetNote,
            wasRetroactivelyEdited: $projected !== null && $projected->wasRetroactivelyEdited,
            physicalPresenceLabel: $projected?->physicalPresenceLabel,
            spontaneousOvertimeReason: $projected?->spontaneousOvertimeReason,
            hasEvents: $events !== [],
            events: $events,
            tooltipSummary: implode(' | ', $tooltipParts),
            timeline: $timeline,
            continuesNextDay: $projected !== null && $projected->continuesNextDay,
            continuesFromPreviousDay: $projected !== null && $projected->continuesFromPreviousDay,
        );
    }

    /**
     * @param list<ShiftBlockRecord>           $plannedBlocks
     * @param list<CalendarTrackedSegmentView> $actualSegments
     */
    private function buildDayTimeline(
        ?ProjectedDay $projected,
        CalendarDayStatus $status,
        array $plannedBlocks,
        array $actualSegments,
    ): ?DayWorkTimelineView {
        if ($projected === null) {
            return null;
        }

        $showFlextime = $projected->isFlextimeDay
            && !$status->isAbsence()
            && $status !== CalendarDayStatus::Holiday
            && $status !== CalendarDayStatus::Inactive
            && $status !== CalendarDayStatus::Weekend;

        $timelinePlannedBlocks = [];
        if (!$showFlextime) {
            foreach ($plannedBlocks as $index => $block) {
                $prefix = $index === 0 ? 'Geplanter Dienst' : sprintf('Geplanter Dienst Block %d', $index + 1);
                $timelinePlannedBlocks[] = TimelineBlock::fromHoursMinutes(
                    startHour: $block->startHour,
                    startMinute: $block->startMinute,
                    endHour: $block->endHour,
                    endMinute: $block->endMinute,
                    label: sprintf('%s %s', $prefix, $this->formatShiftBlock($block)),
                );
            }
        }

        $timelineSegments = [];
        if ($projected->trackedBlocks !== []) {
            foreach ($projected->trackedBlocks as $index => $block) {
                $rawLoc = $projected->trackedBlockWorkLocations[$index] ?? WorkLocation::OnSite->value;
                $timelineSegments[] = TimelineSegment::fromHoursMinutes(
                    startHour: $block->startHour,
                    startMinute: $block->startMinute,
                    endHour: $block->endHour,
                    endMinute: $block->endMinute,
                    workLocation: WorkLocation::fromStringOrDefault($rawLoc),
                );
            }
        } elseif ($projected->actualCorrectionUsed) {
            foreach ($this->extractActualCorrectionBlocks($projected) as $block) {
                $timelineSegments[] = TimelineSegment::fromHoursMinutes(
                    startHour: $block->startHour,
                    startMinute: $block->startMinute,
                    endHour: $block->endHour,
                    endMinute: $block->endMinute,
                    workLocation: WorkLocation::OnSite,
                );
            }
        }

        $timelineBreaks = [];
        foreach ($projected->trackedBreakBlocks as $breakBlock) {
            $timelineBreaks[] = TimelineSegment::fromHoursMinutes(
                startHour: $breakBlock->startHour,
                startMinute: $breakBlock->startMinute,
                endHour: $breakBlock->endHour,
                endMinute: $breakBlock->endMinute,
            );
        }

        if (!$showFlextime && $timelinePlannedBlocks === [] && $timelineSegments === [] && $timelineBreaks === [] && $actualSegments === []) {
            return null;
        }

        $flextimeTarget = $projected->effectiveDailyTarget->isPositive()
            ? $projected->effectiveDailyTarget->toInt()
            : $projected->plannedDailyTargetNetMinutes;

        return $this->timelineBuilder->build(
            plannedBlocks: $timelinePlannedBlocks,
            segments: $timelineSegments,
            breaks: $timelineBreaks,
            now: null,
            isFlextimeDay: $showFlextime,
            flextimeDailyTargetNetMinutes: $showFlextime ? $flextimeTarget : null,
            flextimeLabel: $showFlextime ? $projected->flextimeLabel : null,
            creditedNetMinutes: $projected->netTime->toInt(),
            compact: true,
            emptyActualLabel: 'Keine Ist-Buchung',
        );
    }

    /**
     * @return list<ShiftBlockRecord>
     */
    private function extractPlannedBlocks(?ProjectedDay $projected): array
    {
        if ($projected === null) {
            return [];
        }

        $blocks = [];
        if ($projected->plannedBlock1 !== null) {
            $blocks[] = $projected->plannedBlock1;
        }
        if ($projected->plannedBlock2 !== null) {
            $blocks[] = $projected->plannedBlock2;
        }
        foreach ($projected->plannedAdditionalBlocks as $extra) {
            $blocks[] = $extra;
        }

        return $blocks;
    }

    /**
     * @return list<ShiftBlockRecord>
     */
    private function extractActualCorrectionBlocks(ProjectedDay $projected): array
    {
        $blocks = [];
        if ($projected->block1 !== null) {
            $blocks[] = $projected->block1;
        }
        if ($projected->block2 !== null) {
            $blocks[] = $projected->block2;
        }
        foreach ($projected->additionalBlocks as $extra) {
            $blocks[] = $extra;
        }

        return $blocks;
    }

    /**
     * @return list<CalendarTrackedSegmentView>
     */
    private function extractActualSegments(?ProjectedDay $projected): array
    {
        if ($projected === null) {
            return [];
        }

        $segments = [];
        if ($projected->trackedBlocks !== []) {
            foreach ($projected->trackedBlocks as $index => $block) {
                $loc = WorkLocation::fromStringOrDefault($projected->trackedBlockWorkLocations[$index] ?? null);
                $start = sprintf('%02d:%02d', $block->startHour, $block->startMinute);
                $end = sprintf('%02d:%02d', $block->endHour, $block->endMinute);
                $segments[] = new CalendarTrackedSegmentView(
                    start: $start,
                    end: $end,
                    rangeLabel: $start.'-'.$end,
                    isRemote: $loc->isRemote(),
                    locationLabel: $loc->label(),
                    locationShortLabel: $loc->shortLabel(),
                );
            }

            return $segments;
        }

        if ($projected->actualCorrectionUsed) {
            foreach ($this->extractActualCorrectionBlocks($projected) as $block) {
                $start = sprintf('%02d:%02d', $block->startHour, $block->startMinute);
                $end = sprintf('%02d:%02d', $block->endHour, $block->endMinute);
                $segments[] = new CalendarTrackedSegmentView(
                    start: $start,
                    end: $end,
                    rangeLabel: $start.'-'.$end,
                    isRemote: false,
                    locationLabel: WorkLocation::OnSite->label(),
                    locationShortLabel: WorkLocation::OnSite->shortLabel(),
                );
            }
        }

        return $segments;
    }

    /**
     * @param list<DayEventRecord> $publishedEvents
     * @param list<DayEventRecord> $extraOwnEvents
     *
     * @return list<CalendarDayEventView>
     */
    private function mergeEvents(array $publishedEvents, array $extraOwnEvents, bool $isOwnCalendar): array
    {
        /** @var array<string, DayEventRecord> $byId */
        $byId = [];
        foreach ($publishedEvents as $event) {
            $byId[$event->id] = $event;
        }
        foreach ($extraOwnEvents as $event) {
            $byId[$event->id] ??= $event;
        }

        $views = [];
        foreach ($byId as $event) {
            $views[] = new CalendarDayEventView(
                id: $event->id,
                code: $event->code,
                title: $event->title,
                timeRange: $event->timeRangeFormatted(),
                note: $event->note,
                // Strict DSGVO privacy: privateNote is visible ONLY to the employee themselves!
                privateNote: $isOwnCalendar ? $event->privateNote : null,
                enteredByEmployee: $event->enteredByEmployee,
            );
        }

        return $views;
    }

    /**
     * Collects ONLY employee-submitted day events from raw workspace snapshots (never leaking draft shifts or management notes).
     *
     * @param array<int, WorkspaceSnapshot> $snapshotsByYear
     *
     * @return array<string, list<DayEventRecord>>
     */
    private function collectOwnSubmittedEvents(array $snapshotsByYear, StaffId $staffId): array
    {
        /** @var array<string, list<DayEventRecord>> $byDate */
        $byDate = [];
        $staffIdStr = $staffId->toString();

        foreach ($snapshotsByYear as $yearKey => $snapshot) {
            foreach ($snapshot->weeks as $week) {
                $isoWeek = new IsoWeek($yearKey, $week->weekNumber);
                foreach ($week->employeeRows as $row) {
                    if ($row->staffId->toString() !== $staffIdStr) {
                        continue;
                    }
                    foreach ($row->days as $dayOfWeek => $dayEntry) {
                        if ($dayEntry->dayEvents === []) {
                            continue;
                        }
                        $isoDate = $isoWeek->weekday($dayOfWeek)->format('Y-m-d');
                        foreach ($dayEntry->dayEvents as $event) {
                            if ($event->enteredByEmployee) {
                                $byDate[$isoDate][] = $event;
                            }
                        }
                    }
                }
            }
        }

        return $byDate;
    }

    /**
     * @param list<StaffMemberRecord> $staffMembers
     */
    private function findStaff(array $staffMembers, StaffId $staffId): ?StaffMemberRecord
    {
        foreach ($staffMembers as $member) {
            if ($member->id->equals($staffId)) {
                return $member;
            }
        }

        return null;
    }

    private function formatShiftBlock(ShiftBlockRecord $block): string
    {
        return sprintf(
            '%02d:%02d-%02d:%02d',
            $block->startHour,
            $block->startMinute,
            $block->endHour,
            $block->endMinute,
        );
    }
}
