<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application;

use App\Contracts\AbsenceRequests\ApprovedAbsenceBadge;
use App\Contracts\AbsenceRequests\ApprovedAbsenceLookupInterface;
use App\Contracts\Automation\StaffingCoverageEvaluatorInterface;
use App\Contracts\Automation\WeekCoverageReport;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\TimeTracking\TrackedDaySummary;
use App\Contracts\TimeTracking\TrackedWorkTimeProviderInterface;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DailyDistributionMode;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\DayEventTemplateRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\InactivePeriodRecord;
use App\Contracts\Workspace\InactivePeriodType;
use App\Contracts\Workspace\PlanningCellState;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ResolvedWeekContract;
use App\Contracts\Workspace\RollingRotationRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\ShiftTimeTemplateRecord;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentLookupInterface;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use App\ShiftPlanning\Application\SaveWeekSchedule\DayEventInputParser;
use App\ShiftPlanning\Application\SaveWeekSchedule\DayScheduleInput;
use App\ShiftPlanning\Application\SaveWeekSchedule\EmployeeWeekInput;
use App\ShiftPlanning\Application\View\AnnualCountersView;
use App\ShiftPlanning\Application\View\DayEventView;
use App\ShiftPlanning\Application\View\DayScheduleView;
use App\ShiftPlanning\Application\View\EmployeeWeekView;
use App\ShiftPlanning\Application\View\ScheduleCodeBadgeView;
use App\ShiftPlanning\Application\View\ShiftBlockView;
use App\ShiftPlanning\Application\View\ValidationErrorView;
use App\ShiftPlanning\Application\View\WeekScheduleView;
use App\ShiftPlanning\Domain\AbsenceCategory;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\AnnualCounters;
use App\ShiftPlanning\Domain\AnnualCounterType;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\CoverageSlotDefinitionResolver;
use App\ShiftPlanning\Domain\CrossWeekRestPeriodChecker;
use App\ShiftPlanning\Domain\DailyShiftDraft;
use App\ShiftPlanning\Domain\DailyShiftEntry;
use App\ShiftPlanning\Domain\EmployeeWeekDraft;
use App\ShiftPlanning\Domain\FairnessCounterCalculator;
use App\ShiftPlanning\Domain\LiveWarningFormatter;
use App\ShiftPlanning\Domain\RollingAccounts;
use App\ShiftPlanning\Domain\RollingAccountType;
use App\ShiftPlanning\Domain\ShiftBlockInput;
use App\ShiftPlanning\Domain\ShiftValidationError;
use App\ShiftPlanning\Domain\ShiftValidator;
use App\ShiftPlanning\Domain\WeekDraftDiffEvaluator;
use App\ShiftPlanning\Domain\WeekDraftDiffResult;
use App\ShiftPlanning\Domain\WeeklyBalanceCalculator;
use App\ShiftPlanning\Domain\WeeklyBalanceResult;
use App\ShiftPlanning\Domain\WeeklyCalculationInput;
use App\ShiftPlanning\Domain\WeekPublicationStatus;

/**
 * @phpstan-import-type KeywordColorGroup from FacilitySummary
 * @phpstan-import-type CoverageSlotMap from CoverageSlotDefinitionResolver
 * @phpstan-import-type CoverageRuleConfig from CoverageSlotDefinitionResolver
 * @phpstan-import-type SchedulingProfileMeta from CoverageSlotDefinitionResolver
 */
final readonly class WeekScheduleCalculatorService
{
    /** @var array<int, string> */
    private const array WEEKDAY_LABELS = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
        6 => 'Sa',
        7 => 'So',
    ];

    public function __construct(
        private WeeklyBalanceCalculator $balanceCalculator = new WeeklyBalanceCalculator(),
        private ShiftValidator $shiftValidator = new ShiftValidator(),
        private AbsenceCodeCatalog $absenceCatalog = new AbsenceCodeCatalog(),
        private ScheduleViewPolicy $policy = new ScheduleViewPolicy(),
        private ?StaffingCoverageEvaluatorInterface $coverageEvaluator = null,
        private ?ApprovedAbsenceLookupInterface $approvedAbsenceLookup = null,
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
        private DayEventInputParser $dayEventParser = new DayEventInputParser(),
        private WeekDraftDiffEvaluator $diffEvaluator = new WeekDraftDiffEvaluator(),
        private ?StaffSecondmentLookupInterface $secondmentLookup = null,
        private ?FacilityDirectoryInterface $facilityDirectory = null,
        private ?PlanningWorkspaceRepositoryInterface $workspaceRepository = null,
        private CrossWeekRestPeriodChecker $crossWeekRestChecker = new CrossWeekRestPeriodChecker(),
        private CoverageSlotDefinitionResolver $coverageSlotResolver = new CoverageSlotDefinitionResolver(),
        private FairnessCounterCalculator $fairnessCalculator = new FairnessCounterCalculator(),
        private ?TrackedWorkTimeProviderInterface $trackedWorkTimeProvider = null,
    ) {
    }

    /**
     * @param list<FacilityAreaSummary> $areas
     * @param list<int>                 $availableYears
     */
    public function buildUnloadedView(
        FacilitySummary $facility,
        array $areas,
        IsoWeek $isoWeek,
        AuthenticatedActorInterface $actor,
        ?AreaId $selectedAreaId,
        ?int $requestedDetailLevel,
        array $availableYears = [],
        bool $requestedShowWeekend = false,
    ): WeekScheduleView {
        $detailLevel = $this->policy->resolveDetailLevel($actor, $requestedDetailLevel, $facility->defaultViewDetailLevel);
        $scheduleCodeCatalog = $facility->effectiveScheduleCodeCatalog();

        return $this->createWeekScheduleView(
            facility: $facility,
            areas: $areas,
            isoWeek: $isoWeek,
            actor: $actor,
            selectedAreaId: $selectedAreaId,
            detailLevel: $detailLevel,
            workspaceLoaded: false,
            isDirty: false,
            facilityDayNotices: [],
            rows: [],
            availableYears: $availableYears,
            hasWeekendEntries: false,
            requestedShowWeekend: $requestedShowWeekend,
            scheduleCodeCatalog: $scheduleCodeCatalog,
        );
    }

    /**
     * @param list<FacilityAreaSummary>        $areas
     * @param array<int, string>|null          $overrideFacilityDayNotices
     * @param array<string, EmployeeWeekInput> $overrideEmployeeInputs
     * @param array<int, WorkspaceSnapshot>    $snapshotsByYear
     * @param list<int>                        $availableYears
     */
    public function calculateWeekView(
        FacilitySummary $facility,
        array $areas,
        WorkspaceSnapshot $snapshot,
        IsoWeek $isoWeek,
        AuthenticatedActorInterface $actor,
        ?AreaId $selectedAreaId,
        ?int $requestedDetailLevel,
        bool $isDirty,
        ?array $overrideFacilityDayNotices = null,
        array $overrideEmployeeInputs = [],
        array $snapshotsByYear = [],
        array $availableYears = [],
        bool $requestedShowWeekend = false,
        bool $personalHomeOnly = false,
        ?\DateTimeImmutable $today = null,
        ?\DateTimeImmutable $now = null,
    ): WeekScheduleView {
        $detailLevel = $this->policy->resolveDetailLevel($actor, $requestedDetailLevel, $facility->defaultViewDetailLevel);
        $breakMode = $this->mapBreakMode($facility->breakCalculationSetting);
        $applyScheduleActualCorrections = !$facility->timeTrackingEnabled;
        $scheduleCodeCatalog = $facility->effectiveScheduleCodeCatalog($snapshot->scheduleCodeTemplates);
        $activeAbsenceCatalog = $scheduleCodeCatalog->hasAnyCustomDefinitions()
            ? AbsenceCodeCatalog::withScheduleCodeCatalog($scheduleCodeCatalog)
            : $this->absenceCatalog;
        $activeBalanceCalculator = $scheduleCodeCatalog->hasAnyCustomDefinitions()
            ? new WeeklyBalanceCalculator($activeAbsenceCatalog)
            : $this->balanceCalculator;

        /** @var array<string, string> $areaNamesById */
        $areaNamesById = [];
        foreach ($areas as $area) {
            $areaNamesById[$area->id->toString()] = $area->name;
        }

        $isEmployeeViewer = $personalHomeOnly || $actor->highestRole() === UserRole::Mitarbeiter;
        $includePlanningIntelligence = !$isEmployeeViewer && $this->policy->canEditAny($actor);
        $workspaceAutomationConfig = $snapshot->automationConfig ?? AutomationConfigRecord::empty();
        $coverageSlots = $includePlanningIntelligence
            ? $this->coverageSlotResolver->resolveSlotDefinitions($workspaceAutomationConfig, $selectedAreaId)
            : null;
        $coverageRules = $includePlanningIntelligence
            ? $this->coverageSlotResolver->resolveRuleDefinitions($workspaceAutomationConfig, $areaNamesById, $selectedAreaId)
            : null;
        $fairnessWindowLabel = $includePlanningIntelligence
            ? $this->fairnessCalculator->buildWindowLabel($isoWeek)
            : '';
        $historicalFairnessWeeks = $includePlanningIntelligence
            ? $this->fairnessCalculator->historicalWeeksBefore($isoWeek)
            : [];

        $effectiveSnapshotsByYear = $snapshotsByYear;
        $effectiveSnapshotsByYear[$snapshot->planningYear] = $snapshot;

        /** @var array<int, array<int, WeekScheduleRecord>> $weeksByYearAndNumber */
        $weeksByYearAndNumber = [];
        /** @var array<int, array<int, array<string, EmployeeWeekRecord>>> $rowsByYearWeekAndStaff */
        $rowsByYearWeekAndStaff = [];
        foreach ($effectiveSnapshotsByYear as $yearKey => $yearSnapshot) {
            foreach ($yearSnapshot->weeks as $weekRecord) {
                $visibleWeek = $isEmployeeViewer
                    ? $weekRecord->publishedAsWeekRecord()
                    : $weekRecord;
                if ($visibleWeek === null) {
                    continue;
                }

                $weeksByYearAndNumber[$yearKey][$visibleWeek->weekNumber] = $visibleWeek;
                foreach ($visibleWeek->employeeRows as $row) {
                    $rowsByYearWeekAndStaff[$yearKey][$visibleWeek->weekNumber][$row->staffId->toString()] = $row;
                }
            }
        }

        /** @var array<string, StaffMemberRecord> $periodAnchorStaffById */
        $periodAnchorStaffById = [];
        $activePeriod = $facility->annualSummaryCutoffDate->resolvePeriodForDate($isoWeek->thursday());
        $anchorSnapshot = $effectiveSnapshotsByYear[$activePeriod->endYear] ?? null;
        if ($anchorSnapshot !== null) {
            foreach ($anchorSnapshot->staffMembers as $anchorMember) {
                $periodAnchorStaffById[$anchorMember->id->toString()] = $anchorMember;
            }
        }

        $periodWeeksBeforeTarget = [];
        $periodWeeksIncludedKeys = [];
        foreach ($activePeriod->isoWeeks() as $periodWeek) {
            $periodWeeksIncludedKeys[sprintf('%04d-%02d', $periodWeek->year, $periodWeek->week)] = true;
            if ([$periodWeek->year, $periodWeek->week] < [$isoWeek->year, $isoWeek->week]) {
                $periodWeeksBeforeTarget[] = $periodWeek;
            }
        }

        $useTrackedTimeGlobally = $facility->timeTrackingEnabled
            && $facility->overtimeCalculationSource === OvertimeCalculationSource::TrackedTime;
        $shouldLoadTrackedTime = $facility->timeTrackingEnabled && $this->trackedWorkTimeProvider !== null;
        $timeTrackingEnabledFromIso = $facility->timeTrackingEnabledFrom?->format('Y-m-d');
        $todayIso = $today?->format('Y-m-d');

        /** @var array<string, array<string, TrackedDaySummary>> $trackedByStaffAndDate */
        $trackedByStaffAndDate = [];
        /** @var array<string, array<string, true>> $openPastPunchDatesByStaff */
        $openPastPunchDatesByStaff = [];
        if ($shouldLoadTrackedTime) {
            $trackedFrom = $activePeriod->startDate;
            if ($periodWeeksBeforeTarget !== []) {
                $firstWeekMonday = $periodWeeksBeforeTarget[0]->monday();
                if ($firstWeekMonday->format('Y-m-d') < $trackedFrom->format('Y-m-d')) {
                    $trackedFrom = $firstWeekMonday;
                }
            } elseif ($isoWeek->monday()->format('Y-m-d') < $trackedFrom->format('Y-m-d')) {
                $trackedFrom = $isoWeek->monday();
            }
            $trackedTo = $isoWeek->sunday();

            $trackedByStaffAndDate = $this->trackedWorkTimeProvider->findConfirmedOrActiveInDateRange(
                $facility->id,
                $trackedFrom,
                $trackedTo,
            );

            if ($today !== null) {
                foreach ($this->trackedWorkTimeProvider->findOpenBeforeDateForFacility($facility->id, $today, $now) as $openStaffId => $openDates) {
                    foreach (array_keys($openDates) as $openDateIso) {
                        $openPastPunchDatesByStaff[$openStaffId][$openDateIso] = true;
                    }
                }
            }
        }

        // Collect active overtime credits within the active AnnualSummaryPeriod (deduplicated by ID)
        $periodStartIso = $activePeriod->startIso();
        $periodEndIso = $activePeriod->endIso();
        $targetWeekEndIso = $isoWeek->sunday()->format('Y-m-d');
        /** @var array<string, true> $seenCreditIds */
        $seenCreditIds = [];
        /** @var array<string, array<string, int>> $creditMinutesByStaffAndIsoWeek */
        $creditMinutesByStaffAndIsoWeek = [];
        /** @var array<string, int> $boundaryOpeningCreditMinutesByStaff */
        $boundaryOpeningCreditMinutesByStaff = [];
        foreach ($effectiveSnapshotsByYear as $yearSnapshot) {
            foreach ($yearSnapshot->overtimeCredits as $credit) {
                if (isset($seenCreditIds[$credit->id]) || !$credit->isActive()) {
                    continue;
                }
                $seenCreditIds[$credit->id] = true;

                if ($credit->creditDate < $periodStartIso || $credit->creditDate > $periodEndIso) {
                    continue;
                }

                $creditWeekKey = sprintf('%04d-%02d', $credit->isoYear(), $credit->isoWeek());
                if (isset($periodWeeksIncludedKeys[$creditWeekKey])) {
                    $creditMinutesByStaffAndIsoWeek[$credit->staffId][$creditWeekKey] = ($creditMinutesByStaffAndIsoWeek[$credit->staffId][$creditWeekKey] ?? 0) + $credit->minutes;
                } elseif ($credit->creditDate <= $targetWeekEndIso) {
                    $boundaryOpeningCreditMinutesByStaff[$credit->staffId] = ($boundaryOpeningCreditMinutesByStaff[$credit->staffId] ?? 0) + $credit->minutes;
                }
            }
        }

        $knownEmployeeNames = array_map(
            static fn (StaffMemberRecord $member): string => $member->displayName,
            $snapshot->staffMembers,
        );

        $targetWeekNumber = $isoWeek->week;
        $persistedTargetWeek = $weeksByYearAndNumber[$isoWeek->year][$targetWeekNumber] ?? null;
        $isWeekPublishedForViewer = !$isEmployeeViewer || $persistedTargetWeek !== null;

        $targetNotices = $isEmployeeViewer
            ? ($persistedTargetWeek->facilityDayNotices ?? [])
            : ($overrideFacilityDayNotices ?? ($persistedTargetWeek->facilityDayNotices ?? []));
        $allDays = $isoWeek->allDays();
        $weekFromIso = $allDays[0]->format('Y-m-d');
        $weekToIso = $allDays[6]->format('Y-m-d');
        $absenceBadgesByStaffAndDate = $this->approvedAbsenceLookup?->findForWeek(facilityId: $facility->id, mondayIso: $weekFromIso, fridayIso: $allDays[4]->format('Y-m-d')) ?? [];
        $previousIsoWeek = $isoWeek->previous();

        /** @var array<string, list<StaffSecondmentRecord>> $outgoingSecondmentsByStaff */
        $outgoingSecondmentsByStaff = [];
        /** @var array<string, string> $relatedFacilityNames */
        $relatedFacilityNames = [];
        if ($this->secondmentLookup !== null) {
            foreach ($this->secondmentLookup->findActiveForSourceFacilityInRange($facility->id, $weekFromIso, $weekToIso) as $sec) {
                $outgoingSecondmentsByStaff[$sec->staffId][] = $sec;
                if (!isset($relatedFacilityNames[$sec->targetFacilityId])) {
                    $targetFac = $this->facilityDirectory?->findSummaryById(FacilityId::fromString($sec->targetFacilityId));
                    $relatedFacilityNames[$sec->targetFacilityId] = $targetFac->name ?? 'Andere Einrichtung';
                }
            }
        }

        $effectiveDraftWeekForPlanner = !$isEmployeeViewer
            ? $this->buildEffectiveWeekRecord(
                snapshot: $snapshot,
                targetWeekNumber: $targetWeekNumber,
                targetNotices: $targetNotices,
                persistedWeekRows: $rowsByYearWeekAndStaff[$isoWeek->year][$targetWeekNumber] ?? [],
                overrideEmployeeInputs: $overrideEmployeeInputs,
                areaNamesById: $areaNamesById,
                actor: $actor,
            )
            : null;

        $diffResult = !$isEmployeeViewer
            ? $this->diffEvaluator->evaluate(
                draftWeek: $effectiveDraftWeekForPlanner,
                publishedSnapshotOverride: $persistedTargetWeek?->publishedSnapshot,
                usePublishedOverride: true,
            )
            : new WeekDraftDiffResult(
                $isWeekPublishedForViewer ? WeekPublicationStatus::Published : WeekPublicationStatus::Empty,
            );

        $publishedAtFormatted = $persistedTargetWeek?->publishedAt !== null
            ? $persistedTargetWeek->publishedAt->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i')
            : null;

        $hasWeekendEntries = trim($targetNotices[6] ?? '') !== '' || trim($targetNotices[7] ?? '') !== '';
        if (!$hasWeekendEntries) {
            foreach ($rowsByYearWeekAndStaff[$isoWeek->year][$targetWeekNumber] ?? [] as $existingRowForCheck) {
                if (isset($existingRowForCheck->days[6]) || isset($existingRowForCheck->days[7])) {
                    $hasWeekendEntries = true;
                    break;
                }
            }
        }

        /** @var list<EmployeeWeekView> $rows */
        $rows = [];
        foreach ($snapshot->staffMembers as $staff) {
            if ($isEmployeeViewer && !$isWeekPublishedForViewer) {
                break;
            }
            if (!$staff->isScheduledInRoster) {
                continue;
            }
            $staffIdString = $staff->id->toString();
            $targetPersistedRow = $rowsByYearWeekAndStaff[$isoWeek->year][$targetWeekNumber][$staffIdString] ?? null;
            $targetOverrideInput = $isEmployeeViewer ? null : ($overrideEmployeeInputs[$staffIdString] ?? null);

            if ($personalHomeOnly && !$this->policy->isOwnStaffRow($actor, $staff)) {
                continue;
            }

            if ($isEmployeeViewer && !$facility->employeesCanViewTeamSchedule && !$this->policy->isOwnStaffRow($actor, $staff)) {
                continue;
            }

            if (!$staff->isActive && $targetPersistedRow === null && $targetOverrideInput === null) {
                continue;
            }

            $isOutsideEmploymentInterval = ($staff->entryDate !== null && $weekToIso < $staff->entryDate)
                || ($staff->exitDate !== null && $weekFromIso > $staff->exitDate);
            if ($isOutsideEmploymentInterval && $targetPersistedRow === null && $targetOverrideInput === null) {
                continue;
            }

            if ($selectedAreaId !== null && ($staff->areaId === null || !$staff->areaId->equals($selectedAreaId))) {
                continue;
            }

            $openingStaff = $periodAnchorStaffById[$staffIdString] ?? $staff;
            $overtimeBalance = Minutes::fromInt(
                $openingStaff->overtimeCarryoverMinutes + ($boundaryOpeningCreditMinutesByStaff[$staffIdString] ?? 0),
            );
            $accounts = new RollingAccounts(
                vacationDays: round($openingStaff->annualLeaveDays + $openingStaff->additionalLeaveDays + $openingStaff->carryoverLeaveDays, 2),
                azvDays: $openingStaff->azvDays,
                regenerationDays: $openingStaff->regenerationDays,
            );
            $counters = new AnnualCounters();

            // Chronological rolling calculation from period start up to target week - 1
            $staffTrackedDays = $trackedByStaffAndDate[$staffIdString] ?? [];
            $staffOpenPastPunchDates = $openPastPunchDatesByStaff[$staffIdString] ?? [];
            foreach ($periodWeeksBeforeTarget as $weekIso) {
                $resolvedPastWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($staff, $weekIso->monday());
                $weekNotices = $weeksByYearAndNumber[$weekIso->year][$weekIso->week]->facilityDayNotices ?? [];
                $weekRow = $rowsByYearWeekAndStaff[$weekIso->year][$weekIso->week][$staffIdString] ?? null;
                $pastWeekKey = sprintf('%04d-%02d', $weekIso->year, $weekIso->week);

                $weekResult = $activeBalanceCalculator->calculate(new WeeklyCalculationInput(
                    baseWorkdays: $weekRow->weeklyWorkDaysOverride ?? $resolvedPastWeek->baseWeeklyWorkDays,
                    contractWeeklyHours: $resolvedPastWeek->averageWeeklyHours,
                    days: $this->buildPersistedDailyEntries(
                        staff: $staff,
                        resolvedWeek: $resolvedPastWeek,
                        isoWeek: $weekIso,
                        weekRow: $weekRow,
                        facilityDayNotices: $weekNotices,
                        applyScheduleActualCorrections: $applyScheduleActualCorrections,
                        activeAbsenceCatalog: $activeAbsenceCatalog,
                        trackedDaysByDate: $staffTrackedDays,
                        openPastPunchDates: $staffOpenPastPunchDates,
                        useTrackedTimeGlobally: $useTrackedTimeGlobally,
                        timeTrackingEnabled: $facility->timeTrackingEnabled,
                        timeTrackingEnabledFromIso: $timeTrackingEnabledFromIso,
                        todayIso: $todayIso,
                    ),
                    isYouth: $resolvedPastWeek->anyMinorInWeek,
                    breakMode: $breakMode,
                    previousOvertimeBalance: $overtimeBalance,
                    previousAccounts: $accounts,
                    previousCounters: $counters,
                    overtimeCreditMinutes: $creditMinutesByStaffAndIsoWeek[$staffIdString][$pastWeekKey] ?? 0,
                ));

                $overtimeBalance = $weekResult->newOvertimeBalance;
                $accounts = $weekResult->accounts;
                $counters = $weekResult->annualCounters;
            }

            $resolvedTargetWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($staff, $isoWeek->monday());

            $automationConfig = $snapshot->automationConfig ?? AutomationConfigRecord::empty();
            /** @var array<string, DayEventTemplateRecord> $templatesById */
            $templatesById = [];
            foreach ($automationConfig->effectiveDayEventTemplates() as $template) {
                $templatesById[$template->id] = $template;
            }
            /** @var array<string, true> $validAreaIdSet */
            $validAreaIdSet = [];
            foreach ($areaNamesById as $areaKey => $_areaLabel) {
                $validAreaIdSet[$areaKey] = true;
            }

            // Target week: either live preview override or persisted record
            if ($targetOverrideInput !== null) {
                $isOwnRowForParse = $this->policy->isOwnStaffRow($actor, $staff);
                $targetData = $this->buildOverrideWeekData(
                    staff: $staff,
                    resolvedWeek: $resolvedTargetWeek,
                    input: $targetOverrideInput,
                    persistedRow: $targetPersistedRow,
                    facilityDayNotices: $targetNotices,
                    canEditOvertimeCorrections: $this->policy->canEditOvertimeCorrections($actor),
                    canViewPrivateNote: $this->policy->canViewEventPrivateNote($actor, $isOwnRowForParse),
                    actorDisplayName: $actor->getDisplayName(),
                    templatesById: $templatesById,
                    validAreaIdSet: $validAreaIdSet,
                    applyScheduleActualCorrections: $applyScheduleActualCorrections,
                );
                $weeklyWorkDaysOverride = $targetOverrideInput->weeklyWorkDaysOverride;
                $extraRowVisible = $targetOverrideInput->extraRowVisible;
            } else {
                $targetData = $this->buildPersistedWeekData(
                    staff: $staff,
                    resolvedWeek: $resolvedTargetWeek,
                    isoWeek: $isoWeek,
                    weekRow: $targetPersistedRow,
                    facilityDayNotices: $targetNotices,
                    applyScheduleActualCorrections: $applyScheduleActualCorrections,
                    activeAbsenceCatalog: $activeAbsenceCatalog,
                    trackedDaysByDate: $staffTrackedDays,
                    openPastPunchDates: $staffOpenPastPunchDates,
                    useTrackedTimeGlobally: $useTrackedTimeGlobally,
                    timeTrackingEnabled: $facility->timeTrackingEnabled,
                    timeTrackingEnabledFromIso: $timeTrackingEnabledFromIso,
                    todayIso: $todayIso,
                );
                $weeklyWorkDaysOverride = $targetPersistedRow?->weeklyWorkDaysOverride;
                $extraRowVisible = $targetPersistedRow->extraRowVisible ?? false;
            }

            $targetWeekKey = sprintf('%04d-%02d', $isoWeek->year, $isoWeek->week);
            $targetResult = $activeBalanceCalculator->calculate(new WeeklyCalculationInput(
                baseWorkdays: $weeklyWorkDaysOverride ?? $resolvedTargetWeek->baseWeeklyWorkDays,
                contractWeeklyHours: $resolvedTargetWeek->averageWeeklyHours,
                days: $targetData['entries'],
                isYouth: $resolvedTargetWeek->anyMinorInWeek,
                breakMode: $breakMode,
                previousOvertimeBalance: $overtimeBalance,
                previousAccounts: $accounts,
                previousCounters: $counters,
                overtimeCreditMinutes: $creditMinutesByStaffAndIsoWeek[$staffIdString][$targetWeekKey] ?? 0,
            ));

            $previousWeekRowForStaff = $rowsByYearWeekAndStaff[$previousIsoWeek->year][$previousIsoWeek->week][$staffIdString] ?? null;
            [$prevWeekLastDayEndMinutes, $prevWeekLastDayOfWeek] = $this->crossWeekRestChecker->extractPreviousWeekLastShiftEndMinutes(
                $previousWeekRowForStaff,
                $applyScheduleActualCorrections,
            );

            $validationResult = $this->shiftValidator->validate(
                draft: new EmployeeWeekDraft($staff->displayName, $targetData['drafts']),
                knownEmployeeNames: $knownEmployeeNames,
                isYouth: $resolvedTargetWeek->anyMinorInWeek,
                previousWeekLastDayOfWeek: $prevWeekLastDayOfWeek,
                previousWeekLastDayEndMinutes: $prevWeekLastDayEndMinutes,
                weekStartDate: $isoWeek->monday(),
                dailyIsMinor: $resolvedTargetWeek->dailyIsMinor,
                breakMode: $breakMode,
            );

            $fairnessBaseEarly = 0;
            $fairnessBaseLate = 0;
            $schedulingProfileMeta = null;
            /** @var array<int, array{block1: ShiftBlockView, block2: ?ShiftBlockView, additionalBlocks: list<ShiftBlockView>}> $previousWeekGhostShifts */
            $previousWeekGhostShifts = [];
            if ($coverageSlots !== null) {
                $historicalRows = array_map(
                    static fn (IsoWeek $histWeek): ?EmployeeWeekRecord => $rowsByYearWeekAndStaff[$histWeek->year][$histWeek->week][$staffIdString] ?? null,
                    $historicalFairnessWeeks,
                );
                $fairnessCounts = $this->fairnessCalculator->countHistoricalBase(
                    historicalWeekRows: $historicalRows,
                    earlyStartMinutes: $coverageSlots['early']['startMinutes'],
                    earlyEndMinutes: $coverageSlots['early']['endMinutes'],
                    lateStartMinutes: $coverageSlots['late']['startMinutes'],
                    lateEndMinutes: $coverageSlots['late']['endMinutes'],
                    absenceCatalog: $activeAbsenceCatalog,
                    applyScheduleActualCorrections: $applyScheduleActualCorrections,
                );
                $fairnessBaseEarly = $fairnessCounts['early'];
                $fairnessBaseLate = $fairnessCounts['late'];
                $schedulingProfileMeta = $this->coverageSlotResolver->resolveEmployeeProfileMeta($workspaceAutomationConfig, $staff);

                for ($dayIdx = 1; $dayIdx <= 7; ++$dayIdx) {
                    $ghost = $this->fairnessCalculator->extractPreviousWeekGhostShift(
                        $previousWeekRowForStaff?->days[$dayIdx] ?? null,
                        $activeAbsenceCatalog,
                    );
                    if ($ghost !== null) {
                        $previousWeekGhostShifts[$dayIdx] = [
                            'block1' => new ShiftBlockView($ghost['block1']['start'], $ghost['block1']['end']),
                            'block2' => $ghost['block2'] !== null
                                ? new ShiftBlockView($ghost['block2']['start'], $ghost['block2']['end'])
                                : null,
                            'additionalBlocks' => array_map(
                                static fn (array $pair): ShiftBlockView => new ShiftBlockView($pair['start'], $pair['end']),
                                $ghost['additionalBlocks'],
                            ),
                        ];
                    }
                }
            }

            if (
                !$hasWeekendEntries
                && (
                    $targetData['entries'][5]->hasAnyEntry($activeAbsenceCatalog)
                    || $targetData['entries'][6]->hasAnyEntry($activeAbsenceCatalog)
                    || $targetData['dayStates'][6]['dayEvents'] !== []
                    || $targetData['dayStates'][7]['dayEvents'] !== []
                )
            ) {
                $hasWeekendEntries = true;
            }

            $rows[] = $this->buildEmployeeWeekView(
                staff: $staff,
                resolvedWeek: $resolvedTargetWeek,
                areaName: $staff->areaId !== null ? ($areaNamesById[$staff->areaId->toString()] ?? null) : null,
                areaNamesById: $areaNamesById,
                actor: $actor,
                facility: $facility,
                workdays: $allDays,
                weeklyWorkDaysOverride: $weeklyWorkDaysOverride,
                extraRowVisible: $extraRowVisible,
                dayStates: $targetData['dayStates'],
                balanceResult: $targetResult,
                validationErrors: $validationResult->errors,
                staffAbsenceBadgesByDate: $absenceBadgesByStaffAndDate[$staffIdString] ?? [],
                diffResult: !$isEmployeeViewer ? $diffResult : null,
                scheduleCodeCatalog: $scheduleCodeCatalog,
                activeAbsenceCatalog: $activeAbsenceCatalog,
                outgoingSecondments: $outgoingSecondmentsByStaff[$staffIdString] ?? [],
                relatedFacilityNames: $relatedFacilityNames,
                includePlanningIntelligence: $includePlanningIntelligence,
                fairnessBaseEarly: $fairnessBaseEarly,
                fairnessBaseLate: $fairnessBaseLate,
                prevWeekLastEndMinutes: $includePlanningIntelligence ? $prevWeekLastDayEndMinutes : null,
                prevWeekLastDayOfWeek: $includePlanningIntelligence ? $prevWeekLastDayOfWeek : null,
                schedulingProfileMeta: $schedulingProfileMeta,
                previousWeekGhostShifts: $previousWeekGhostShifts,
            );
        }

        /** @var list<StaffMemberRecord> $incomingProxyStaffMembers */
        $incomingProxyStaffMembers = [];

        if ($this->secondmentLookup !== null && (!$isEmployeeViewer || $isWeekPublishedForViewer)) {
            $regularStaffIdSet = [];
            foreach ($snapshot->staffMembers as $member) {
                $regularStaffIdSet[$member->id->toString()] = true;
            }

            /** @var array<string, list<StaffSecondmentRecord>> $incomingByStaff */
            $incomingByStaff = [];
            foreach ($this->secondmentLookup->findActiveForTargetFacilityInRange($facility->id, $weekFromIso, $weekToIso) as $sec) {
                if (isset($regularStaffIdSet[$sec->staffId])) {
                    continue;
                }
                $incomingByStaff[$sec->staffId][] = $sec;
                if (!isset($relatedFacilityNames[$sec->sourceFacilityId])) {
                    $sourceFac = $this->facilityDirectory?->findSummaryById(FacilityId::fromString($sec->sourceFacilityId));
                    $relatedFacilityNames[$sec->sourceFacilityId] = $sourceFac->name ?? 'Andere Einrichtung';
                }
            }

            if ($incomingByStaff !== []) {
                $automationConfig = $snapshot->automationConfig ?? AutomationConfigRecord::empty();
                /** @var array<string, DayEventTemplateRecord> $incomingTemplatesById */
                $incomingTemplatesById = [];
                foreach ($automationConfig->effectiveDayEventTemplates() as $template) {
                    $incomingTemplatesById[$template->id] = $template;
                }
                /** @var array<string, true> $incomingValidAreaIdSet */
                $incomingValidAreaIdSet = [];
                foreach ($areaNamesById as $areaKey => $_areaLabel) {
                    $incomingValidAreaIdSet[$areaKey] = true;
                }

                /** @var array<string, ?WorkspaceSnapshot> $sourceSnapshotsByFacilityId */
                $sourceSnapshotsByFacilityId = [];

                foreach ($incomingByStaff as $staffIdString => $secondmentList) {
                    $firstSec = $secondmentList[0];
                    $secondedAreaId = $firstSec->targetAreaId !== null ? AreaId::fromString($firstSec->targetAreaId) : null;

                    $proxyStaff = $this->resolveSecondedInStaffProxy(
                        secondment: $firstSec,
                        planningYear: $isoWeek->year,
                        targetAreaId: $secondedAreaId,
                        sourceSnapshotsByFacilityId: $sourceSnapshotsByFacilityId,
                    );
                    $incomingProxyStaffMembers[] = $this->maskIncomingProxyOutsideSecondments(
                        $proxyStaff,
                        $allDays,
                        $secondmentList,
                    );

                    if ($selectedAreaId !== null && ($secondedAreaId === null || !$secondedAreaId->equals($selectedAreaId))) {
                        continue;
                    }

                    if ($isEmployeeViewer && !$facility->employeesCanViewTeamSchedule && !$this->policy->isOwnStaffRow($actor, $proxyStaff)) {
                        continue;
                    }

                    $targetPersistedRow = $rowsByYearWeekAndStaff[$isoWeek->year][$targetWeekNumber][$staffIdString] ?? null;
                    $targetOverrideInput = $isEmployeeViewer ? null : ($overrideEmployeeInputs[$staffIdString] ?? null);

                    $resolvedSecondedWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($proxyStaff, $isoWeek->monday());
                    if ($targetOverrideInput !== null) {
                        $isOwnRowForParse = $this->policy->isOwnStaffRow($actor, $proxyStaff);
                        $targetData = $this->buildOverrideWeekData(
                            staff: $proxyStaff,
                            resolvedWeek: $resolvedSecondedWeek,
                            input: $targetOverrideInput,
                            persistedRow: $targetPersistedRow,
                            facilityDayNotices: $targetNotices,
                            canEditOvertimeCorrections: false,
                            canViewPrivateNote: $this->policy->canViewEventPrivateNote($actor, $isOwnRowForParse),
                            actorDisplayName: $actor->getDisplayName(),
                            templatesById: $incomingTemplatesById,
                            validAreaIdSet: $incomingValidAreaIdSet,
                            applyScheduleActualCorrections: $applyScheduleActualCorrections,
                        );
                    } else {
                        $targetData = $this->buildPersistedWeekData(
                            staff: $proxyStaff,
                            resolvedWeek: $resolvedSecondedWeek,
                            isoWeek: $isoWeek,
                            weekRow: $targetPersistedRow,
                            facilityDayNotices: $targetNotices,
                            applyScheduleActualCorrections: $applyScheduleActualCorrections,
                            activeAbsenceCatalog: $activeAbsenceCatalog,
                            trackedDaysByDate: $trackedByStaffAndDate[$staffIdString] ?? [],
                            openPastPunchDates: $openPastPunchDatesByStaff[$staffIdString] ?? [],
                            useTrackedTimeGlobally: $useTrackedTimeGlobally,
                            timeTrackingEnabled: $facility->timeTrackingEnabled,
                            timeTrackingEnabledFromIso: $timeTrackingEnabledFromIso,
                            todayIso: $todayIso,
                        );
                    }

                    $secondedBalance = $activeBalanceCalculator->calculate(new WeeklyCalculationInput(
                        baseWorkdays: $resolvedSecondedWeek->baseWeeklyWorkDays,
                        contractWeeklyHours: $resolvedSecondedWeek->averageWeeklyHours,
                        days: $targetData['entries'],
                        isYouth: $resolvedSecondedWeek->anyMinorInWeek,
                        breakMode: $breakMode,
                        previousOvertimeBalance: Minutes::zero(),
                        previousAccounts: new RollingAccounts(0.0, 0.0, 0.0),
                        previousCounters: new AnnualCounters(),
                    ));

                    $validationResult = $this->shiftValidator->validate(
                        draft: new EmployeeWeekDraft($proxyStaff->displayName, $targetData['drafts']),
                        knownEmployeeNames: $knownEmployeeNames,
                        isYouth: $resolvedSecondedWeek->anyMinorInWeek,
                        weekStartDate: $isoWeek->monday(),
                        dailyIsMinor: $resolvedSecondedWeek->dailyIsMinor,
                        breakMode: $breakMode,
                    );

                    if (
                        !$hasWeekendEntries
                        && (
                            $targetData['entries'][5]->hasAnyEntry($activeAbsenceCatalog)
                            || $targetData['entries'][6]->hasAnyEntry($activeAbsenceCatalog)
                            || $targetData['dayStates'][6]['dayEvents'] !== []
                            || $targetData['dayStates'][7]['dayEvents'] !== []
                        )
                    ) {
                        $hasWeekendEntries = true;
                    }

                    $rows[] = $this->buildSecondedInEmployeeWeekView(
                        staff: $proxyStaff,
                        secondments: $secondmentList,
                        sourceFacilityName: $relatedFacilityNames[$firstSec->sourceFacilityId] ?? 'Andere Einrichtung',
                        areaName: $secondedAreaId !== null ? ($areaNamesById[$secondedAreaId->toString()] ?? null) : null,
                        areaNamesById: $areaNamesById,
                        actor: $actor,
                        facility: $facility,
                        workdays: $allDays,
                        dayStates: $targetData['dayStates'],
                        balanceResult: $secondedBalance,
                        validationErrors: $validationResult->errors,
                        diffResult: !$isEmployeeViewer ? $diffResult : null,
                        scheduleCodeCatalog: $scheduleCodeCatalog,
                        activeAbsenceCatalog: $activeAbsenceCatalog,
                    );
                }
            }
        }

        $coverageStaffMembers = $this->buildCoverageStaffMembers(
            regularStaffMembers: $snapshot->staffMembers,
            outgoingSecondmentsByStaff: $outgoingSecondmentsByStaff,
            incomingProxyStaffMembers: $incomingProxyStaffMembers,
        );

        $coverageReport = $this->evaluateCoverageIfAllowed(
            snapshot: $snapshot,
            planningYear: $isoWeek->year,
            effectiveWeek: $effectiveDraftWeekForPlanner,
            areaNamesById: $areaNamesById,
            actor: $actor,
            staffMembersOverride: $coverageStaffMembers,
        );

        $activeEventTemplates = array_map(
            static fn (DayEventTemplateRecord $template): array => $template->toViewArray(),
            ($snapshot->automationConfig ?? AutomationConfigRecord::empty())->activeDayEventTemplates(),
        );

        $usedCodeBadges = $this->collectUsedCodeBadges($rows, $hasWeekendEntries || $requestedShowWeekend);
        $autoGeneratedCellCount = !$isEmployeeViewer ? $this->countAutoGeneratedCells($rows) : 0;
        $pinnedCellCount = !$isEmployeeViewer ? $this->countPinnedCells($rows) : 0;

        $defaultPlanningMode = $snapshot->automationConfig?->defaultPlanningMode->value ?? 'rules';
        $activeRollingRotationCount = count(array_filter(
            $snapshot->automationConfig->rollingRotations ?? [],
            static fn (RollingRotationRecord $track): bool => $track->isActive,
        ));
        $serverRevision = $includePlanningIntelligence
            ? $this->computeServerRevision($isoWeek, $persistedTargetWeek, $publishedAtFormatted)
            : '';

        return $this->createWeekScheduleView(
            facility: $facility,
            areas: $areas,
            isoWeek: $isoWeek,
            actor: $actor,
            selectedAreaId: $selectedAreaId,
            detailLevel: $detailLevel,
            workspaceLoaded: true,
            isDirty: $isDirty,
            facilityDayNotices: $targetNotices,
            rows: $rows,
            coverageReport: $coverageReport,
            dayEventTemplates: $activeEventTemplates,
            availableYears: $availableYears,
            hasWeekendEntries: $hasWeekendEntries,
            requestedShowWeekend: $requestedShowWeekend,
            publicationStatus: $diffResult->status,
            publishedAtFormatted: $publishedAtFormatted,
            changedNoticeDays: !$isEmployeeViewer ? array_keys($diffResult->changedNoticeDays) : [],
            unpublishedCellCount: !$isEmployeeViewer ? $diffResult->changedCellCount() : 0,
            isWeekPublishedForViewer: $isWeekPublishedForViewer,
            scheduleCodeCatalog: $scheduleCodeCatalog,
            activeAbsenceCatalog: $activeAbsenceCatalog,
            usedCodeBadges: $usedCodeBadges,
            autoGeneratedCellCount: $autoGeneratedCellCount,
            pinnedCellCount: $pinnedCellCount,
            coverageSlots: $coverageSlots,
            coverageRules: $coverageRules,
            serverRevision: $serverRevision,
            fairnessWindowLabel: $fairnessWindowLabel,
            defaultPlanningMode: $defaultPlanningMode,
            activeRollingRotationCount: $activeRollingRotationCount,
            personalHomeOnly: $personalHomeOnly,
        );
    }

    /**
     * @param list<FacilityAreaSummary>   $areas
     * @param array<int, string>          $facilityDayNotices
     * @param list<EmployeeWeekView>      $rows
     * @param list<array<string, mixed>>  $dayEventTemplates
     * @param list<int>                   $availableYears
     * @param list<int>                   $changedNoticeDays
     * @param list<ScheduleCodeBadgeView> $usedCodeBadges
     * @param ?CoverageSlotMap            $coverageSlots
     * @param ?list<CoverageRuleConfig>   $coverageRules
     */
    private function createWeekScheduleView(
        FacilitySummary $facility,
        array $areas,
        IsoWeek $isoWeek,
        AuthenticatedActorInterface $actor,
        ?AreaId $selectedAreaId,
        int $detailLevel,
        bool $workspaceLoaded,
        bool $isDirty,
        array $facilityDayNotices,
        array $rows,
        ?WeekCoverageReport $coverageReport = null,
        array $dayEventTemplates = [],
        array $availableYears = [],
        bool $hasWeekendEntries = false,
        bool $requestedShowWeekend = false,
        WeekPublicationStatus $publicationStatus = WeekPublicationStatus::Empty,
        ?string $publishedAtFormatted = null,
        array $changedNoticeDays = [],
        int $unpublishedCellCount = 0,
        bool $isWeekPublishedForViewer = true,
        ?ScheduleCodeCatalog $scheduleCodeCatalog = null,
        ?AbsenceCodeCatalog $activeAbsenceCatalog = null,
        array $usedCodeBadges = [],
        int $autoGeneratedCellCount = 0,
        int $pinnedCellCount = 0,
        ?array $coverageSlots = null,
        ?array $coverageRules = null,
        string $serverRevision = '',
        string $fairnessWindowLabel = '',
        string $defaultPlanningMode = 'rules',
        int $activeRollingRotationCount = 0,
        bool $personalHomeOnly = false,
    ): WeekScheduleView {
        $resolvedCodeCatalog = $scheduleCodeCatalog ?? $facility->effectiveScheduleCodeCatalog();
        $resolvedAbsenceCatalog = $activeAbsenceCatalog ?? $this->absenceCatalog;
        $previous = $isoWeek->previous();
        $next = $isoWeek->next();
        $allDays = $isoWeek->allDays();
        $showWeekend = $hasWeekendEntries || $requestedShowWeekend;

        $weekdays = [];
        foreach ($allDays as $index => $date) {
            $dayNumber = $index + 1;
            $weekdays[] = [
                'dayOfWeek' => $dayNumber,
                'shortLabel' => self::WEEKDAY_LABELS[$dayNumber],
                'dateLabel' => $date->format('d.m.'),
                'dateIso' => $date->format('Y-m-d'),
                'isWeekend' => $dayNumber >= 6,
            ];
        }

        $monday = $isoWeek->monday();
        $endOfDisplayedWeek = $showWeekend ? $isoWeek->sunday() : $isoWeek->friday();
        $endShortLabel = $showWeekend ? 'So' : 'Fr';
        $weekRangeLabel = sprintf(
            'Mo %s - %s %s',
            $monday->format('d.m.'),
            $endShortLabel,
            $endOfDisplayedWeek->format('d.m.Y'),
        );

        $normalizedNotices = [];
        for ($day = 1; $day <= 7; ++$day) {
            $normalizedNotices[$day] = trim($facilityDayNotices[$day] ?? '');
        }

        $areaList = array_map(
            static fn (FacilityAreaSummary $area): array => [
                'id' => $area->id->toString(),
                'name' => $area->name,
            ],
            $areas,
        );

        $activePeriod = $facility->annualSummaryCutoffDate->resolvePeriodForDate($isoWeek->thursday());
        $resolvedAvailableYears = $availableYears !== []
            ? $availableYears
            : array_values(array_filter(
                range($isoWeek->year - 2, $isoWeek->year + 2),
                static fn (int $y): bool => $y >= WorkspaceSnapshot::MIN_PLANNING_YEAR && $y <= WorkspaceSnapshot::MAX_PLANNING_YEAR,
            ));

        $canEditAny = !$personalHomeOnly && $this->policy->canEditAny($actor);
        $disabledBuiltInSuggestions = ScheduleCodeCatalog::disabledBuiltInSuggestionTokens(
            azvEnabled: $facility->effectiveAzvEnabled,
            rtEnabled: $facility->effectiveRtEnabled,
            buEnabled: $facility->effectiveBuEnabled,
        );

        $hasAnyAzvInRows = false;
        $hasAnyRtInRows = false;
        $hasAnyBuInRows = false;
        foreach ($rows as $row) {
            if ($row->remainingAzvDays !== null && abs($row->remainingAzvDays) > 0.0001) {
                $hasAnyAzvInRows = true;
            }
            if ($row->remainingRegenerationDays !== null && abs($row->remainingRegenerationDays) > 0.0001) {
                $hasAnyRtInRows = true;
            }
            if ($row->annualCounters !== null && $row->annualCounters->bildungsurlaub > 0) {
                $hasAnyBuInRows = true;
            }
        }

        $weekdayShortLabels = [];
        foreach ($weekdays as $dayMeta) {
            $weekdayShortLabels[$dayMeta['dayOfWeek']] = $dayMeta['shortLabel'];
        }
        $employeeValidationWarnings = [];
        foreach ($rows as $row) {
            foreach ($row->validationErrors as $err) {
                $employeeValidationWarnings[] = [
                    'staffName' => $row->displayName,
                    'message' => $err->message,
                ];
            }
        }
        $liveWarnings = (new LiveWarningFormatter())->format(
            coverageReport: $coverageReport,
            employeeValidationWarnings: $employeeValidationWarnings,
            weekdayShortLabels: $weekdayShortLabels,
        );

        return new WeekScheduleView(
            facilityId: $facility->id->toString(),
            facilityName: $facility->name,
            planningYear: $facility->planningYear,
            year: $isoWeek->year,
            weekNumber: $isoWeek->week,
            weeksInYear: IsoWeek::weeksInYear($isoWeek->year),
            previousYear: $previous->year,
            previousWeek: $previous->week,
            nextYear: $next->year,
            nextWeek: $next->week,
            weekRangeLabel: $weekRangeLabel,
            weekdays: $weekdays,
            workspaceLoaded: $workspaceLoaded,
            isDirty: $isDirty,
            detailLevel: $detailLevel,
            maxDetailLevel: $this->policy->maxDetailLevelForActor($actor),
            availableDetailLevels: $this->policy->availableDetailLevels($actor),
            selectedAreaId: $selectedAreaId?->toString(),
            areas: $areaList,
            keywordColorGroups: $facility->keywordColorGroups,
            suggestedNotes: $canEditAny ? $resolvedAbsenceCatalog->suggestedNotes($disabledBuiltInSuggestions) : [],
            facilityDayNotices: $normalizedNotices,
            canEditAny: $canEditAny,
            canEditFacilityNotices: !$personalHomeOnly && $this->policy->canEditFacilityNotices($actor),
            canEditOvertimeCorrections: !$personalHomeOnly && $this->policy->canEditOvertimeCorrections($actor),
            hasSensitiveAccess: !$personalHomeOnly && $this->policy->canViewSensitive($actor),
            rows: $rows,
            coverageReport: $coverageReport,
            dayEventTemplates: $dayEventTemplates,
            availableYears: $resolvedAvailableYears,
            activePeriodLabel: $activePeriod->displayLabel,
            cutoffDateLabel: $facility->annualSummaryCutoffDate->formatGerman(),
            hasWeekendEntries: $hasWeekendEntries,
            showWeekend: $showWeekend,
            schedulePublishEmailScope: $facility->effectiveSchedulePublishEmailScope,
            publicationStatus: $publicationStatus,
            publishedAtFormatted: $publishedAtFormatted,
            changedNoticeDays: $changedNoticeDays,
            unpublishedCellCount: $unpublishedCellCount,
            isWeekPublishedForViewer: $isWeekPublishedForViewer,
            usedCodeBadges: $usedCodeBadges,
            suggestedCodeOptions: $canEditAny ? $resolvedCodeCatalog->suggestedOptions($disabledBuiltInSuggestions) : [],
            codeStyleVersion: $resolvedCodeCatalog->stylesheetVersionHash(),
            autoGeneratedCellCount: $autoGeneratedCellCount,
            pinnedCellCount: $pinnedCellCount,
            breakCalculationMode: $facility->breakCalculationSetting->value,
            showAzvInSchedule: $facility->effectiveAzvEnabled || $hasAnyAzvInRows,
            showRtInSchedule: $facility->effectiveRtEnabled || $hasAnyRtInRows,
            showBuInSchedule: $facility->effectiveBuEnabled || $hasAnyBuInRows,
            facilityTimeTemplates: ($canEditAny && $workspaceLoaded)
                ? array_map(
                    static fn (ShiftTimeTemplateRecord $template): array => $template->toArray(),
                    $facility->shiftTimeTemplates,
                )
                : [],
            canEditFacilityTemplates: $canEditAny && $workspaceLoaded && $this->policy->canEditFacilityTimeTemplates($actor),
            coverageSlots: ($canEditAny && $workspaceLoaded) ? $coverageSlots : null,
            coverageRules: ($canEditAny && $workspaceLoaded) ? $coverageRules : null,
            serverRevision: ($canEditAny && $workspaceLoaded) ? $serverRevision : '',
            fairnessWindowLabel: ($canEditAny && $workspaceLoaded) ? $fairnessWindowLabel : '',
            defaultPlanningMode: $defaultPlanningMode,
            activeRollingRotationCount: $activeRollingRotationCount,
            liveWarnings: $liveWarnings,
        );
    }

    /**
     * @param array<int, string>                $targetNotices
     * @param array<string, EmployeeWeekRecord> $persistedWeekRows
     * @param array<string, EmployeeWeekInput>  $overrideEmployeeInputs
     * @param array<string, string>             $areaNamesById
     */
    private function buildEffectiveWeekRecord(
        WorkspaceSnapshot $snapshot,
        int $targetWeekNumber,
        array $targetNotices,
        array $persistedWeekRows,
        array $overrideEmployeeInputs,
        array $areaNamesById,
        AuthenticatedActorInterface $actor,
    ): WeekScheduleRecord {
        $automationConfig = $snapshot->automationConfig ?? AutomationConfigRecord::empty();
        /** @var array<string, DayEventTemplateRecord> $templatesById */
        $templatesById = [];
        foreach ($automationConfig->effectiveDayEventTemplates() as $template) {
            $templatesById[$template->id] = $template;
        }
        /** @var array<string, true> $validAreaIdSet */
        $validAreaIdSet = [];
        foreach ($areaNamesById as $areaKey => $_areaLabel) {
            $validAreaIdSet[$areaKey] = true;
        }

        $effectiveRowsByStaff = $persistedWeekRows;
        foreach ($overrideEmployeeInputs as $staffIdString => $overrideInput) {
            $persistedRow = $persistedWeekRows[$staffIdString] ?? null;
            $days = [];
            for ($day = 1; $day <= 7; ++$day) {
                $dayInput = $overrideInput->days[$day] ?? null;
                $persistedDay = $persistedRow?->days[$day] ?? null;
                if ($dayInput === null) {
                    continue;
                }

                $firstInput = $this->parseShiftBlockInput($dayInput->block1Start, $dayInput->block1End, $day, 1);
                $secondInput = $this->parseShiftBlockInput($dayInput->block2Start, $dayInput->block2End, $day, 2);

                $firstRange = $firstInput->toTimeRange();
                $secondRange = $secondInput->toTimeRange();

                $block1 = $firstRange !== null
                    ? new ShiftBlockRecord($firstRange->start->hour, $firstRange->start->minute, $firstRange->end->hour, $firstRange->end->minute)
                    : null;
                $block2 = $secondRange !== null
                    ? new ShiftBlockRecord($secondRange->start->hour, $secondRange->start->minute, $secondRange->end->hour, $secondRange->end->minute)
                    : null;

                /** @var list<ShiftBlockRecord> $additionalBlocks */
                $additionalBlocks = [];
                foreach ($dayInput->additionalBlocks as $extraIdx => $extraPair) {
                    $extraInput = $this->parseShiftBlockInput($extraPair['start'], $extraPair['end'], $day, $extraIdx + 3);
                    $extraRange = $extraInput->toTimeRange();
                    if ($extraRange !== null) {
                        $additionalBlocks[] = new ShiftBlockRecord(
                            $extraRange->start->hour,
                            $extraRange->start->minute,
                            $extraRange->end->hour,
                            $extraRange->end->minute,
                        );
                    }
                }

                $rawNote = $dayInput->dayNote;
                $dayNote = ($rawNote !== null && trim($rawNote) !== '') ? trim($rawNote) : null;

                if ($dayInput->dayEvents !== null) {
                    $previewCounter = 0;
                    $dayEvents = $this->dayEventParser->parseList(
                        inputs: $dayInput->dayEvents,
                        existingEvents: $persistedDay->dayEvents ?? [],
                        templatesById: $templatesById,
                        validAreaIdSet: $validAreaIdSet,
                        employeeName: $staffIdString,
                        dayOfWeek: $day,
                        canViewPrivateNote: true,
                        actorDisplayName: $actor->getDisplayName(),
                        idFactory: static function () use (&$previewCounter): string {
                            ++$previewCounter;

                            return sprintf('preview-evt-%d', $previewCounter);
                        },
                    );
                } else {
                    $dayEvents = $persistedDay->dayEvents ?? [];
                }

                $isFlextimeDay = $dayInput->isFlextimeDay ?? ($persistedDay->isFlextimeDay ?? false);
                $flextimeLabel = $isFlextimeDay
                    ? trim($dayInput->flextimeLabel ?? ($persistedDay->flextimeLabel ?? ''))
                    : '';

                if ($block1 === null && $block2 === null && $additionalBlocks === [] && $dayNote === null && $dayEvents === [] && !$isFlextimeDay) {
                    continue;
                }

                $days[$day] = new DayEntryRecord(
                    dayOfWeek: $day,
                    block1: $block1,
                    block2: $block2,
                    dayNote: $dayNote,
                    dayEvents: $dayEvents,
                    additionalBlocks: $additionalBlocks,
                    isFlextimeDay: $isFlextimeDay,
                    flextimeLabel: $flextimeLabel,
                );
            }

            if ($days === [] && $overrideInput->weeklyWorkDaysOverride === null && !$overrideInput->extraRowVisible) {
                unset($effectiveRowsByStaff[$staffIdString]);
                continue;
            }

            $effectiveRowsByStaff[$staffIdString] = new EmployeeWeekRecord(
                staffId: $overrideInput->staffId,
                days: $days,
                weeklyWorkDaysOverride: $overrideInput->weeklyWorkDaysOverride,
                extraRowVisible: $overrideInput->extraRowVisible,
            );
        }

        return new WeekScheduleRecord(
            weekNumber: $targetWeekNumber,
            facilityDayNotices: $targetNotices,
            employeeRows: array_values($effectiveRowsByStaff),
        );
    }

    /**
     * @param array<string, string>        $areaNamesById
     * @param list<StaffMemberRecord>|null $staffMembersOverride
     */
    private function evaluateCoverageIfAllowed(
        WorkspaceSnapshot $snapshot,
        int $planningYear,
        ?WeekScheduleRecord $effectiveWeek,
        array $areaNamesById,
        AuthenticatedActorInterface $actor,
        ?array $staffMembersOverride = null,
    ): ?WeekCoverageReport {
        if ($this->coverageEvaluator === null || $effectiveWeek === null) {
            return null;
        }

        $canViewCoverage = $actor->hasEffectivePermission(Permission::ScheduleEdit)
            || $actor->hasEffectivePermission(Permission::ScheduleViewSensitive);
        if (!$canViewCoverage) {
            return null;
        }

        return $this->coverageEvaluator->evaluate(
            weekSchedule: $effectiveWeek,
            staffMembers: $staffMembersOverride ?? $snapshot->staffMembers,
            rules: $snapshot->automationConfig->staffingRules ?? [],
            areaNamesById: $areaNamesById,
            planningYear: $planningYear,
        );
    }

    /**
     * @param list<StaffMemberRecord>                    $regularStaffMembers
     * @param array<string, list<StaffSecondmentRecord>> $outgoingSecondmentsByStaff
     * @param list<StaffMemberRecord>                    $incomingProxyStaffMembers
     *
     * @return list<StaffMemberRecord>
     */
    private function buildCoverageStaffMembers(
        array $regularStaffMembers,
        array $outgoingSecondmentsByStaff,
        array $incomingProxyStaffMembers,
    ): array {
        if ($outgoingSecondmentsByStaff === [] && $incomingProxyStaffMembers === []) {
            return $regularStaffMembers;
        }

        $result = [];
        foreach ($regularStaffMembers as $member) {
            $secList = $outgoingSecondmentsByStaff[$member->id->toString()] ?? [];
            if ($secList === []) {
                $result[] = $member;
                continue;
            }

            $extraInactive = $member->inactivePeriods;
            foreach ($secList as $sec) {
                $extraInactive[] = new InactivePeriodRecord(
                    type: InactivePeriodType::Deaktiviert,
                    fromDate: $sec->startDate,
                    toDate: $sec->endDate,
                    note: 'Abordnung',
                );
            }
            $result[] = $member->withActiveAndInactivePeriods($member->isActive, $extraInactive);
        }

        foreach ($incomingProxyStaffMembers as $proxy) {
            $result[] = $proxy;
        }

        return $result;
    }

    /**
     * @param list<\DateTimeImmutable>    $allDays
     * @param list<StaffSecondmentRecord> $secondments
     */
    private function maskIncomingProxyOutsideSecondments(
        StaffMemberRecord $proxyStaff,
        array $allDays,
        array $secondments,
    ): StaffMemberRecord {
        $extraInactive = $proxyStaff->inactivePeriods;
        foreach ($allDays as $date) {
            $isoDate = $date->format('Y-m-d');
            $covered = false;
            foreach ($secondments as $sec) {
                if ($sec->coversDate($isoDate)) {
                    $covered = true;
                    break;
                }
            }
            if (!$covered) {
                $extraInactive[] = new InactivePeriodRecord(
                    type: InactivePeriodType::Deaktiviert,
                    fromDate: $isoDate,
                    toDate: $isoDate,
                    note: 'Ausserhalb Abordnung',
                );
            }
        }

        return $extraInactive === $proxyStaff->inactivePeriods
            ? $proxyStaff
            : $proxyStaff->withActiveAndInactivePeriods($proxyStaff->isActive, $extraInactive);
    }

    /**
     * @param array<int, string>               $facilityDayNotices
     * @param array<string, TrackedDaySummary> $trackedDaysByDate
     * @param array<string, true>              $openPastPunchDates
     *
     * @return list<DailyShiftEntry>
     */
    private function buildPersistedDailyEntries(
        StaffMemberRecord $staff,
        ResolvedWeekContract $resolvedWeek,
        IsoWeek $isoWeek,
        ?EmployeeWeekRecord $weekRow,
        array $facilityDayNotices,
        bool $applyScheduleActualCorrections,
        AbsenceCodeCatalog $activeAbsenceCatalog,
        array $trackedDaysByDate = [],
        array $openPastPunchDates = [],
        bool $useTrackedTimeGlobally = false,
        bool $timeTrackingEnabled = false,
        ?string $timeTrackingEnabledFromIso = null,
        ?string $todayIso = null,
    ): array {
        $entries = [];
        $hasWeeklyWorkDaysOverride = $weekRow?->weeklyWorkDaysOverride !== null;
        for ($day = 1; $day <= 7; ++$day) {
            $entries[] = $this->buildSinglePersistedDailyEntry(
                staff: $staff,
                resolvedWeek: $resolvedWeek,
                isoWeek: $isoWeek,
                day: $day,
                record: $weekRow?->days[$day] ?? null,
                facilityDayNotice: $facilityDayNotices[$day] ?? null,
                applyScheduleActualCorrections: $applyScheduleActualCorrections,
                activeAbsenceCatalog: $activeAbsenceCatalog,
                trackedDaysByDate: $trackedDaysByDate,
                openPastPunchDates: $openPastPunchDates,
                useTrackedTimeGlobally: $useTrackedTimeGlobally,
                timeTrackingEnabled: $timeTrackingEnabled,
                timeTrackingEnabledFromIso: $timeTrackingEnabledFromIso,
                todayIso: $todayIso,
                hasWeeklyWorkDaysOverride: $hasWeeklyWorkDaysOverride,
            );
        }

        return $entries;
    }

    /**
     * @param array<string, TrackedDaySummary> $trackedDaysByDate
     * @param array<string, true>              $openPastPunchDates
     */
    private function buildSinglePersistedDailyEntry(
        StaffMemberRecord $staff,
        ResolvedWeekContract $resolvedWeek,
        IsoWeek $isoWeek,
        int $day,
        ?DayEntryRecord $record,
        ?string $facilityDayNotice,
        bool $applyScheduleActualCorrections,
        AbsenceCodeCatalog $activeAbsenceCatalog,
        array $trackedDaysByDate,
        array $openPastPunchDates,
        bool $useTrackedTimeGlobally,
        bool $timeTrackingEnabled,
        ?string $timeTrackingEnabledFromIso,
        ?string $todayIso,
        bool $hasWeeklyWorkDaysOverride,
    ): DailyShiftEntry {
        $date = $isoWeek->weekday($day);
        $isoDate = $date->format('Y-m-d');
        $isActiveDay = $resolvedWeek->dailyActive[$day];
        $dayIsMinor = $resolvedWeek->dailyIsMinor[$day];
        $phaseWeeklyHours = $isActiveDay ? $resolvedWeek->dailyContracts[$day]->weeklyHours : 0.0;
        $phaseWeeklyWorkDays = ($isActiveDay && !$hasWeeklyWorkDaysOverride)
            ? $resolvedWeek->dailyContracts[$day]->weeklyWorkDays
            : null;
        $customDailyTarget = (
            $isActiveDay
            && $record?->weeklyHoursOverride === null
            && $resolvedWeek->dailyContracts[$day]->distributionMode === DailyDistributionMode::CustomFixed
        ) ? Minutes::fromInt($resolvedWeek->dailyTargetNetMinutes[$day]) : null;
        $isExternal = $isActiveDay && $this->employmentResolver->matchesExternalWorkDay($staff, $record?->dayNote);
        $externalDuration = ($isExternal && $staff->nonFacilityDayRule?->externalWorkHours !== null)
            ? Minutes::fromDecimalHours($staff->nonFacilityDayRule->externalWorkHours)
            : null;

        $isFlextimeDay = $this->employmentResolver->isFlextimeDayForEmployee($staff, $record, $date);
        $trackedDay = $trackedDaysByDate[$isoDate] ?? null;
        $isAfterTrackingStart = $timeTrackingEnabledFromIso === null || $isoDate >= $timeTrackingEnabledFromIso;
        $isTrackedTimeEffectiveForDate = $useTrackedTimeGlobally && $isAfterTrackingStart;
        $shouldUseTrackedForDay = $isTrackedTimeEffectiveForDate || ($timeTrackingEnabled && $isFlextimeDay && $isAfterTrackingStart);

        if ($isActiveDay && $shouldUseTrackedForDay && $trackedDay !== null && $this->shouldApplyTrackedDay($record, $facilityDayNotice, $activeAbsenceCatalog, $trackedDay)) {
            $allTrackedBlocks = $trackedDay->allEffectiveBlocks();
            $trackedBlock1 = $allTrackedBlocks[0];
            $trackedBlock2 = $allTrackedBlocks[1] ?? null;
            $trackedAdditionalBlocks = $trackedDay->additionalBlocks();

            return new DailyShiftEntry(
                firstBlock: $this->blockRecordToRange($trackedBlock1),
                secondBlock: $this->blockRecordToRange($trackedBlock2),
                note: $record?->dayNote,
                facilityDayInfo: $facilityDayNotice,
                manualBreakCorrection: Minutes::zero(),
                manualOvertimeCorrectionDecimalHours: $record->manualOvertimeCorrectionDecimal ?? 0.0,
                manualOvertimeCorrectionTime: Minutes::fromInt($record->manualOvertimeCorrectionMinutes ?? 0),
                overrideWeeklyTargetHours: $record?->weeklyHoursOverride,
                isYouthOverride: $dayIsMinor,
                isInactiveDay: false,
                isExternalWorkDay: $isExternal,
                externalWorkDayDuration: $externalDuration,
                phaseWeeklyHours: $phaseWeeklyHours,
                customDailyTarget: $customDailyTarget,
                additionalBlocks: $this->blockRecordsToRanges($trackedAdditionalBlocks),
                isTrackedWorkTime: true,
                trackedGrossMinutesOverride: $trackedDay->resolvedGrossMinutes(),
                trackedBreakMinutesOverride: $trackedDay->effectiveBreakMinutes,
                phaseWeeklyWorkDays: $phaseWeeklyWorkDays,
            );
        }

        $isWorkLikeUnstamped = $shouldUseTrackedForDay
            && $record !== null
            && !$activeAbsenceCatalog->isTrueFullDayAbsence($record->dayNote)
            && !$activeAbsenceCatalog->isFacilityFreeDay($facilityDayNotice)
            && (
                $activeAbsenceCatalog->classify($record->dayNote) === AbsenceCategory::FullPaid
                || $activeAbsenceCatalog->isWorkLikeInfoNote($record->dayNote)
                || $this->employmentResolver->matchesExternalWorkDay($staff, $record->dayNote)
            );

        $isPastDay = $todayIso !== null && $isoDate < $todayIso;
        $hasOpenPastPunch = isset($openPastPunchDates[$isoDate]);
        $dayCategory = $activeAbsenceCatalog->classify($record?->dayNote);
        $hasAbsenceOrExemptCode = $activeAbsenceCatalog->isFacilityFreeDay($facilityDayNotice)
            || $activeAbsenceCatalog->isTrueFullDayAbsence($record?->dayNote)
            || (
                $dayCategory !== null && (
                    $dayCategory === AbsenceCategory::FullPaid
                    || $dayCategory->isPartialPaid()
                    || $dayCategory === AbsenceCategory::NonWorkingDayTargetReduction
                    || $dayCategory === AbsenceCategory::UnpaidNoTargetReduction
                )
            )
            || $activeAbsenceCatalog->isWorkLikeInfoNote($record?->dayNote)
            || ($record !== null && $this->employmentResolver->matchesExternalWorkDay($staff, $record->dayNote));

        $hasPlannedBlocks = $record !== null
            && $day <= 5
            && (
                $record->block1 !== null
                || $record->block2 !== null
                || $record->additionalBlocks !== []
            );

        $isUnpunchedPastRegularShift = $isActiveDay
            && $isTrackedTimeEffectiveForDate
            && $isPastDay
            && $trackedDay === null
            && !$hasOpenPastPunch
            && !$hasAbsenceOrExemptCode
            && $hasPlannedBlocks;

        $isTimeOnlyProfile = !$staff->isScheduledInRoster;
        $hasExpectedContractWorkday = ($day <= 5 || $resolvedWeek->dailyTargetNetMinutes[$day] > 0)
            && $resolvedWeek->dailyTargetNetMinutes[$day] > 0;
        $isUnpunchedExpectedWorkday = $isActiveDay
            && $shouldUseTrackedForDay
            && $isPastDay
            && $trackedDay === null
            && !$hasOpenPastPunch
            && !$hasAbsenceOrExemptCode
            && !$hasPlannedBlocks
            && ($isTimeOnlyProfile || $isFlextimeDay)
            && $hasExpectedContractWorkday;

        $suppressPlannedBlocks = $isWorkLikeUnstamped || $isUnpunchedPastRegularShift;

        $actualFirst = (!$suppressPlannedBlocks && $applyScheduleActualCorrections) ? $this->blockRecordToRange($record?->actualBlock1) : null;
        $actualSecond = ($actualFirst !== null) ? $this->blockRecordToRange($record?->actualBlock2) : null;
        $additionalRanges = $suppressPlannedBlocks ? [] : $this->blockRecordsToRanges($record->additionalBlocks ?? []);
        $actualAdditionalRanges = ($actualFirst !== null)
            ? $this->blockRecordsToRanges($record->actualAdditionalBlocks ?? [])
            : [];
        $actualBreak = ($actualFirst !== null && $record?->actualBreakCorrectionMinutes !== null)
            ? Minutes::fromInt($record->actualBreakCorrectionMinutes)
            : null;

        return new DailyShiftEntry(
            firstBlock: $suppressPlannedBlocks ? null : $this->blockRecordToRange($record?->block1),
            secondBlock: $suppressPlannedBlocks ? null : $this->blockRecordToRange($record?->block2),
            note: $record?->dayNote,
            facilityDayInfo: $facilityDayNotice,
            manualBreakCorrection: Minutes::fromInt($record->manualBreakCorrectionMinutes ?? 0),
            manualOvertimeCorrectionDecimalHours: $record->manualOvertimeCorrectionDecimal ?? 0.0,
            manualOvertimeCorrectionTime: Minutes::fromInt($record->manualOvertimeCorrectionMinutes ?? 0),
            overrideWeeklyTargetHours: $record?->weeklyHoursOverride,
            actualFirstBlock: $actualFirst,
            actualSecondBlock: $actualSecond,
            actualBreakCorrection: $actualBreak,
            isYouthOverride: $dayIsMinor,
            isInactiveDay: !$isActiveDay,
            isExternalWorkDay: $isExternal,
            externalWorkDayDuration: $externalDuration,
            phaseWeeklyHours: $phaseWeeklyHours,
            customDailyTarget: $customDailyTarget,
            additionalBlocks: $additionalRanges,
            actualAdditionalBlocks: $actualAdditionalRanges,
            hasUnstampedScheduledShift: ($suppressPlannedBlocks && $hasPlannedBlocks) || $isUnpunchedExpectedWorkday,
            phaseWeeklyWorkDays: $phaseWeeklyWorkDays,
        );
    }

    private function shouldApplyTrackedDay(
        ?DayEntryRecord $scheduleRecord,
        ?string $facilityDayNotice,
        AbsenceCodeCatalog $catalog,
        TrackedDaySummary $trackedDay,
    ): bool {
        if ($catalog->isFacilityFreeDay($facilityDayNotice)) {
            return $trackedDay->continuesFromPreviousDay;
        }

        return !$catalog->isTrueFullDayAbsence($scheduleRecord?->dayNote);
    }

    /**
     * @param array<int, string>               $facilityDayNotices
     * @param array<string, TrackedDaySummary> $trackedDaysByDate
     * @param array<string, true>              $openPastPunchDates
     *
     * @return array{
     *     entries: list<DailyShiftEntry>,
     *     drafts: list<DailyShiftDraft>,
     *     dayStates: array<int, array{
     *         block1: ?ShiftBlockView,
     *         block2: ?ShiftBlockView,
     *         additionalBlocks: list<ShiftBlockView>,
     *         actualBlock1: ?ShiftBlockView,
     *         actualBlock2: ?ShiftBlockView,
     *         actualAdditionalBlocks: list<ShiftBlockView>,
     *         actualBreakCorrectionMinutes: ?int,
     *         actualCorrectionReason: ?string,
     *         actualRecordedByDisplayName: ?string,
     *         dayNote: ?string,
     *         timesheetRemarkOverride: ?string,
     *         manualBreakCorrectionMinutes: int,
     *         manualOvertimeCorrectionDecimal: float,
     *         manualOvertimeCorrectionMinutes: int,
     *         weeklyHoursOverride: ?float,
     *         isExternalWorkDay: bool,
     *         dayEvents: list<DayEventRecord>,
     *         autoGenerated: bool,
     *         planningStatus: string,
     *         isFlextimeDay: bool,
     *         flextimeLabel: string,
     *     }>,
     * }
     */
    private function buildPersistedWeekData(
        StaffMemberRecord $staff,
        ResolvedWeekContract $resolvedWeek,
        IsoWeek $isoWeek,
        ?EmployeeWeekRecord $weekRow,
        array $facilityDayNotices,
        bool $applyScheduleActualCorrections,
        AbsenceCodeCatalog $activeAbsenceCatalog,
        array $trackedDaysByDate = [],
        array $openPastPunchDates = [],
        bool $useTrackedTimeGlobally = false,
        bool $timeTrackingEnabled = false,
        ?string $timeTrackingEnabledFromIso = null,
        ?string $todayIso = null,
    ): array {
        $entries = [];
        $drafts = [];
        $dayStates = [];
        $hasWeeklyWorkDaysOverride = $weekRow?->weeklyWorkDaysOverride !== null;

        for ($day = 1; $day <= 7; ++$day) {
            $record = $weekRow?->days[$day] ?? null;
            $isActiveDay = $resolvedWeek->dailyActive[$day];
            $firstRange = $this->blockRecordToRange($record?->block1);
            $secondRange = $this->blockRecordToRange($record?->block2);
            $additionalRanges = $this->blockRecordsToRanges($record->additionalBlocks ?? []);
            $actualFirstRange = $this->blockRecordToRange($record?->actualBlock1);
            $actualSecondRange = $actualFirstRange !== null ? $this->blockRecordToRange($record?->actualBlock2) : null;
            $actualAdditionalRanges = $actualFirstRange !== null ? $this->blockRecordsToRanges($record->actualAdditionalBlocks ?? []) : [];

            $isExternal = $isActiveDay && $this->employmentResolver->matchesExternalWorkDay($staff, $record?->dayNote);

            $entries[] = $this->buildSinglePersistedDailyEntry(
                staff: $staff,
                resolvedWeek: $resolvedWeek,
                isoWeek: $isoWeek,
                day: $day,
                record: $record,
                facilityDayNotice: $facilityDayNotices[$day] ?? null,
                applyScheduleActualCorrections: $applyScheduleActualCorrections,
                activeAbsenceCatalog: $activeAbsenceCatalog,
                trackedDaysByDate: $trackedDaysByDate,
                openPastPunchDates: $openPastPunchDates,
                useTrackedTimeGlobally: $useTrackedTimeGlobally,
                timeTrackingEnabled: $timeTrackingEnabled,
                timeTrackingEnabledFromIso: $timeTrackingEnabledFromIso,
                todayIso: $todayIso,
                hasWeeklyWorkDaysOverride: $hasWeeklyWorkDaysOverride,
            );

            $drafts[] = new DailyShiftDraft(
                firstBlock: $firstRange !== null ? ShiftBlockInput::fromTimeRange($firstRange) : null,
                secondBlock: $secondRange !== null ? ShiftBlockInput::fromTimeRange($secondRange) : null,
                note: $record?->dayNote,
                additionalBlocks: array_map(
                    ShiftBlockInput::fromTimeRange(...),
                    $additionalRanges,
                ),
                actualFirstBlock: $actualFirstRange !== null ? ShiftBlockInput::fromTimeRange($actualFirstRange) : null,
                actualSecondBlock: $actualSecondRange !== null ? ShiftBlockInput::fromTimeRange($actualSecondRange) : null,
                actualAdditionalBlocks: array_map(
                    ShiftBlockInput::fromTimeRange(...),
                    $actualAdditionalRanges,
                ),
            );

            $dayStates[$day] = [
                'block1' => $firstRange !== null ? new ShiftBlockView($firstRange->start->format(), $firstRange->end->format()) : null,
                'block2' => $secondRange !== null ? new ShiftBlockView($secondRange->start->format(), $secondRange->end->format()) : null,
                'additionalBlocks' => array_map(
                    static fn (TimeRange $range): ShiftBlockView => new ShiftBlockView($range->start->format(), $range->end->format()),
                    $additionalRanges,
                ),
                'actualBlock1' => $actualFirstRange !== null ? new ShiftBlockView($actualFirstRange->start->format(), $actualFirstRange->end->format()) : null,
                'actualBlock2' => $actualSecondRange !== null ? new ShiftBlockView($actualSecondRange->start->format(), $actualSecondRange->end->format()) : null,
                'actualAdditionalBlocks' => array_map(
                    static fn (TimeRange $range): ShiftBlockView => new ShiftBlockView($range->start->format(), $range->end->format()),
                    $actualAdditionalRanges,
                ),
                'actualBreakCorrectionMinutes' => $actualFirstRange !== null ? $record?->actualBreakCorrectionMinutes : null,
                'actualCorrectionReason' => $actualFirstRange !== null ? $record?->actualCorrectionReason : null,
                'actualRecordedByDisplayName' => $actualFirstRange !== null ? $record?->actualRecordedByDisplayName : null,
                'dayNote' => $record?->dayNote,
                'timesheetRemarkOverride' => $record?->timesheetRemarkOverride,
                'manualBreakCorrectionMinutes' => $record->manualBreakCorrectionMinutes ?? 0,
                'manualOvertimeCorrectionDecimal' => $record->manualOvertimeCorrectionDecimal ?? 0.0,
                'manualOvertimeCorrectionMinutes' => $record->manualOvertimeCorrectionMinutes ?? 0,
                'weeklyHoursOverride' => $record?->weeklyHoursOverride,
                'isExternalWorkDay' => $isExternal,
                'dayEvents' => $record->dayEvents ?? [],
                'autoGenerated' => $record->autoGenerated ?? false,
                'planningStatus' => $record !== null ? $record->planningState->value : PlanningCellState::Auto->value,
                'isFlextimeDay' => $record->isFlextimeDay ?? false,
                'flextimeLabel' => $record->flextimeLabel ?? '',
            ];
        }

        return [
            'entries' => $entries,
            'drafts' => $drafts,
            'dayStates' => $dayStates,
        ];
    }

    /**
     * @param array<int, string>                    $facilityDayNotices
     * @param array<string, DayEventTemplateRecord> $templatesById
     * @param array<string, true>                   $validAreaIdSet
     *
     * @return array{
     *     entries: list<DailyShiftEntry>,
     *     drafts: list<DailyShiftDraft>,
     *     dayStates: array<int, array{
     *         block1: ?ShiftBlockView,
     *         block2: ?ShiftBlockView,
     *         additionalBlocks: list<ShiftBlockView>,
     *         actualBlock1: ?ShiftBlockView,
     *         actualBlock2: ?ShiftBlockView,
     *         actualAdditionalBlocks: list<ShiftBlockView>,
     *         actualBreakCorrectionMinutes: ?int,
     *         actualCorrectionReason: ?string,
     *         actualRecordedByDisplayName: ?string,
     *         dayNote: ?string,
     *         timesheetRemarkOverride: ?string,
     *         manualBreakCorrectionMinutes: int,
     *         manualOvertimeCorrectionDecimal: float,
     *         manualOvertimeCorrectionMinutes: int,
     *         weeklyHoursOverride: ?float,
     *         isExternalWorkDay: bool,
     *         dayEvents: list<DayEventRecord>,
     *         autoGenerated: bool,
     *         planningStatus: string,
     *         isFlextimeDay: bool,
     *         flextimeLabel: string,
     *     }>,
     * }
     */
    private function buildOverrideWeekData(
        StaffMemberRecord $staff,
        ResolvedWeekContract $resolvedWeek,
        EmployeeWeekInput $input,
        ?EmployeeWeekRecord $persistedRow,
        array $facilityDayNotices,
        bool $canEditOvertimeCorrections,
        bool $canViewPrivateNote,
        string $actorDisplayName,
        array $templatesById,
        array $validAreaIdSet,
        bool $applyScheduleActualCorrections = true,
    ): array {
        $entries = [];
        $drafts = [];
        $dayStates = [];

        for ($day = 1; $day <= 7; ++$day) {
            /** @var ?DayScheduleInput $dayInput */
            $dayInput = $input->days[$day] ?? null;
            /** @var ?DayEntryRecord $persistedDay */
            $persistedDay = $persistedRow?->days[$day] ?? null;
            $isActiveDay = $resolvedWeek->dailyActive[$day];

            $firstInput = $dayInput !== null
                ? $this->parseShiftBlockInput($dayInput->block1Start, $dayInput->block1End, $day, 1)
                : new ShiftBlockInput();

            $secondInput = $dayInput !== null
                ? $this->parseShiftBlockInput($dayInput->block2Start, $dayInput->block2End, $day, 2)
                : new ShiftBlockInput();

            /** @var list<ShiftBlockInput> $additionalInputs */
            $additionalInputs = [];
            /** @var list<TimeRange> $additionalRanges */
            $additionalRanges = [];
            /** @var list<ShiftBlockView> $additionalViews */
            $additionalViews = [];
            if ($dayInput !== null) {
                foreach ($dayInput->additionalBlocks as $extraIdx => $extraPair) {
                    $extraInput = $this->parseShiftBlockInput($extraPair['start'], $extraPair['end'], $day, $extraIdx + 3);
                    if ($extraInput->isEmpty()) {
                        continue;
                    }
                    $additionalInputs[] = $extraInput;
                    $extraRange = $extraInput->toTimeRange();
                    if ($extraRange !== null) {
                        $additionalRanges[] = $extraRange;
                    }
                    $additionalViews[] = new ShiftBlockView($extraInput->start?->format(), $extraInput->end?->format());
                }
            }

            $actualFirstInput = $dayInput !== null
                ? $this->parseShiftBlockInput($dayInput->actualBlock1Start, $dayInput->actualBlock1End, $day, 1)
                : new ShiftBlockInput();

            $actualSecondInput = $dayInput !== null
                ? $this->parseShiftBlockInput($dayInput->actualBlock2Start, $dayInput->actualBlock2End, $day, 2)
                : new ShiftBlockInput();

            $actualFirstRange = $actualFirstInput->toTimeRange();
            $actualSecondRange = $actualFirstRange !== null ? $actualSecondInput->toTimeRange() : null;

            /** @var list<ShiftBlockInput> $actualAdditionalInputs */
            $actualAdditionalInputs = [];
            /** @var list<TimeRange> $actualAdditionalRanges */
            $actualAdditionalRanges = [];
            /** @var list<ShiftBlockView> $actualAdditionalViews */
            $actualAdditionalViews = [];
            if ($dayInput !== null) {
                foreach ($dayInput->actualAdditionalBlocks as $extraIdx => $extraPair) {
                    $extraInput = $this->parseShiftBlockInput($extraPair['start'], $extraPair['end'], $day, $extraIdx + 3);
                    if ($extraInput->isEmpty()) {
                        continue;
                    }
                    $actualAdditionalInputs[] = $extraInput;
                    if ($actualFirstRange !== null) {
                        $extraRange = $extraInput->toTimeRange();
                        if ($extraRange !== null) {
                            $actualAdditionalRanges[] = $extraRange;
                        }
                        $actualAdditionalViews[] = new ShiftBlockView($extraInput->start?->format(), $extraInput->end?->format());
                    }
                }
            }
            $actualBreakMinutes = $actualFirstRange !== null ? $dayInput?->actualBreakCorrectionMinutes : null;
            $rawActualReason = $actualFirstRange !== null ? $dayInput?->actualCorrectionReason : null;
            $trimmedActualReason = $rawActualReason !== null ? trim($rawActualReason) : null;
            $normalizedActualReason = $trimmedActualReason === '' ? null : $trimmedActualReason;

            $rawNote = $dayInput?->dayNote;
            $trimmedNote = $rawNote !== null ? trim($rawNote) : null;
            $normalizedNote = $trimmedNote === '' ? null : $trimmedNote;

            if ($dayInput !== null && $dayInput->hasTimesheetRemarkOverride) {
                $trimmedRemarkOverride = $dayInput->timesheetRemarkOverride !== null ? trim($dayInput->timesheetRemarkOverride) : null;
                $normalizedRemarkOverride = $trimmedRemarkOverride === '' ? null : $trimmedRemarkOverride;
            } else {
                $normalizedRemarkOverride = $persistedDay?->timesheetRemarkOverride;
            }

            $manualBreak = $dayInput->manualBreakCorrectionMinutes ?? 0;
            $overtimeDecimal = $canEditOvertimeCorrections
                ? ($dayInput->manualOvertimeCorrectionDecimal ?? 0.0)
                : ($persistedDay->manualOvertimeCorrectionDecimal ?? 0.0);
            $overtimeMinutes = $canEditOvertimeCorrections
                ? ($dayInput->manualOvertimeCorrectionMinutes ?? 0)
                : ($persistedDay->manualOvertimeCorrectionMinutes ?? 0);
            $weeklyHoursOverride = $dayInput?->weeklyHoursOverride;

            $isExternal = $isActiveDay && $this->employmentResolver->matchesExternalWorkDay($staff, $normalizedNote);
            $externalDuration = ($isExternal && $staff->nonFacilityDayRule?->externalWorkHours !== null)
                ? Minutes::fromDecimalHours($staff->nonFacilityDayRule->externalWorkHours)
                : null;
            $customDailyTarget = (
                $isActiveDay
                && $weeklyHoursOverride === null
                && $resolvedWeek->dailyContracts[$day]->distributionMode === DailyDistributionMode::CustomFixed
            ) ? Minutes::fromInt($resolvedWeek->dailyTargetNetMinutes[$day]) : null;

            $entries[] = new DailyShiftEntry(
                firstBlock: $firstInput->toTimeRange(),
                secondBlock: $secondInput->toTimeRange(),
                note: $normalizedNote,
                facilityDayInfo: $facilityDayNotices[$day] ?? null,
                manualBreakCorrection: Minutes::fromInt($manualBreak),
                manualOvertimeCorrectionDecimalHours: $overtimeDecimal,
                manualOvertimeCorrectionTime: Minutes::fromInt($overtimeMinutes),
                overrideWeeklyTargetHours: $weeklyHoursOverride,
                actualFirstBlock: $applyScheduleActualCorrections ? $actualFirstRange : null,
                actualSecondBlock: $applyScheduleActualCorrections ? $actualSecondRange : null,
                actualBreakCorrection: ($applyScheduleActualCorrections && $actualBreakMinutes !== null) ? Minutes::fromInt($actualBreakMinutes) : null,
                isYouthOverride: $resolvedWeek->dailyIsMinor[$day],
                isInactiveDay: !$isActiveDay,
                isExternalWorkDay: $isExternal,
                externalWorkDayDuration: $externalDuration,
                phaseWeeklyHours: $isActiveDay ? $resolvedWeek->dailyContracts[$day]->weeklyHours : 0.0,
                customDailyTarget: $customDailyTarget,
                additionalBlocks: $additionalRanges,
                actualAdditionalBlocks: $applyScheduleActualCorrections ? $actualAdditionalRanges : [],
                phaseWeeklyWorkDays: ($isActiveDay && $input->weeklyWorkDaysOverride === null)
                    ? $resolvedWeek->dailyContracts[$day]->weeklyWorkDays
                    : null,
            );

            $drafts[] = new DailyShiftDraft(
                firstBlock: $firstInput->isEmpty() ? null : $firstInput,
                secondBlock: $secondInput->isEmpty() ? null : $secondInput,
                note: $normalizedNote,
                additionalBlocks: $additionalInputs,
                actualFirstBlock: $actualFirstInput->isEmpty() ? null : $actualFirstInput,
                actualSecondBlock: $actualSecondInput->isEmpty() ? null : $actualSecondInput,
                actualAdditionalBlocks: $actualAdditionalInputs,
            );

            if ($dayInput !== null && $dayInput->dayEvents !== null) {
                $previewCounter = 0;
                $dayEvents = $this->dayEventParser->parseList(
                    inputs: $dayInput->dayEvents,
                    existingEvents: $persistedDay->dayEvents ?? [],
                    templatesById: $templatesById,
                    validAreaIdSet: $validAreaIdSet,
                    employeeName: $staff->displayName,
                    dayOfWeek: $day,
                    canViewPrivateNote: $canViewPrivateNote,
                    actorDisplayName: $actorDisplayName,
                    idFactory: static function () use (&$previewCounter): string {
                        ++$previewCounter;

                        return sprintf('preview-evt-%d', $previewCounter);
                    },
                );
            } else {
                $dayEvents = $persistedDay->dayEvents ?? [];
            }

            $isFlextimeDay = $dayInput->isFlextimeDay ?? ($persistedDay->isFlextimeDay ?? false);
            $flextimeLabel = $isFlextimeDay
                ? trim($dayInput->flextimeLabel ?? ($persistedDay->flextimeLabel ?? ''))
                : '';

            $hasOverridePlannedContent = !$firstInput->isEmpty()
                || !$secondInput->isEmpty()
                || $additionalViews !== []
                || $isFlextimeDay
                || $normalizedNote !== null;
            $incomingStatus = $dayInput?->planningStatus !== null
                ? PlanningCellState::tryFrom($dayInput->planningStatus)
                : null;
            if (!$hasOverridePlannedContent) {
                $resolvedPlanningState = PlanningCellState::Auto;
            } elseif ($incomingStatus !== null) {
                $resolvedPlanningState = $incomingStatus;
            } elseif ($dayInput?->autoGenerated === true) {
                $resolvedPlanningState = PlanningCellState::Auto;
            } elseif ($dayInput?->autoGenerated === false) {
                $resolvedPlanningState = PlanningCellState::Manual;
            } elseif ($persistedDay !== null) {
                $resolvedPlanningState = $persistedDay->planningState;
            } else {
                $resolvedPlanningState = PlanningCellState::Manual;
            }

            $dayStates[$day] = [
                'block1' => $firstInput->isEmpty() ? null : new ShiftBlockView($firstInput->start?->format(), $firstInput->end?->format()),
                'block2' => $secondInput->isEmpty() ? null : new ShiftBlockView($secondInput->start?->format(), $secondInput->end?->format()),
                'additionalBlocks' => $additionalViews,
                'actualBlock1' => $actualFirstInput->isEmpty() ? null : new ShiftBlockView($actualFirstInput->start?->format(), $actualFirstInput->end?->format()),
                'actualBlock2' => $actualSecondInput->isEmpty() ? null : new ShiftBlockView($actualSecondInput->start?->format(), $actualSecondInput->end?->format()),
                'actualAdditionalBlocks' => $actualAdditionalViews,
                'actualBreakCorrectionMinutes' => $actualBreakMinutes,
                'actualCorrectionReason' => $normalizedActualReason,
                'actualRecordedByDisplayName' => $persistedDay?->actualRecordedByDisplayName,
                'dayNote' => $normalizedNote,
                'timesheetRemarkOverride' => $normalizedRemarkOverride,
                'manualBreakCorrectionMinutes' => $manualBreak,
                'manualOvertimeCorrectionDecimal' => $overtimeDecimal,
                'manualOvertimeCorrectionMinutes' => $overtimeMinutes,
                'weeklyHoursOverride' => $weeklyHoursOverride,
                'isExternalWorkDay' => $isExternal,
                'dayEvents' => $dayEvents,
                'autoGenerated' => $resolvedPlanningState === PlanningCellState::Auto && $hasOverridePlannedContent,
                'planningStatus' => $resolvedPlanningState->value,
                'isFlextimeDay' => $isFlextimeDay,
                'flextimeLabel' => $flextimeLabel,
            ];
        }

        return [
            'entries' => $entries,
            'drafts' => $drafts,
            'dayStates' => $dayStates,
        ];
    }

    /**
     * @param list<\DateTimeImmutable> $workdays
     * @param array<int, array{
     *     block1: ?ShiftBlockView,
     *     block2: ?ShiftBlockView,
     *     additionalBlocks: list<ShiftBlockView>,
     *     actualBlock1: ?ShiftBlockView,
     *     actualBlock2: ?ShiftBlockView,
     *     actualAdditionalBlocks: list<ShiftBlockView>,
     *     actualBreakCorrectionMinutes: ?int,
     *     actualCorrectionReason: ?string,
     *     actualRecordedByDisplayName: ?string,
     *     dayNote: ?string,
     *     timesheetRemarkOverride: ?string,
     *     manualBreakCorrectionMinutes: int,
     *     manualOvertimeCorrectionDecimal: float,
     *     manualOvertimeCorrectionMinutes: int,
     *     weeklyHoursOverride: ?float,
     *     isExternalWorkDay: bool,
     *     dayEvents: list<DayEventRecord>,
     *     autoGenerated: bool,
     *     planningStatus: string,
     *     isFlextimeDay: bool,
     *     flextimeLabel: string,
     * }> $dayStates
     * @param array<string, string>               $areaNamesById
     * @param list<ShiftValidationError>          $validationErrors
     * @param array<string, ApprovedAbsenceBadge> $staffAbsenceBadgesByDate
     * @param list<StaffSecondmentRecord>         $outgoingSecondments
     * @param array<string, string>               $relatedFacilityNames
     * @param ?SchedulingProfileMeta              $schedulingProfileMeta
     * @param array<int, array{
     *     block1: ShiftBlockView,
     *     block2: ?ShiftBlockView,
     *     additionalBlocks: list<ShiftBlockView>,
     * }> $previousWeekGhostShifts
     */
    private function buildEmployeeWeekView(
        StaffMemberRecord $staff,
        ResolvedWeekContract $resolvedWeek,
        ?string $areaName,
        array $areaNamesById,
        AuthenticatedActorInterface $actor,
        FacilitySummary $facility,
        array $workdays,
        ?int $weeklyWorkDaysOverride,
        bool $extraRowVisible,
        array $dayStates,
        WeeklyBalanceResult $balanceResult,
        array $validationErrors,
        array $staffAbsenceBadgesByDate = [],
        ?WeekDraftDiffResult $diffResult = null,
        ?ScheduleCodeCatalog $scheduleCodeCatalog = null,
        ?AbsenceCodeCatalog $activeAbsenceCatalog = null,
        array $outgoingSecondments = [],
        array $relatedFacilityNames = [],
        bool $includePlanningIntelligence = false,
        int $fairnessBaseEarly = 0,
        int $fairnessBaseLate = 0,
        ?int $prevWeekLastEndMinutes = null,
        ?int $prevWeekLastDayOfWeek = null,
        ?array $schedulingProfileMeta = null,
        array $previousWeekGhostShifts = [],
    ): EmployeeWeekView {
        $resolvedCodeCatalog = $scheduleCodeCatalog ?? $facility->effectiveScheduleCodeCatalog();
        $resolvedAbsenceCatalog = $activeAbsenceCatalog ?? $this->absenceCatalog;
        $isOwnRow = $this->policy->isOwnStaffRow($actor, $staff);
        $canEdit = $this->policy->canEditStaffRow($actor, $staff);
        $canViewPlanning = $this->policy->canViewPlanningMetrics($actor, $isOwnRow, $staff);
        $canViewBalances = $this->policy->canViewBalances($actor, $isOwnRow);
        $canViewSensitive = $this->policy->canViewSensitive($actor);
        $canViewEventPrivateNote = $this->policy->canViewEventPrivateNote($actor, $isOwnRow);
        $canViewRemainingHours = $actor->hasEffectivePermission(Permission::ScheduleEdit)
            || $actor->hasEffectivePermission(Permission::ScheduleViewSensitive);
        $maskSensitiveNotes = $this->policy->shouldMaskSensitiveNote($actor, $staff, $isOwnRow);

        /** @var array<int, DayScheduleView> $dayViews */
        $dayViews = [];
        $weeklyBreakMinutes = 0;

        for ($day = 1; $day <= 7; ++$day) {
            $state = $dayStates[$day];
            $dayResult = $balanceResult->dailyResults[$day - 1];
            $weeklyBreakMinutes += $dayResult->breakTime->toInt();
            $isInactiveDay = !$resolvedWeek->dailyActive[$day];
            $inactiveReason = $isInactiveDay
                ? ($canViewSensitive ? $resolvedWeek->dailyInactiveReason[$day] : $resolvedWeek->dailyMaskedInactiveReason[$day])
                : null;

            $visibleNote = $state['dayNote'];
            $noteWasMasked = false;
            if ($maskSensitiveNotes && $resolvedAbsenceCatalog->isAbsenceNoteForColleagueMasking($visibleNote)) {
                $visibleNote = ScheduleViewPolicy::MASKED_ABSENCE_LABEL;
                $noteWasMasked = true;
            }

            /** @var list<ScheduleCodeBadgeView> $cellCodeBadges */
            $cellCodeBadges = [];
            /** @var array<string, true> $seenCellSlugs */
            $seenCellSlugs = [];
            if (!$noteWasMasked) {
                foreach ($resolvedCodeCatalog->resolveTokensInNote($visibleNote) as $matchedDef) {
                    if ($maskSensitiveNotes && ($matchedDef->isSensitive || $resolvedAbsenceCatalog->isAbsenceNoteForColleagueMasking($matchedDef->code))) {
                        continue;
                    }
                    $slug = $matchedDef->cssSlug();
                    if (isset($seenCellSlugs[$slug])) {
                        continue;
                    }
                    $seenCellSlugs[$slug] = true;
                    $cellCodeBadges[] = ScheduleCodeBadgeView::fromDefinition($matchedDef);
                }
            }

            $colorMatch = $noteWasMasked
                ? ['key' => null, 'color' => null]
                : $this->resolveKeywordColor($visibleNote, $facility->keywordColorGroups, $resolvedAbsenceCatalog);
            $overtimeCorrectionMinutes = $state['manualOvertimeCorrectionMinutes'];
            $dateIso = $workdays[$day - 1]->format('Y-m-d');
            $rawBadge = $staffAbsenceBadgesByDate[$dateIso] ?? null;
            $visibleBadge = $this->maskBadgeIfSensitive($rawBadge, $maskSensitiveNotes);
            $cellDiffKind = $diffResult?->cellDiffKind($staff->id->toString(), $day);

            $isSecondedOut = false;
            $secondmentTargetFacilityName = null;
            foreach ($outgoingSecondments as $outgoingSec) {
                if ($outgoingSec->coversDate($dateIso)) {
                    $isSecondedOut = true;
                    $targetName = $relatedFacilityNames[$outgoingSec->targetFacilityId] ?? 'Andere Einrichtung';
                    $isMaskedColleagueView = $actor->highestRole() === UserRole::Mitarbeiter && !$isOwnRow;
                    $secondmentTargetFacilityName = $isMaskedColleagueView ? null : $targetName;
                    $isInactiveDay = true;
                    $inactiveReason = $secondmentTargetFacilityName !== null
                        ? sprintf('Abgeordnet nach %s', $secondmentTargetFacilityName)
                        : ScheduleViewPolicy::MASKED_ABSENCE_LABEL;
                    break;
                }
            }

            $ghostForDay = ($includePlanningIntelligence && $canEdit && !$isInactiveDay)
                ? ($previousWeekGhostShifts[$day] ?? null)
                : null;

            $dayViews[$day] = new DayScheduleView(
                dayOfWeek: $day,
                dateIso: $dateIso,
                block1: $state['block1'],
                block2: $state['block2'],
                dayNote: $visibleNote,
                colorKey: $colorMatch['key'],
                colorHex: $colorMatch['color'],
                automaticBreakMinutes: $canViewPlanning ? $dayResult->automaticBreakTime->toInt() : null,
                manualBreakCorrectionMinutes: $canViewPlanning ? $state['manualBreakCorrectionMinutes'] : null,
                totalBreakMinutes: $canViewPlanning ? $dayResult->breakTime->toInt() : null,
                workedMinutes: $canViewPlanning ? $dayResult->workedTime->toInt() : null,
                grossMinutes: $canViewPlanning ? $dayResult->grossTime->toInt() : null,
                netMinutes: $canViewPlanning ? $dayResult->netTime->toInt() : null,
                netFormatted: $canViewPlanning ? $dayResult->netTime->format() : null,
                manualOvertimeCorrectionDecimal: $canViewBalances ? $state['manualOvertimeCorrectionDecimal'] : null,
                manualOvertimeCorrectionMinutes: $canViewBalances ? $overtimeCorrectionMinutes : null,
                manualOvertimeCorrectionTimeFormatted: $canViewBalances
                    ? ($overtimeCorrectionMinutes !== 0 ? Minutes::fromInt($overtimeCorrectionMinutes)->formatSigned() : '00:00')
                    : null,
                weeklyHoursOverride: $canViewPlanning ? $state['weeklyHoursOverride'] : null,
                absenceBadge: $visibleBadge,
                actualBlock1: $canViewPlanning ? $state['actualBlock1'] : null,
                actualBlock2: $canViewPlanning ? $state['actualBlock2'] : null,
                actualBreakCorrectionMinutes: $canViewPlanning ? $state['actualBreakCorrectionMinutes'] : null,
                actualCorrectionReason: $canViewPlanning ? $state['actualCorrectionReason'] : null,
                actualRecordedByDisplayName: $canViewPlanning ? $state['actualRecordedByDisplayName'] : null,
                isInactiveDay: $isInactiveDay,
                inactiveReason: $inactiveReason,
                isExternalWorkDay: $state['isExternalWorkDay'],
                dayEvents: array_map(
                    static fn (DayEventRecord $event): DayEventView => DayEventView::fromRecord(
                        event: $event,
                        areaNamesById: $areaNamesById,
                        canViewPrivateNote: $canViewEventPrivateNote,
                    ),
                    $state['dayEvents'],
                ),
                additionalBlocks: $state['additionalBlocks'],
                actualAdditionalBlocks: $canViewPlanning ? $state['actualAdditionalBlocks'] : [],
                timesheetRemarkOverride: $canViewPlanning ? $state['timesheetRemarkOverride'] : null,
                unpublishedDiffKind: $cellDiffKind?->value,
                unpublishedDiffTooltip: $cellDiffKind?->tooltip(),
                codeBadges: $cellCodeBadges,
                autoGenerated: $actor->highestRole() !== UserRole::Mitarbeiter && $state['autoGenerated'],
                isFlextimeDay: $state['isFlextimeDay'],
                flextimeLabel: $state['flextimeLabel'],
                isSecondedOut: $isSecondedOut,
                secondmentTargetFacilityName: $secondmentTargetFacilityName,
                planningStatus: $actor->highestRole() === UserRole::Mitarbeiter
                    ? ($state['block1'] !== null ? PlanningCellState::Manual->value : PlanningCellState::Auto->value)
                    : $state['planningStatus'],
                previousWeekBlock1: $ghostForDay !== null ? $ghostForDay['block1'] : null,
                previousWeekBlock2: $ghostForDay !== null ? $ghostForDay['block2'] : null,
                previousWeekAdditionalBlocks: $ghostForDay !== null ? $ghostForDay['additionalBlocks'] : [],
            );
        }

        $visibleValidationErrors = $canViewPlanning
            ? array_map(
                static fn (ShiftValidationError $error): ValidationErrorView => new ValidationErrorView(
                    code: $error->code->value,
                    message: $error->message,
                    dayOfWeek: $error->dayOfWeek,
                    blockNumber: $error->blockNumber,
                ),
                $validationErrors,
            )
            : [];

        $annualCounters = $canViewBalances
            ? new AnnualCountersView(
                bildungsurlaub: $balanceResult->annualCounters->bildungsurlaub,
                krank: $balanceResult->annualCounters->krank,
                kindkrank: $balanceResult->annualCounters->kindkrank,
                krankMitAttest: $balanceResult->annualCounters->krankMitAttest,
                karenztag: $balanceResult->annualCounters->karenztag,
            )
            : null;

        [$remainingPlannableMinutes, $remainingPlannableLabel, $remainingPlannableStatus] = $this->buildRemainingPlannableIndicator(
            staff: $staff,
            resolvedWeek: $resolvedWeek,
            balanceResult: $balanceResult,
            dayStates: $dayStates,
            canViewRemainingHours: $canViewRemainingHours,
        );

        $isMaskedColleagueForEmployee = $actor->highestRole() === UserRole::Mitarbeiter && !$isOwnRow;
        $visibleDisplayName = $isMaskedColleagueForEmployee
            ? $staff->publicScheduleName()
            : $staff->displayName;

        return new EmployeeWeekView(
            staffId: $staff->id->toString(),
            displayName: $visibleDisplayName,
            areaId: $staff->areaId?->toString(),
            areaName: $areaName,
            isMinor: $canViewPlanning ? $resolvedWeek->anyMinorInWeek : null,
            isActive: $staff->isActive,
            isOwnRow: $isOwnRow,
            canEdit: $canEdit,
            contractWeeklyWorkDays: $canViewPlanning ? $resolvedWeek->baseWeeklyWorkDays : null,
            contractWeeklyHours: $canViewPlanning ? $resolvedWeek->averageWeeklyHours : null,
            weeklyWorkDaysOverride: $canViewPlanning ? $weeklyWorkDaysOverride : null,
            extraRowVisible: $extraRowVisible,
            days: $dayViews,
            effectiveWorkdays: $canViewPlanning ? $balanceResult->effectiveWorkdays : null,
            weeklyBreakMinutes: $canViewPlanning ? $weeklyBreakMinutes : null,
            weeklyTargetMinutes: $canViewPlanning ? $balanceResult->weeklyTarget->toInt() : null,
            weeklyTargetFormatted: $canViewPlanning ? $balanceResult->weeklyTarget->format() : null,
            weeklyActualMinutes: $canViewPlanning ? $balanceResult->weeklyActual->toInt() : null,
            weeklyActualFormatted: $canViewPlanning ? $balanceResult->weeklyActual->format() : null,
            weeklyDeltaMinutes: $canViewBalances ? $balanceResult->weeklyDelta->toInt() : null,
            weeklyDeltaFormatted: $canViewBalances ? $balanceResult->weeklyDelta->formatSigned() : null,
            overtimeBalanceMinutes: $canViewBalances ? $balanceResult->newOvertimeBalance->toInt() : null,
            overtimeBalanceFormatted: $canViewBalances ? $balanceResult->newOvertimeBalance->formatSigned() : null,
            remainingLeaveDays: $canViewBalances ? $balanceResult->accounts->vacationDays : null,
            remainingAzvDays: $canViewBalances ? $balanceResult->accounts->azvDays : null,
            remainingRegenerationDays: $canViewBalances ? $balanceResult->accounts->regenerationDays : null,
            annualCounters: $annualCounters,
            validationErrors: $visibleValidationErrors,
            shortName: $isMaskedColleagueForEmployee ? $visibleDisplayName : $staff->shortName,
            remainingPlannableMinutes: $remainingPlannableMinutes,
            remainingPlannableLabel: $remainingPlannableLabel,
            remainingPlannableStatus: $remainingPlannableStatus,
            additionalLeaveDays: $canViewBalances ? $staff->additionalLeaveDays : null,
            isWholeWeekInactive: $resolvedWeek->isWholeWeekInactive,
            weeklyOvertimeCreditMinutes: ($canViewBalances && $balanceResult->overtimeCredit->isPositive())
                ? $balanceResult->overtimeCredit->toInt()
                : null,
            weeklyOvertimeCreditFormatted: ($canViewBalances && $balanceResult->overtimeCredit->isPositive())
                ? $balanceResult->overtimeCredit->formatSigned()
                : null,
            flextimeMode: $staff->flextimeConfig->mode->value,
            flextimeModeLabel: !$staff->flextimeConfig->isFixedSchedule()
                ? $staff->flextimeConfig->mode->shortLabel()
                : null,
            dailyTargetNetMinutes: $canViewPlanning ? $resolvedWeek->dailyTargetNetMinutes : [],
            staffTimeTemplates: $canEdit
                ? array_map(
                    static fn (ShiftTimeTemplateRecord $template): array => $template->toArray(),
                    $staff->shiftTimeTemplates,
                )
                : [],
            avgDailyNetMinutes: ($canViewPlanning && $resolvedWeek->baseWeeklyWorkDays > 0)
                ? (int) round(($resolvedWeek->averageWeeklyHours / $resolvedWeek->baseWeeklyWorkDays) * 60.0)
                : 0,
            fairnessBaseEarly: $includePlanningIntelligence ? $fairnessBaseEarly : 0,
            fairnessBaseLate: $includePlanningIntelligence ? $fairnessBaseLate : 0,
            prevWeekLastEndMinutes: $includePlanningIntelligence ? $prevWeekLastEndMinutes : null,
            prevWeekLastDayOfWeek: $includePlanningIntelligence ? $prevWeekLastDayOfWeek : null,
            secondaryAreaIds: $includePlanningIntelligence
                ? array_map(static fn (AreaId $id): string => $id->toString(), $staff->secondaryAreaIds)
                : [],
            isQualifiedAdult: $includePlanningIntelligence
                && $this->employmentResolver->isQualifiedAdultOnDate($staff, $workdays[0]),
            isKeyHolder: $includePlanningIntelligence && $staff->isKeyHolder,
            schedulingProfileMeta: $includePlanningIntelligence ? $schedulingProfileMeta : null,
        );
    }

    /**
     * @param array<int, array{isFlextimeDay: bool, ...}> $dayStates
     *
     * @return array{0: ?int, 1: ?string, 2: ?string}
     */
    private function buildRemainingPlannableIndicator(
        StaffMemberRecord $staff,
        ResolvedWeekContract $resolvedWeek,
        WeeklyBalanceResult $balanceResult,
        array $dayStates,
        bool $canViewRemainingHours,
    ): array {
        if (!$canViewRemainingHours) {
            return [null, null, null];
        }

        if ($resolvedWeek->isWholeWeekInactive) {
            return [0, 'Inaktiv', 'inactive'];
        }

        if ($staff->flextimeConfig->isFullFlextime()) {
            return [0, 'Reine Gleitzeit', 'exact'];
        }

        $targetMinutes = !$balanceResult->isEmptyWeek
            ? $balanceResult->weeklyTarget->toInt()
            : Minutes::fromDecimalHours($resolvedWeek->averageWeeklyHours)->toInt();

        $flextimeTargetMinutes = 0;
        for ($day = 1; $day <= 5; ++$day) {
            if (($dayStates[$day]['isFlextimeDay'] ?? false) === true) {
                $dayResult = $balanceResult->dailyResults[$day - 1] ?? null;
                if ($dayResult !== null && !$dayResult->netTime->isPositive()) {
                    $flextimeTargetMinutes += ($balanceResult->dailyTargets[$day - 1] ?? Minutes::zero())->toInt();
                }
            }
        }

        $remaining = max(0, $targetMinutes - $flextimeTargetMinutes) - $balanceResult->weeklyActual->toInt();

        if ($remaining === 0) {
            return [0, 'Soll erreicht', 'exact'];
        }

        if ($remaining > 0) {
            return [
                $remaining,
                sprintf('Noch +%d:%02d h offen', intdiv($remaining, 60), $remaining % 60),
                'under',
            ];
        }

        $over = abs($remaining);

        return [
            $remaining,
            sprintf('-%d:%02d h ueberplant', intdiv($over, 60), $over % 60),
            'over',
        ];
    }

    private function maskBadgeIfSensitive(?ApprovedAbsenceBadge $badge, bool $maskSensitiveNotes): ?ApprovedAbsenceBadge
    {
        if ($badge === null) {
            return null;
        }

        if ($maskSensitiveNotes) {
            return new ApprovedAbsenceBadge(
                date: $badge->date,
                staffId: $badge->staffId,
                category: 'masked',
                label: ScheduleViewPolicy::MASKED_ABSENCE_LABEL,
                rangeFrom: $badge->date,
                rangeTo: $badge->date,
                isHourly: false,
                hourlyWindow: null,
                source: $badge->source,
            );
        }

        return $badge;
    }

    /**
     * Collects every unique badge used in any visible cell of the displayed week.
     * Because colleague sensitive notes have already been masked before constructing DayScheduleView::$codeBadges,
     * colleague sickness/sensitive codes never leak into the dynamic legend.
     *
     * @param list<EmployeeWeekView> $rows
     *
     * @return list<ScheduleCodeBadgeView>
     */
    private function collectUsedCodeBadges(array $rows, bool $showWeekend): array
    {
        $maxDay = $showWeekend ? 7 : 5;
        /** @var array<string, ScheduleCodeBadgeView> $usedBySlug */
        $usedBySlug = [];

        foreach ($rows as $row) {
            for ($day = 1; $day <= $maxDay; ++$day) {
                $dayView = $row->days[$day] ?? null;
                if ($dayView === null) {
                    continue;
                }
                foreach ($dayView->codeBadges as $badge) {
                    $usedBySlug[$badge->cssSlug] ??= $badge;
                }
            }
        }

        return array_values($usedBySlug);
    }

    /**
     * @param list<EmployeeWeekView> $rows
     */
    private function countAutoGeneratedCells(array $rows): int
    {
        $count = 0;
        foreach ($rows as $row) {
            foreach ($row->days as $dayView) {
                if ($dayView->autoGenerated) {
                    ++$count;
                }
            }
        }

        return $count;
    }

    /**
     * @param list<EmployeeWeekView> $rows
     */
    private function countPinnedCells(array $rows): int
    {
        $count = 0;
        foreach ($rows as $row) {
            foreach ($row->days as $dayView) {
                if ($dayView->planningStatus === PlanningCellState::Pinned->value) {
                    ++$count;
                }
            }
        }

        return $count;
    }

    /**
     * @param list<KeywordColorGroup> $keywordColorGroups
     *
     * @return array{key: ?string, color: ?string}
     */
    private function resolveKeywordColor(
        ?string $note,
        array $keywordColorGroups,
        ?AbsenceCodeCatalog $catalogOverride = null,
    ): array {
        $catalog = $catalogOverride ?? $this->absenceCatalog;
        $tokens = $catalog->splitTokens($note);
        if ($tokens === []) {
            return ['key' => null, 'color' => null];
        }

        /** @var list<array{normalized: string, expanded: string, account: ?RollingAccountType, counter: ?AnnualCounterType}> $preparedTokens */
        $preparedTokens = [];
        foreach ($tokens as $token) {
            $normalizedToken = $catalog->normalize($token);
            if ($normalizedToken === '') {
                continue;
            }
            $preparedTokens[] = [
                'normalized' => $normalizedToken,
                'expanded' => $catalog->normalize($catalog->expandLabel($token)),
                'account' => $catalog->rollingAccountType($token),
                'counter' => $catalog->annualCounterType($token),
            ];
        }

        if ($preparedTokens === []) {
            return ['key' => null, 'color' => null];
        }

        foreach ($keywordColorGroups as $group) {
            foreach ($group['keywords'] as $keyword) {
                $normalizedKeyword = $catalog->normalize($keyword);
                if ($normalizedKeyword === '') {
                    continue;
                }
                $expandedKeyword = $catalog->normalize($catalog->expandLabel($keyword));
                $keywordAccount = $catalog->rollingAccountType($keyword);
                $keywordCounter = $catalog->annualCounterType($keyword);

                foreach ($preparedTokens as $tokenData) {
                    if (
                        $tokenData['normalized'] === $normalizedKeyword
                        || str_starts_with($tokenData['normalized'], $normalizedKeyword.' ')
                    ) {
                        return ['key' => $group['key'], 'color' => $group['color']];
                    }

                    if (
                        $expandedKeyword !== ''
                        && ($tokenData['expanded'] === $expandedKeyword || str_starts_with($tokenData['expanded'], $expandedKeyword.' '))
                    ) {
                        return ['key' => $group['key'], 'color' => $group['color']];
                    }

                    if (
                        ($keywordAccount !== null && $tokenData['account'] === $keywordAccount)
                        || ($keywordCounter !== null && $tokenData['counter'] === $keywordCounter)
                    ) {
                        return ['key' => $group['key'], 'color' => $group['color']];
                    }
                }
            }
        }

        return ['key' => null, 'color' => null];
    }

    private function parseShiftBlockInput(?string $start, ?string $end, int $dayOfWeek, int $blockNumber): ShiftBlockInput
    {
        try {
            return ShiftBlockInput::fromStrings($start, $end);
        } catch (\InvalidArgumentException $exception) {
            throw new ScheduleInputValidationException(sprintf('Tag %d, Block %d: Ungueltige Zeitangabe (%s).', $dayOfWeek, $blockNumber, $exception->getMessage()), previous: $exception);
        }
    }

    private function blockRecordToRange(?ShiftBlockRecord $record): ?TimeRange
    {
        if ($record === null) {
            return null;
        }

        $start = new TimeOfDay($record->startHour, $record->startMinute);
        if ($record->endHour === 24 && $record->endMinute === 0) {
            return TimeRange::untilMidnight($start);
        }

        return new TimeRange(
            start: $start,
            end: new TimeOfDay($record->endHour, $record->endMinute),
        );
    }

    /**
     * @param list<ShiftBlockRecord> $records
     *
     * @return list<TimeRange>
     */
    private function blockRecordsToRanges(array $records): array
    {
        $ranges = [];
        foreach ($records as $record) {
            $range = $this->blockRecordToRange($record);
            if ($range !== null) {
                $ranges[] = $range;
            }
        }

        return $ranges;
    }

    /**
     * @param array<string, ?WorkspaceSnapshot> $sourceSnapshotsByFacilityId
     */
    private function resolveSecondedInStaffProxy(
        StaffSecondmentRecord $secondment,
        int $planningYear,
        ?AreaId $targetAreaId,
        array &$sourceSnapshotsByFacilityId,
    ): StaffMemberRecord {
        $sourceFacilityId = FacilityId::fromString($secondment->sourceFacilityId);
        $sourceStaffId = StaffId::fromString($secondment->staffId);
        $sourceStaff = null;

        if ($this->workspaceRepository !== null) {
            if (!array_key_exists($secondment->sourceFacilityId, $sourceSnapshotsByFacilityId)) {
                $loadedSnapshot = $this->workspaceRepository->load($sourceFacilityId, $planningYear);
                if ($loadedSnapshot === null) {
                    $sourceFacility = $this->facilityDirectory?->findSummaryById($sourceFacilityId);
                    if ($sourceFacility !== null) {
                        $loadedSnapshot = $this->workspaceRepository->load($sourceFacilityId, $sourceFacility->planningYear);
                    }
                }
                $sourceSnapshotsByFacilityId[$secondment->sourceFacilityId] = $loadedSnapshot;
            }

            $sourceSnapshot = $sourceSnapshotsByFacilityId[$secondment->sourceFacilityId];
            if ($sourceSnapshot !== null) {
                foreach ($sourceSnapshot->staffMembers as $member) {
                    if ($member->id->equals($sourceStaffId)) {
                        $sourceStaff = $member;
                        break;
                    }
                }
            }
        }

        if ($sourceStaff !== null) {
            return new StaffMemberRecord(
                id: $sourceStaff->id,
                displayName: $sourceStaff->displayName,
                personnelNumber: null,
                areaId: $targetAreaId,
                isMinor: $sourceStaff->isMinor,
                weeklyWorkDays: $sourceStaff->weeklyWorkDays,
                weeklyHours: $sourceStaff->weeklyHours,
                annualLeaveDays: 0.0,
                carryoverLeaveDays: 0.0,
                overtimeCarryoverMinutes: 0,
                azvDays: 0.0,
                regenerationDays: 0.0,
                sortOrder: 9999,
                isActive: true,
                qualification: $sourceStaff->qualification,
                isKeyHolder: $sourceStaff->isKeyHolder,
                secondaryAreaIds: [],
                shortName: $sourceStaff->shortName,
                birthDate: $sourceStaff->birthDate,
                educationStatus: $sourceStaff->educationStatus,
                countsAsQualifiedSpecialist: $sourceStaff->countsAsQualifiedSpecialist,
                qualifications: $sourceStaff->qualifications,
            );
        }

        return new StaffMemberRecord(
            id: $sourceStaffId,
            displayName: 'Abgeordnete Fachkraft',
            personnelNumber: null,
            areaId: $targetAreaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 0.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 9999,
            isActive: true,
        );
    }

    /**
     * @param list<StaffSecondmentRecord> $secondments
     * @param list<\DateTimeImmutable>    $workdays
     * @param array<int, array{
     *     block1: ?ShiftBlockView,
     *     block2: ?ShiftBlockView,
     *     additionalBlocks: list<ShiftBlockView>,
     *     actualBlock1: ?ShiftBlockView,
     *     actualBlock2: ?ShiftBlockView,
     *     actualAdditionalBlocks: list<ShiftBlockView>,
     *     actualBreakCorrectionMinutes: ?int,
     *     actualCorrectionReason: ?string,
     *     actualRecordedByDisplayName: ?string,
     *     dayNote: ?string,
     *     timesheetRemarkOverride: ?string,
     *     manualBreakCorrectionMinutes: int,
     *     manualOvertimeCorrectionDecimal: float,
     *     manualOvertimeCorrectionMinutes: int,
     *     weeklyHoursOverride: ?float,
     *     isExternalWorkDay: bool,
     *     dayEvents: list<DayEventRecord>,
     *     autoGenerated: bool,
     *     planningStatus: string,
     *     isFlextimeDay: bool,
     *     flextimeLabel: string,
     * }> $dayStates
     * @param array<string, string>      $areaNamesById
     * @param list<ShiftValidationError> $validationErrors
     */
    private function buildSecondedInEmployeeWeekView(
        StaffMemberRecord $staff,
        array $secondments,
        string $sourceFacilityName,
        ?string $areaName,
        array $areaNamesById,
        AuthenticatedActorInterface $actor,
        FacilitySummary $facility,
        array $workdays,
        array $dayStates,
        WeeklyBalanceResult $balanceResult,
        array $validationErrors,
        ?WeekDraftDiffResult $diffResult,
        ScheduleCodeCatalog $scheduleCodeCatalog,
        AbsenceCodeCatalog $activeAbsenceCatalog,
    ): EmployeeWeekView {
        $isEmployeeViewer = $actor->highestRole() === UserRole::Mitarbeiter;
        $isOwnRow = $this->policy->isOwnStaffRow($actor, $staff);
        $canEdit = $this->policy->canEditStaffRow($actor, $staff);
        $canViewPlanning = $this->policy->canViewPlanningMetrics($actor, $isOwnRow, $staff);
        $canViewEventPrivateNote = $this->policy->canViewEventPrivateNote($actor, $isOwnRow);
        $maskSensitiveNotes = $this->policy->shouldMaskSensitiveNote($actor, $staff, $isOwnRow);

        /** @var array<int, DayScheduleView> $dayViews */
        $dayViews = [];
        $weeklyBreakMinutes = 0;

        for ($day = 1; $day <= 7; ++$day) {
            $state = $dayStates[$day];
            $dayResult = $balanceResult->dailyResults[$day - 1];
            $dateIso = $workdays[$day - 1]->format('Y-m-d');

            $isCovered = false;
            foreach ($secondments as $sec) {
                if ($sec->coversDate($dateIso)) {
                    $isCovered = true;
                    break;
                }
            }

            if ($isCovered) {
                $weeklyBreakMinutes += $dayResult->breakTime->toInt();
            }

            $visibleNote = $state['dayNote'];
            $noteWasMasked = false;
            if ($maskSensitiveNotes && $activeAbsenceCatalog->isAbsenceNoteForColleagueMasking($visibleNote)) {
                $visibleNote = ScheduleViewPolicy::MASKED_ABSENCE_LABEL;
                $noteWasMasked = true;
            }

            /** @var list<ScheduleCodeBadgeView> $cellCodeBadges */
            $cellCodeBadges = [];
            /** @var array<string, true> $seenCellSlugs */
            $seenCellSlugs = [];
            if (!$noteWasMasked) {
                foreach ($scheduleCodeCatalog->resolveTokensInNote($visibleNote) as $matchedDef) {
                    if ($maskSensitiveNotes && ($matchedDef->isSensitive || $activeAbsenceCatalog->isAbsenceNoteForColleagueMasking($matchedDef->code))) {
                        continue;
                    }
                    $slug = $matchedDef->cssSlug();
                    if (isset($seenCellSlugs[$slug])) {
                        continue;
                    }
                    $seenCellSlugs[$slug] = true;
                    $cellCodeBadges[] = ScheduleCodeBadgeView::fromDefinition($matchedDef);
                }
            }

            $colorMatch = $noteWasMasked
                ? ['key' => null, 'color' => null]
                : $this->resolveKeywordColor($visibleNote, $facility->keywordColorGroups, $activeAbsenceCatalog);
            $cellDiffKind = $diffResult?->cellDiffKind($staff->id->toString(), $day);

            $dayViews[$day] = new DayScheduleView(
                dayOfWeek: $day,
                dateIso: $dateIso,
                block1: $isCovered ? $state['block1'] : null,
                block2: $isCovered ? $state['block2'] : null,
                dayNote: $isCovered ? $visibleNote : null,
                colorKey: $isCovered ? $colorMatch['key'] : null,
                colorHex: $isCovered ? $colorMatch['color'] : null,
                automaticBreakMinutes: ($isCovered && $canViewPlanning) ? $dayResult->automaticBreakTime->toInt() : null,
                manualBreakCorrectionMinutes: ($isCovered && $canViewPlanning) ? $state['manualBreakCorrectionMinutes'] : null,
                totalBreakMinutes: ($isCovered && $canViewPlanning) ? $dayResult->breakTime->toInt() : null,
                workedMinutes: ($isCovered && $canViewPlanning) ? $dayResult->workedTime->toInt() : null,
                grossMinutes: ($isCovered && $canViewPlanning) ? $dayResult->grossTime->toInt() : null,
                netMinutes: ($isCovered && $canViewPlanning) ? $dayResult->netTime->toInt() : null,
                netFormatted: ($isCovered && $canViewPlanning) ? $dayResult->netTime->format() : null,
                manualOvertimeCorrectionDecimal: null,
                manualOvertimeCorrectionMinutes: null,
                manualOvertimeCorrectionTimeFormatted: null,
                weeklyHoursOverride: null,
                absenceBadge: null,
                actualBlock1: ($isCovered && $canViewPlanning) ? $state['actualBlock1'] : null,
                actualBlock2: ($isCovered && $canViewPlanning) ? $state['actualBlock2'] : null,
                actualBreakCorrectionMinutes: ($isCovered && $canViewPlanning) ? $state['actualBreakCorrectionMinutes'] : null,
                actualCorrectionReason: ($isCovered && $canViewPlanning) ? $state['actualCorrectionReason'] : null,
                actualRecordedByDisplayName: ($isCovered && $canViewPlanning) ? $state['actualRecordedByDisplayName'] : null,
                isInactiveDay: !$isCovered,
                inactiveReason: !$isCovered ? 'Ausserhalb Abordnung' : null,
                isExternalWorkDay: false,
                dayEvents: $isCovered
                    ? array_map(
                        static fn (DayEventRecord $event): DayEventView => DayEventView::fromRecord(
                            event: $event,
                            areaNamesById: $areaNamesById,
                            canViewPrivateNote: $canViewEventPrivateNote,
                        ),
                        $state['dayEvents'],
                    )
                    : [],
                additionalBlocks: $isCovered ? $state['additionalBlocks'] : [],
                actualAdditionalBlocks: ($isCovered && $canViewPlanning) ? $state['actualAdditionalBlocks'] : [],
                timesheetRemarkOverride: null,
                unpublishedDiffKind: $cellDiffKind?->value,
                unpublishedDiffTooltip: $cellDiffKind?->tooltip(),
                codeBadges: $isCovered ? $cellCodeBadges : [],
                autoGenerated: false,
                isFlextimeDay: $isCovered && $state['isFlextimeDay'],
                flextimeLabel: $isCovered ? $state['flextimeLabel'] : '',
                isSecondedOut: false,
                secondmentTargetFacilityName: null,
                isSecondedIn: $isCovered,
                secondmentSourceFacilityName: ($isCovered && !$isEmployeeViewer) ? $sourceFacilityName : null,
                isOutsideSecondmentRange: !$isCovered,
            );
        }

        $visibleValidationErrors = $canViewPlanning
            ? array_map(
                static fn (ShiftValidationError $error): ValidationErrorView => new ValidationErrorView(
                    code: $error->code->value,
                    message: $error->message,
                    dayOfWeek: $error->dayOfWeek,
                    blockNumber: $error->blockNumber,
                ),
                $validationErrors,
            )
            : [];

        $isMaskedColleagueForEmployee = $isEmployeeViewer && !$isOwnRow;
        $visibleDisplayName = $isMaskedColleagueForEmployee
            ? $staff->publicScheduleName()
            : $staff->displayName;

        $rangeParts = array_map(
            static fn (StaffSecondmentRecord $sec): string => sprintf('%s - %s', $sec->startDateGerman(), $sec->endDateGerman()),
            $secondments,
        );

        return new EmployeeWeekView(
            staffId: $staff->id->toString(),
            displayName: $visibleDisplayName,
            areaId: $staff->areaId?->toString(),
            areaName: $areaName,
            isMinor: $canViewPlanning ? $staff->isMinor : null,
            isActive: true,
            isOwnRow: $isOwnRow,
            canEdit: $canEdit,
            contractWeeklyWorkDays: null,
            contractWeeklyHours: null,
            weeklyWorkDaysOverride: null,
            extraRowVisible: false,
            days: $dayViews,
            effectiveWorkdays: null,
            weeklyBreakMinutes: $canViewPlanning ? $weeklyBreakMinutes : null,
            weeklyTargetMinutes: null,
            weeklyTargetFormatted: null,
            weeklyActualMinutes: $canViewPlanning ? $balanceResult->weeklyActual->toInt() : null,
            weeklyActualFormatted: $canViewPlanning ? $balanceResult->weeklyActual->format() : null,
            weeklyDeltaMinutes: null,
            weeklyDeltaFormatted: null,
            overtimeBalanceMinutes: null,
            overtimeBalanceFormatted: null,
            remainingLeaveDays: null,
            remainingAzvDays: null,
            remainingRegenerationDays: null,
            annualCounters: null,
            validationErrors: $visibleValidationErrors,
            shortName: $isMaskedColleagueForEmployee ? $visibleDisplayName : $staff->shortName,
            remainingPlannableMinutes: null,
            remainingPlannableLabel: null,
            remainingPlannableStatus: null,
            additionalLeaveDays: null,
            isWholeWeekInactive: false,
            weeklyOvertimeCreditMinutes: null,
            weeklyOvertimeCreditFormatted: null,
            flextimeMode: 'fixed_schedule',
            flextimeModeLabel: null,
            isSecondedIn: true,
            secondmentSourceFacilityName: !$isEmployeeViewer ? $sourceFacilityName : null,
            secondmentRangeLabel: implode(', ', $rangeParts),
            dailyTargetNetMinutes: [],
            staffTimeTemplates: [],
            avgDailyNetMinutes: ($canViewPlanning && $staff->weeklyWorkDays > 0)
                ? (int) round(($staff->weeklyHours / $staff->weeklyWorkDays) * 60.0)
                : 0,
            isQualifiedAdult: !$isEmployeeViewer && $this->policy->canEditAny($actor)
                && $this->employmentResolver->isQualifiedAdultOnDate($staff, $workdays[0]),
            isKeyHolder: !$isEmployeeViewer && $this->policy->canEditAny($actor) && $staff->isKeyHolder,
        );
    }

    public function computeWeekRevision(IsoWeek $isoWeek, ?WeekScheduleRecord $persistedWeek): string
    {
        $publishedAtFormatted = $persistedWeek?->publishedAt !== null
            ? $persistedWeek->publishedAt->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i')
            : null;

        return $this->computeServerRevision($isoWeek, $persistedWeek, $publishedAtFormatted);
    }

    private function computeServerRevision(
        IsoWeek $isoWeek,
        ?WeekScheduleRecord $persistedWeek,
        ?string $publishedAtFormatted,
    ): string {
        $notices = [];
        for ($day = 1; $day <= 7; ++$day) {
            $notices[$day] = trim($persistedWeek->facilityDayNotices[$day] ?? '');
        }

        $rowsByStaffId = [];
        if ($persistedWeek !== null) {
            foreach ($persistedWeek->employeeRows as $row) {
                $daysPayload = [];
                for ($day = 1; $day <= 7; ++$day) {
                    $entry = $row->days[$day] ?? null;
                    if ($entry === null) {
                        continue;
                    }

                    $extraBlocks = [];
                    foreach ($entry->additionalBlocks as $extra) {
                        $extraBlocks[] = sprintf(
                            '%02d:%02d-%02d:%02d',
                            $extra->startHour,
                            $extra->startMinute,
                            $extra->endHour,
                            $extra->endMinute,
                        );
                    }

                    $daysPayload[$day] = [
                        'b1' => $entry->block1 !== null
                            ? sprintf('%02d:%02d-%02d:%02d', $entry->block1->startHour, $entry->block1->startMinute, $entry->block1->endHour, $entry->block1->endMinute)
                            : null,
                        'b2' => $entry->block2 !== null
                            ? sprintf('%02d:%02d-%02d:%02d', $entry->block2->startHour, $entry->block2->startMinute, $entry->block2->endHour, $entry->block2->endMinute)
                            : null,
                        'extra' => $extraBlocks,
                        'note' => $entry->dayNote,
                        'remark' => $entry->timesheetRemarkOverride,
                        'mb' => $entry->manualBreakCorrectionMinutes,
                        'mo' => $entry->manualOvertimeCorrectionMinutes,
                        'mod' => $entry->manualOvertimeCorrectionDecimal,
                        'who' => $entry->weeklyHoursOverride,
                        'ps' => $entry->planningState->value,
                        'ag' => $entry->autoGenerated,
                        'ft' => $entry->isFlextimeDay,
                        'ftl' => $entry->flextimeLabel,
                        'evCount' => count($entry->dayEvents),
                    ];
                }

                $rowsByStaffId[$row->staffId->toString()] = [
                    'wd' => $row->weeklyWorkDaysOverride,
                    'ex' => $row->extraRowVisible,
                    'days' => $daysPayload,
                ];
            }
            ksort($rowsByStaffId);
        }

        $canonical = json_encode([
            'y' => $isoWeek->year,
            'w' => $isoWeek->week,
            'pubAt' => $publishedAtFormatted,
            'hasPubSnap' => $persistedWeek?->publishedSnapshot !== null,
            'notices' => $notices,
            'rows' => $rowsByStaffId,
        ], JSON_THROW_ON_ERROR);

        return substr(hash('sha256', $canonical), 0, 16);
    }

    private function mapBreakMode(BreakCalculationSetting $setting): BreakCalculationMode
    {
        return match ($setting) {
            BreakCalculationSetting::MinuteExact => BreakCalculationMode::MinuteExact,
            BreakCalculationSetting::FullDeduction => BreakCalculationMode::FullDeduction,
        };
    }
}
