<?php

declare(strict_types=1);

namespace App\Reporting\Application\WeeklySchedulePdf;

use App\Contracts\AbsenceRequests\ApprovedAbsenceBadge;
use App\Contracts\AbsenceRequests\ApprovedAbsenceLookupInterface;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Reporting\Application\Projection\AnnualWorkspaceProjectionService;
use App\Reporting\Application\Projection\MultiYearReportingWorkspaceResolver;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\SimpleScheduleCellFormatter;
use App\ShiftPlanning\Domain\WeekDraftDiffEvaluator;
use App\ShiftPlanning\Domain\WeeklyBalanceResult;
use App\ShiftPlanning\Domain\WeekPublicationStatus;

final readonly class BuildWeeklySchedulePdfHandler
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
        private AnnualWorkspaceProjectionService $projectionService = new AnnualWorkspaceProjectionService(),
        private ReportingAccessPolicy $accessPolicy = new ReportingAccessPolicy(),
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
        private WeekDraftDiffEvaluator $diffEvaluator = new WeekDraftDiffEvaluator(),
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private ?ApprovedAbsenceLookupInterface $approvedAbsenceLookup = null,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function handle(BuildWeeklySchedulePdfQuery $query): WeeklySchedulePdfView
    {
        $isoWeek = new IsoWeek($query->year, $query->weekNumber);
        $mode = $query->mode === BuildWeeklySchedulePdfQuery::MODE_SIMPLE
            ? BuildWeeklySchedulePdfQuery::MODE_SIMPLE
            : BuildWeeklySchedulePdfQuery::MODE_NORMAL;
        $source = $query->source === BuildWeeklySchedulePdfQuery::SOURCE_PUBLISHED
            ? BuildWeeklySchedulePdfQuery::SOURCE_PUBLISHED
            : BuildWeeklySchedulePdfQuery::SOURCE_DRAFT;

        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);

        if (!$this->accessPolicy->canExportWeeklySchedulePdf($query->actor, $query->facilityId, $facility?->carrierId)) {
            throw new ReportingAccessDeniedException('Der Wochenplan-PDF-Export ist nur fuer Planung, Leitung, Traeger und Administration verfuegbar.');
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
        /** @var array<string, string> $allAreaNamesById */
        $allAreaNamesById = [];
        foreach ($allAreas as $area) {
            $allAreaNamesById[$area->id->toString()] = $area->name;
            if ($this->accessPolicy->canViewAreaInAreaSchedule($query->actor, $query->facilityId, $area->id, $facility->carrierId)) {
                $allowedAreas[] = $area;
            }
        }

        $activeAreaName = 'Alle Bereiche';
        if ($query->selectedAreaId !== null && isset($allAreaNamesById[$query->selectedAreaId->toString()])) {
            $activeAreaName = $allAreaNamesById[$query->selectedAreaId->toString()];
        }

        $resolver = new MultiYearReportingWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);
        $snapshot = $resolver->resolveForYear($facility, $allAreas, $isoWeek->year);

        $hasSensitiveAccess = $this->accessPolicy->canViewSensitiveReports($query->actor, $query->facilityId, $facility->carrierId);
        $maxDetailLevel = $this->accessPolicy->maxWeeklySchedulePdfDetailLevel($query->actor);
        $effectiveDetailLevel = $mode === BuildWeeklySchedulePdfQuery::MODE_SIMPLE
            ? 1
            : max(1, min($maxDetailLevel, $query->requestedDetailLevel ?? $facility->defaultViewDetailLevel));

        if ($snapshot === null) {
            $maxDay = $query->showWeekend ? 7 : 5;

            return new WeeklySchedulePdfView(
                facilityId: $facility->id->toString(),
                facilityName: $facility->name,
                workspaceLoaded: false,
                year: $isoWeek->year,
                weekNumber: $isoWeek->week,
                weekRangeLabel: $this->formatWeekRangeLabel($isoWeek, $query->showWeekend),
                mode: $mode,
                source: $source,
                activeAreaName: $activeAreaName,
                detailLevel: $effectiveDetailLevel,
                hasSensitiveAccess: $hasSensitiveAccess,
                showWeekend: $query->showWeekend,
                publicationStatus: WeekPublicationStatus::Empty,
                publishedAtFormatted: null,
                weekdays: $this->buildWeekdays($isoWeek, $maxDay),
                facilityDayNotices: [],
                areaGroups: [],
                showAzvInSchedule: $facility->effectiveAzvEnabled,
                showRtInSchedule: $facility->effectiveRtEnabled,
                showBuInSchedule: $facility->effectiveBuEnabled,
            );
        }

        $rawWeekRecord = $this->findWeekRecord($snapshot->weeks, $isoWeek->week);
        if ($source === BuildWeeklySchedulePdfQuery::SOURCE_PUBLISHED) {
            $weekRecord = $rawWeekRecord?->publishedAsWeekRecord();
            if ($weekRecord === null) {
                throw new \InvalidArgumentException('Fuer diese Kalenderwoche liegt noch kein freigegebener Dienstplan vor.');
            }
            $publicationStatus = WeekPublicationStatus::Published;
        } else {
            $weekRecord = $rawWeekRecord;
            $publicationStatus = $this->diffEvaluator->evaluate($rawWeekRecord)->status;
        }

        $publishedAtFormatted = $rawWeekRecord?->publishedAt !== null
            ? $rawWeekRecord->publishedAt->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i')
            : null;

        $hasWeekendEntries = $weekRecord !== null && $weekRecord->hasWeekendEntries();
        $showWeekend = $hasWeekendEntries || $query->showWeekend;
        $maxDay = $showWeekend ? 7 : 5;
        $weekdays = $this->buildWeekdays($isoWeek, $maxDay);

        /** @var array<string, EmployeeWeekRecord> $rowsByStaffId */
        $rowsByStaffId = [];
        if ($weekRecord !== null) {
            foreach ($weekRecord->employeeRows as $row) {
                $rowsByStaffId[$row->staffId->toString()] = $row;
            }
        }

        /** @var array<string, list<StaffMemberRecord>> $staffByAreaId */
        $staffByAreaId = [];
        /** @var array<string, FacilityAreaSummary> $allowedAreasById */
        $allowedAreasById = [];
        foreach ($allowedAreas as $area) {
            $allowedAreasById[$area->id->toString()] = $area;
            $staffByAreaId[$area->id->toString()] = [];
        }
        /** @var list<StaffMemberRecord> $unassignedStaff */
        $unassignedStaff = [];

        foreach ($snapshot->staffMembers as $staff) {
            $staffRow = $rowsByStaffId[$staff->id->toString()] ?? null;
            if (!$staff->isActive && $staffRow === null) {
                continue;
            }

            if ($staff->areaId === null) {
                if (
                    $query->selectedAreaId === null
                    && $this->accessPolicy->canViewAreaInAreaSchedule($query->actor, $query->facilityId, null, $facility->carrierId)
                ) {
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

            $staffByAreaId[$areaIdString][] = $staff;
        }

        $effectiveCodeCatalog = $facility->effectiveScheduleCodeCatalog($snapshot->scheduleCodeTemplates);
        $activeAbsenceCatalog = AbsenceCodeCatalog::withScheduleCodeCatalog($effectiveCodeCatalog);
        $simpleFormatter = SimpleScheduleCellFormatter::withScheduleCodeCatalog($effectiveCodeCatalog);

        $allDays = $isoWeek->allDays();
        $absenceBadgesByStaffAndDate = $this->approvedAbsenceLookup?->findForWeek(
            facilityId: $facility->id,
            mondayIso: $allDays[0]->format('Y-m-d'),
            fridayIso: $allDays[4]->format('Y-m-d'),
        ) ?? [];

        /** @var array<string, WeeklyBalanceResult> $weeklyResultByStaffId */
        $weeklyResultByStaffId = [];
        if ($mode === BuildWeeklySchedulePdfQuery::MODE_NORMAL && $effectiveDetailLevel >= 2) {
            $period = $facility->annualSummaryCutoffDate->resolvePeriodForDate($isoWeek->thursday());
            $resolvedPeriod = $resolver->resolveForPeriod($facility, $allAreas, $period);
            if ($resolvedPeriod !== null) {
                $today = $this->clock?->today()->setTime(0, 0, 0);
                $projection = $this->projectionService->projectPeriod(
                    period: $period,
                    primarySnapshot: $resolvedPeriod['primarySnapshot'],
                    snapshotsByYear: $resolvedPeriod['snapshotsByYear'],
                    areasOverride: $allAreas,
                    useTrackedTime: false,
                    publishedOnly: $source === BuildWeeklySchedulePdfQuery::SOURCE_PUBLISHED,
                    scheduleCodeCatalog: $effectiveCodeCatalog,
                    timeTrackingEnabled: false,
                    today: $today,
                );
                foreach ($projection->allEmployees() as $empProjection) {
                    if (isset($empProjection->weeklyResults[$isoWeek->week])) {
                        $weeklyResultByStaffId[$empProjection->staff->id->toString()] = $empProjection->weeklyResults[$isoWeek->week];
                    }
                }
            }
        }

        /** @var list<WeeklySchedulePdfAreaGroupView> $areaGroups */
        $areaGroups = [];

        foreach ($allowedAreas as $area) {
            $areaIdString = $area->id->toString();
            if ($query->selectedAreaId !== null && !$query->selectedAreaId->equals($area->id)) {
                continue;
            }

            $members = $staffByAreaId[$areaIdString] ?? [];
            if ($members === []) {
                continue;
            }

            $areaGroups[] = new WeeklySchedulePdfAreaGroupView(
                areaId: $areaIdString,
                areaName: $area->name,
                rows: $this->buildRows(
                    staffMembers: $members,
                    areaName: $area->name,
                    mode: $mode,
                    effectiveDetailLevel: $effectiveDetailLevel,
                    hasSensitiveAccess: $hasSensitiveAccess,
                    useShortNames: $query->useShortNames,
                    weekdays: $weekdays,
                    isoWeek: $isoWeek,
                    rowsByStaffId: $rowsByStaffId,
                    absenceBadgesByStaffAndDate: $absenceBadgesByStaffAndDate,
                    weeklyResultByStaffId: $weeklyResultByStaffId,
                    allAreaNamesById: $allAreaNamesById,
                    actor: $query->actor,
                    facilityId: $facility->id,
                    facilityCarrierId: $facility->carrierId,
                    activeAbsenceCatalog: $activeAbsenceCatalog,
                    simpleFormatter: $simpleFormatter,
                ),
            );
        }

        if ($unassignedStaff !== [] && $query->selectedAreaId === null) {
            $areaGroups[] = new WeeklySchedulePdfAreaGroupView(
                areaId: null,
                areaName: self::UNASSIGNED_AREA_LABEL,
                rows: $this->buildRows(
                    staffMembers: $unassignedStaff,
                    areaName: self::UNASSIGNED_AREA_LABEL,
                    mode: $mode,
                    effectiveDetailLevel: $effectiveDetailLevel,
                    hasSensitiveAccess: $hasSensitiveAccess,
                    useShortNames: $query->useShortNames,
                    weekdays: $weekdays,
                    isoWeek: $isoWeek,
                    rowsByStaffId: $rowsByStaffId,
                    absenceBadgesByStaffAndDate: $absenceBadgesByStaffAndDate,
                    weeklyResultByStaffId: $weeklyResultByStaffId,
                    allAreaNamesById: $allAreaNamesById,
                    actor: $query->actor,
                    facilityId: $facility->id,
                    facilityCarrierId: $facility->carrierId,
                    activeAbsenceCatalog: $activeAbsenceCatalog,
                    simpleFormatter: $simpleFormatter,
                ),
            );
        }

        $facilityNotices = $mode === BuildWeeklySchedulePdfQuery::MODE_SIMPLE
            ? []
            : ($weekRecord->facilityDayNotices ?? []);

        return new WeeklySchedulePdfView(
            facilityId: $facility->id->toString(),
            facilityName: $facility->name,
            workspaceLoaded: true,
            year: $isoWeek->year,
            weekNumber: $isoWeek->week,
            weekRangeLabel: $this->formatWeekRangeLabel($isoWeek, $showWeekend),
            mode: $mode,
            source: $source,
            activeAreaName: $activeAreaName,
            detailLevel: $effectiveDetailLevel,
            hasSensitiveAccess: $hasSensitiveAccess,
            showWeekend: $showWeekend,
            publicationStatus: $publicationStatus,
            publishedAtFormatted: $publishedAtFormatted,
            weekdays: $weekdays,
            facilityDayNotices: $facilityNotices,
            areaGroups: $areaGroups,
            showAzvInSchedule: $facility->effectiveAzvEnabled,
            showRtInSchedule: $facility->effectiveRtEnabled,
            showBuInSchedule: $facility->effectiveBuEnabled,
        );
    }

    /**
     * @param list<StaffMemberRecord>                                                                              $staffMembers
     * @param list<array{dayOfWeek: int, shortLabel: string, dateLabel: string, isoDate: string, isWeekend: bool}> $weekdays
     * @param array<string, EmployeeWeekRecord>                                                                    $rowsByStaffId
     * @param array<string, array<string, ApprovedAbsenceBadge>>                                                   $absenceBadgesByStaffAndDate
     * @param array<string, WeeklyBalanceResult>                                                                   $weeklyResultByStaffId
     * @param array<string, string>                                                                                $allAreaNamesById
     *
     * @return list<WeeklySchedulePdfRowView>
     */
    private function buildRows(
        array $staffMembers,
        string $areaName,
        string $mode,
        int $effectiveDetailLevel,
        bool $hasSensitiveAccess,
        bool $useShortNames,
        array $weekdays,
        IsoWeek $isoWeek,
        array $rowsByStaffId,
        array $absenceBadgesByStaffAndDate,
        array $weeklyResultByStaffId,
        array $allAreaNamesById,
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        ?CarrierId $facilityCarrierId,
        AbsenceCodeCatalog $activeAbsenceCatalog,
        SimpleScheduleCellFormatter $simpleFormatter,
    ): array {
        /** @var list<WeeklySchedulePdfRowView> $rows */
        $rows = [];

        foreach ($staffMembers as $staff) {
            $staffIdString = $staff->id->toString();
            $weekRow = $rowsByStaffId[$staffIdString] ?? null;
            $maskSensitive = $this->accessPolicy->shouldMaskSensitiveNote($actor, $facilityId, $staff, $facilityCarrierId);
            $canViewPrivateNote = $actor->hasEffectivePermission(Permission::ScheduleViewSensitive)
                || $this->accessPolicy->isOwnStaff($actor, $staff->id);

            $visibleName = ($mode === BuildWeeklySchedulePdfQuery::MODE_SIMPLE && $useShortNames && $staff->shortName !== null && trim($staff->shortName) !== '')
                ? trim($staff->shortName)
                : $staff->displayName;

            $weekResult = $mode === BuildWeeklySchedulePdfQuery::MODE_NORMAL
                ? ($weeklyResultByStaffId[$staffIdString] ?? null)
                : null;

            /** @var array<int, WeeklySchedulePdfCellView> $cells */
            $cells = [];
            $weeklyBreakMinutes = 0;

            foreach ($weekdays as $dayMeta) {
                $dayOfWeek = $dayMeta['dayOfWeek'];
                $isoDate = $dayMeta['isoDate'];
                $dateObj = $isoWeek->weekday($dayOfWeek);
                $dayRecord = $weekRow?->days[$dayOfWeek] ?? null;
                $inactiveReason = $this->employmentResolver->inactiveReasonOnDate($staff, $dateObj, $maskSensitive);
                $isInactiveDay = $inactiveReason !== null;
                $absenceBadge = $absenceBadgesByStaffAndDate[$staffIdString][$isoDate] ?? null;

                if ($mode === BuildWeeklySchedulePdfQuery::MODE_SIMPLE) {
                    $simpleCell = $simpleFormatter->formatFromRecord(
                        entry: $dayRecord,
                        isInactiveDay: $isInactiveDay,
                        hasActiveAbsenceBadge: $absenceBadge !== null,
                    );

                    $cells[$dayOfWeek] = new WeeklySchedulePdfCellView(
                        dayOfWeek: $dayOfWeek,
                        plannedLines: $simpleCell->shiftLines,
                        simpleCell: $simpleCell,
                    );
                    continue;
                }

                // Normal mode
                $plannedLines = [];
                $actualLines = [];
                if ($dayRecord !== null) {
                    foreach ($dayRecord->allPlannedBlocks() as $block) {
                        $formatted = $simpleFormatter->formatBlockRecord($block);
                        if ($formatted !== null) {
                            $plannedLines[] = $formatted;
                        }
                    }
                    foreach ($dayRecord->allActualBlocks() as $block) {
                        $formatted = $simpleFormatter->formatBlockRecord($block);
                        if ($formatted !== null) {
                            $actualLines[] = $formatted;
                        }
                    }
                }

                $displayNote = $this->resolveNormalDisplayNote($dayRecord, $maskSensitive, $activeAbsenceCatalog);
                $badgeLabel = null;
                if ($absenceBadge !== null) {
                    $badgeLabel = ($maskSensitive && $absenceBadge->category === 'sick')
                        ? ReportingAccessPolicy::MASKED_ABSENCE_LABEL
                        : $absenceBadge->label;
                }

                $eventLabels = $this->formatDayEvents(
                    events: $dayRecord->dayEvents ?? [],
                    allAreaNamesById: $allAreaNamesById,
                    canViewPrivateNote: $canViewPrivateNote,
                );

                $dayResult = $weekResult?->dailyResults[$dayOfWeek - 1] ?? null;
                $dayBreakMinutes = ($effectiveDetailLevel >= 2 && $dayResult !== null && $dayResult->breakTime->isPositive())
                    ? $dayResult->breakTime->toInt()
                    : null;
                if ($dayBreakMinutes !== null) {
                    $weeklyBreakMinutes += $dayBreakMinutes;
                }

                $dayNetFormatted = ($effectiveDetailLevel >= 3 && $dayResult !== null && $dayResult->netTime->isPositive())
                    ? $dayResult->netTime->format()
                    : null;

                $cells[$dayOfWeek] = new WeeklySchedulePdfCellView(
                    dayOfWeek: $dayOfWeek,
                    plannedLines: $plannedLines,
                    actualLines: $actualLines,
                    displayNote: $displayNote,
                    absenceBadgeLabel: $badgeLabel,
                    eventLabels: $eventLabels,
                    breakMinutes: $dayBreakMinutes,
                    netFormatted: $dayNetFormatted,
                    isInactiveDay: $isInactiveDay,
                    inactiveLabel: $inactiveReason,
                    isFlextimeDay: $dayRecord !== null && $dayRecord->isFlextimeDay,
                );
            }

            if ($mode === BuildWeeklySchedulePdfQuery::MODE_SIMPLE) {
                $rows[] = new WeeklySchedulePdfRowView(
                    staffId: $staffIdString,
                    displayName: $visibleName,
                    areaName: $areaName,
                    days: $cells,
                );
                continue;
            }

            $showSensitiveMetrics = $hasSensitiveAccess;
            $rows[] = new WeeklySchedulePdfRowView(
                staffId: $staffIdString,
                displayName: $visibleName,
                areaName: $areaName,
                days: $cells,
                weeklyBreakMinutes: $effectiveDetailLevel >= 2 ? $weeklyBreakMinutes : null,
                weeklyActualFormatted: ($effectiveDetailLevel >= 3 && $weekResult !== null) ? $weekResult->weeklyActual->format() : null,
                weeklyTargetFormatted: ($effectiveDetailLevel >= 3 && $weekResult !== null) ? $weekResult->weeklyTarget->format() : null,
                weeklyDeltaFormatted: ($effectiveDetailLevel >= 3 && $weekResult !== null) ? $weekResult->weeklyDelta->formatSigned() : null,
                overtimeBalanceFormatted: ($showSensitiveMetrics && $effectiveDetailLevel >= 4 && $weekResult !== null) ? $weekResult->newOvertimeBalance->formatSigned() : null,
                remainingLeaveDays: ($showSensitiveMetrics && $effectiveDetailLevel >= 5 && $weekResult !== null) ? $weekResult->accounts->vacationDays : null,
                remainingAzvDays: ($showSensitiveMetrics && $effectiveDetailLevel >= 5 && $weekResult !== null) ? $weekResult->accounts->azvDays : null,
                remainingRegenerationDays: ($showSensitiveMetrics && $effectiveDetailLevel >= 5 && $weekResult !== null) ? $weekResult->accounts->regenerationDays : null,
                counterBu: ($showSensitiveMetrics && $effectiveDetailLevel >= 6 && $weekResult !== null) ? $weekResult->annualCounters->bildungsurlaub : null,
                counterK: ($showSensitiveMetrics && $effectiveDetailLevel >= 6 && $weekResult !== null) ? $weekResult->annualCounters->krank : null,
                counterKk: ($showSensitiveMetrics && $effectiveDetailLevel >= 6 && $weekResult !== null) ? $weekResult->annualCounters->kindkrank : null,
                counterKa: ($showSensitiveMetrics && $effectiveDetailLevel >= 6 && $weekResult !== null) ? $weekResult->annualCounters->krankMitAttest : null,
                counterKo: ($showSensitiveMetrics && $effectiveDetailLevel >= 6 && $weekResult !== null) ? $weekResult->annualCounters->karenztag : null,
            );
        }

        return $rows;
    }

    private function resolveNormalDisplayNote(
        ?DayEntryRecord $dayRecord,
        bool $maskSensitive,
        AbsenceCodeCatalog $catalog,
    ): ?string {
        if ($dayRecord === null || $dayRecord->dayNote === null) {
            return null;
        }

        if (!$maskSensitive) {
            return $dayRecord->dayNote;
        }

        $tokens = $catalog->splitTokens($dayRecord->dayNote);
        if ($tokens === []) {
            return null;
        }

        $maskedTokens = [];
        foreach ($tokens as $token) {
            if ($catalog->isSensitiveAbsenceNote($token)) {
                $maskedTokens[] = ReportingAccessPolicy::MASKED_ABSENCE_LABEL;
            } else {
                $maskedTokens[] = $token;
            }
        }

        return implode(' | ', array_unique($maskedTokens));
    }

    /**
     * @param list<DayEventRecord>  $events
     * @param array<string, string> $allAreaNamesById
     *
     * @return list<string>
     */
    private function formatDayEvents(
        array $events,
        array $allAreaNamesById,
        bool $canViewPrivateNote,
    ): array {
        $labels = [];
        foreach ($events as $event) {
            $title = $event->title !== '' ? $event->title : $event->code;
            $timeRange = $event->timeRangeFormatted();
            $targetName = $event->targetAreaId !== null
                ? ($allAreaNamesById[$event->targetAreaId->toString()] ?? null)
                : null;

            $parts = [$title];
            if ($targetName !== null) {
                $parts[] = '-> '.$targetName;
            }
            if ($timeRange !== null) {
                $parts[] = $timeRange;
            }
            if ($canViewPrivateNote && $event->note !== null && trim($event->note) !== '') {
                $parts[] = '('.trim($event->note).')';
            }

            $labels[] = implode(' ', $parts);
        }

        return $labels;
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

    /**
     * @return list<array{dayOfWeek: int, shortLabel: string, dateLabel: string, isoDate: string, isWeekend: bool}>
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
                'isWeekend' => $d >= 6,
            ];
        }

        return $weekdays;
    }

    private function formatWeekRangeLabel(IsoWeek $isoWeek, bool $showWeekend): string
    {
        return sprintf(
            '%s - %s',
            $isoWeek->monday()->format('d.m.Y'),
            $showWeekend ? $isoWeek->sunday()->format('d.m.Y') : $isoWeek->friday()->format('d.m.Y'),
        );
    }
}
