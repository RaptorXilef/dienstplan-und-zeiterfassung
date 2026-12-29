<?php

declare(strict_types=1);

namespace App\Reporting\Application\AnnualSummary;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\TimeTracking\TrackedWorkTimeProviderInterface;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\Projection\AnnualWorkspaceProjectionService;
use App\Reporting\Application\Projection\MultiYearReportingWorkspaceResolver;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\Minutes;

final readonly class BuildAnnualSummaryHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private AnnualWorkspaceProjectionService $projectionService = new AnnualWorkspaceProjectionService(),
        private ReportingAccessPolicy $accessPolicy = new ReportingAccessPolicy(),
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private ?ClockInterface $clock = null,
        private ?TrackedWorkTimeProviderInterface $trackedWorkTimeProvider = null,
    ) {
    }

    public function handle(BuildAnnualSummaryQuery $query): AnnualSummaryView
    {
        if ($query->year < WorkspaceSnapshot::MIN_PLANNING_YEAR || $query->year > WorkspaceSnapshot::MAX_PLANNING_YEAR) {
            throw new \InvalidArgumentException(sprintf('Planungsjahr muss zwischen %d und %d liegen, erhalten: %d.', WorkspaceSnapshot::MIN_PLANNING_YEAR, WorkspaceSnapshot::MAX_PLANNING_YEAR, $query->year));
        }

        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);
        if (!$this->accessPolicy->canViewAnnualSummary($query->actor, $query->facilityId, $facility?->carrierId)) {
            throw new ReportingAccessDeniedException('Die Jahreszusammenfassung ist nur fuer berechtigte Rollen zugaenglich.');
        }

        if ($facility === null) {
            throw ReportingFacilityNotFoundException::forId($query->facilityId);
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($query->facilityId);
        $cutoff = $facility->annualSummaryCutoffDate;
        $period = $cutoff->resolvePeriodByEndYear($query->year);
        $previousPeriodKey = $query->year > WorkspaceSnapshot::MIN_PLANNING_YEAR
            ? $cutoff->resolvePeriodByEndYear($query->year - 1)->periodKey
            : (string) ($query->year - 1);
        $nextPeriodKey = $query->year < WorkspaceSnapshot::MAX_PLANNING_YEAR
            ? $cutoff->resolvePeriodByEndYear($query->year + 1)->periodKey
            : (string) ($query->year + 1);

        $currentCalendarYear = $this->clock !== null ? (int) $this->clock->today()->format('Y') : $query->year;
        $resolver = new MultiYearReportingWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);
        $availableYears = $resolver->buildAvailableYears($facility, $query->year, $currentCalendarYear);
        $availablePeriods = array_map(
            static function (int $endYear) use ($cutoff): array {
                $p = $cutoff->resolvePeriodByEndYear($endYear);

                return [
                    'endYear' => $endYear,
                    'periodKey' => $p->periodKey,
                    'displayLabel' => $p->displayLabel,
                ];
            },
            $availableYears,
        );

        $resolved = $resolver->resolveForPeriod($facility, $areas, $period);

        if ($resolved === null) {
            return new AnnualSummaryView(
                facilityId: $facility->id->toString(),
                facilityName: $facility->name,
                workspaceLoaded: false,
                isDirty: false,
                year: $query->year,
                targetRolloverYear: $query->year + 1,
                rows: [],
                totals: $this->emptyTotals(),
                periodKey: $period->periodKey,
                periodDisplayLabel: $period->displayLabel,
                periodStartIso: $period->startIso(),
                periodEndIso: $period->endIso(),
                cutoffDateLabel: $cutoff->formatGerman(),
                cutoffIsCalendarYear: $cutoff->isCalendarYear(),
                cutoffIsOverridden: $facility->annualSummaryCutoffIsOverridden,
                previousPeriodKey: $previousPeriodKey,
                nextPeriodKey: $nextPeriodKey,
                availablePeriods: $availablePeriods,
            );
        }

        $isDirty = $resolved['isDirty'];
        $useTrackedTime = $facility->timeTrackingEnabled;
        $today = $this->clock?->today()->setTime(0, 0, 0);
        $completedBeforeDate = $today?->modify('first day of this month')->setTime(0, 0, 0);

        /** @var array<string, array<string, true>> $openPastPunchDatesByStaff */
        $openPastPunchDatesByStaff = [];
        if ($useTrackedTime && $today !== null && $this->trackedWorkTimeProvider !== null) {
            $openByFacility = $this->trackedWorkTimeProvider->findOpenBeforeDateForFacility(
                $facility->id,
                $today,
                $this->clock->now(),
            );
            foreach ($openByFacility as $staffIdKey => $openDatesMap) {
                foreach ($openDatesMap as $openIsoDate => $_openSummary) {
                    $openPastPunchDatesByStaff[$staffIdKey][$openIsoDate] = true;
                }
            }
        }

        $effectiveCatalog = $facility->effectiveScheduleCodeCatalog($resolved['primarySnapshot']->scheduleCodeTemplates);
        $projection = $this->projectionService->projectPeriod(
            period: $period,
            primarySnapshot: $resolved['primarySnapshot'],
            snapshotsByYear: $resolved['snapshotsByYear'],
            areasOverride: $areas,
            useTrackedTime: $useTrackedTime,
            scheduleCodeCatalog: $effectiveCatalog,
            timeTrackingEnabled: $facility->timeTrackingEnabled,
            timeTrackingEnabledFrom: $facility->timeTrackingEnabledFrom,
            today: $today,
            openPastPunchDatesByStaff: $openPastPunchDatesByStaff,
            completedBeforeDate: $completedBeforeDate,
        );

        /** @var list<AnnualSummaryRowView> $rows */
        $rows = [];

        $staffCount = 0;
        $activeStaffCount = 0;
        $sumTarget = 0;
        $sumNet = 0;
        $sumStartOvertime = 0;
        $sumOvertimeCredits = 0;
        $sumEndOvertime = 0;
        $sumStartLeave = 0.0;
        $sumEndLeave = 0.0;
        $sumStartAzv = 0.0;
        $sumEndAzv = 0.0;
        $sumStartRt = 0.0;
        $sumEndRt = 0.0;
        $sumBu = 0;
        $sumK = 0;
        $sumKk = 0;
        $sumKa = 0;
        $sumKo = 0;
        $hasAnyAzvValue = false;
        $hasAnyRtValue = false;
        $hasAnyBuValue = false;
        /** @var array<string, float> $customCounterTotals */
        $customCounterTotals = [];

        foreach ($projection->allEmployees() as $emp) {
            ++$staffCount;
            if ($emp->staff->isActive) {
                ++$activeStaffCount;
            }

            if (abs($emp->startAccounts->azvDays) > 0.0001 || abs($emp->endAccounts->azvDays) > 0.0001) {
                $hasAnyAzvValue = true;
            }
            if (abs($emp->startAccounts->regenerationDays) > 0.0001 || abs($emp->endAccounts->regenerationDays) > 0.0001) {
                $hasAnyRtValue = true;
            }
            if ($emp->annualCounters->bildungsurlaub > 0) {
                $hasAnyBuValue = true;
            }
            foreach ($emp->customAnnualCounters as $counterKey => $counterVal) {
                $customCounterTotals[$counterKey] = round(($customCounterTotals[$counterKey] ?? 0.0) + $counterVal, 2);
            }

            $sumTarget += $emp->totalTargetTime->toInt();
            $sumNet += $emp->totalNetTime->toInt();
            $sumStartOvertime += $emp->startOvertimeBalance->toInt();
            $sumOvertimeCredits += $emp->totalOvertimeCreditTime->toInt();
            $sumEndOvertime += $emp->endOvertimeBalance->toInt();
            $sumStartLeave += $emp->startAccounts->vacationDays;
            $sumEndLeave += $emp->endAccounts->vacationDays;
            $sumStartAzv += $emp->startAccounts->azvDays;
            $sumEndAzv += $emp->endAccounts->azvDays;
            $sumStartRt += $emp->startAccounts->regenerationDays;
            $sumEndRt += $emp->endAccounts->regenerationDays;
            $sumBu += $emp->annualCounters->bildungsurlaub;
            $sumK += $emp->annualCounters->krank;
            $sumKk += $emp->annualCounters->kindkrank;
            $sumKa += $emp->annualCounters->krankMitAttest;
            $sumKo += $emp->annualCounters->karenztag;

            $rows[] = new AnnualSummaryRowView(
                staffId: $emp->staff->id->toString(),
                displayName: $emp->staff->displayName,
                personnelNumber: $emp->staff->personnelNumber,
                areaName: $emp->areaName,
                isActive: $emp->staff->isActive,
                isMinor: $emp->staff->isMinor,
                weeklyHours: $emp->staff->weeklyHours,
                weeklyWorkDays: $emp->staff->weeklyWorkDays,
                totalTargetMinutes: $emp->totalTargetTime->toInt(),
                totalTargetFormatted: $emp->totalTargetTime->format(),
                totalTargetDecimal: $emp->totalTargetTime->toDecimalHours(2),
                totalNetMinutes: $emp->totalNetTime->toInt(),
                totalNetFormatted: $emp->totalNetTime->format(),
                totalNetDecimal: $emp->totalNetTime->toDecimalHours(2),
                startOvertimeMinutes: $emp->startOvertimeBalance->toInt(),
                startOvertimeFormatted: $emp->startOvertimeBalance->formatSigned(),
                startOvertimeDecimal: $emp->startOvertimeBalance->toDecimalHours(2),
                endOvertimeMinutes: $emp->endOvertimeBalance->toInt(),
                endOvertimeFormatted: $emp->endOvertimeBalance->formatSigned(),
                endOvertimeDecimal: $emp->endOvertimeBalance->toDecimalHours(2),
                startLeaveDays: $emp->startAccounts->vacationDays,
                endLeaveDays: $emp->endAccounts->vacationDays,
                startAzvDays: $emp->startAccounts->azvDays,
                endAzvDays: $emp->endAccounts->azvDays,
                startRegenerationDays: $emp->startAccounts->regenerationDays,
                endRegenerationDays: $emp->endAccounts->regenerationDays,
                buCount: $emp->annualCounters->bildungsurlaub,
                kCount: $emp->annualCounters->krank,
                kkCount: $emp->annualCounters->kindkrank,
                kaCount: $emp->annualCounters->krankMitAttest,
                koCount: $emp->annualCounters->karenztag,
                additionalLeaveDays: $emp->staff->additionalLeaveDays,
                totalOvertimeCreditMinutes: $emp->totalOvertimeCreditTime->toInt(),
                totalOvertimeCreditFormatted: $emp->totalOvertimeCreditTime->formatSigned(),
                totalOvertimeCreditDecimal: $emp->totalOvertimeCreditTime->toDecimalHours(2),
                customCounterValues: $emp->customAnnualCounters,
            );
        }

        $showAzvColumn = $facility->effectiveAzvEnabled || $hasAnyAzvValue;
        $showRtColumn = $facility->effectiveRtEnabled || $hasAnyRtValue;
        $showBuColumn = $facility->effectiveBuEnabled || $hasAnyBuValue;

        /** @var list<array{key: string, code: string, fullName: string, isSensitive: bool}> $customCounterColumns */
        $customCounterColumns = [];
        foreach ($effectiveCatalog->allCustomDefinitionsForHistory() as $customDef) {
            if (!$customDef->showInAnnualSummary) {
                continue;
            }
            $colKey = $customDef->normalizedCode();
            $colTotal = $customCounterTotals[$colKey] ?? 0.0;
            if (!$customDef->isActive && $colTotal <= 0.0001) {
                continue;
            }
            $customCounterColumns[] = [
                'key' => $colKey,
                'code' => $customDef->code,
                'fullName' => $customDef->fullName,
                'isSensitive' => $customDef->isSensitive,
            ];
            $customCounterTotals[$colKey] = round($colTotal, 2);
        }

        $totalTarget = Minutes::fromInt($sumTarget);
        $totalNet = Minutes::fromInt($sumNet);
        $totalStartOvertime = Minutes::fromInt($sumStartOvertime);
        $totalOvertimeCredits = Minutes::fromInt($sumOvertimeCredits);
        $totalEndOvertime = Minutes::fromInt($sumEndOvertime);

        return new AnnualSummaryView(
            facilityId: $facility->id->toString(),
            facilityName: $facility->name,
            workspaceLoaded: true,
            isDirty: $isDirty,
            year: $query->year,
            targetRolloverYear: $query->year + 1,
            rows: $rows,
            totals: new AnnualSummaryTotalsView(
                staffCount: $staffCount,
                activeStaffCount: $activeStaffCount,
                totalTargetMinutes: $totalTarget->toInt(),
                totalTargetFormatted: $totalTarget->format(),
                totalTargetDecimal: $totalTarget->toDecimalHours(2),
                totalNetMinutes: $totalNet->toInt(),
                totalNetFormatted: $totalNet->format(),
                totalNetDecimal: $totalNet->toDecimalHours(2),
                totalStartOvertimeMinutes: $totalStartOvertime->toInt(),
                totalStartOvertimeFormatted: $totalStartOvertime->formatSigned(),
                totalStartOvertimeDecimal: $totalStartOvertime->toDecimalHours(2),
                totalEndOvertimeMinutes: $totalEndOvertime->toInt(),
                totalEndOvertimeFormatted: $totalEndOvertime->formatSigned(),
                totalEndOvertimeDecimal: $totalEndOvertime->toDecimalHours(2),
                totalStartLeaveDays: round($sumStartLeave, 2),
                totalEndLeaveDays: round($sumEndLeave, 2),
                totalStartAzvDays: round($sumStartAzv, 2),
                totalEndAzvDays: round($sumEndAzv, 2),
                totalStartRegenerationDays: round($sumStartRt, 2),
                totalEndRegenerationDays: round($sumEndRt, 2),
                totalBuCount: $sumBu,
                totalKCount: $sumK,
                totalKkCount: $sumKk,
                totalKaCount: $sumKa,
                totalKoCount: $sumKo,
                totalOvertimeCreditMinutes: $totalOvertimeCredits->toInt(),
                totalOvertimeCreditFormatted: $totalOvertimeCredits->formatSigned(),
                totalOvertimeCreditDecimal: $totalOvertimeCredits->toDecimalHours(2),
                customCounterTotals: $customCounterTotals,
            ),
            periodKey: $period->periodKey,
            periodDisplayLabel: $period->displayLabel,
            periodStartIso: $period->startIso(),
            periodEndIso: $period->endIso(),
            cutoffDateLabel: $cutoff->formatGerman(),
            cutoffIsCalendarYear: $cutoff->isCalendarYear(),
            cutoffIsOverridden: $facility->annualSummaryCutoffIsOverridden,
            previousPeriodKey: $previousPeriodKey,
            nextPeriodKey: $nextPeriodKey,
            availablePeriods: $availablePeriods,
            showAzvColumn: $showAzvColumn,
            showRtColumn: $showRtColumn,
            showBuColumn: $showBuColumn,
            customCounterColumns: $customCounterColumns,
        );
    }

    private function emptyTotals(): AnnualSummaryTotalsView
    {
        return new AnnualSummaryTotalsView(
            staffCount: 0,
            activeStaffCount: 0,
            totalTargetMinutes: 0,
            totalTargetFormatted: '00:00',
            totalTargetDecimal: 0.0,
            totalNetMinutes: 0,
            totalNetFormatted: '00:00',
            totalNetDecimal: 0.0,
            totalStartOvertimeMinutes: 0,
            totalStartOvertimeFormatted: '00:00',
            totalStartOvertimeDecimal: 0.0,
            totalEndOvertimeMinutes: 0,
            totalEndOvertimeFormatted: '00:00',
            totalEndOvertimeDecimal: 0.0,
            totalStartLeaveDays: 0.0,
            totalEndLeaveDays: 0.0,
            totalStartAzvDays: 0.0,
            totalEndAzvDays: 0.0,
            totalStartRegenerationDays: 0.0,
            totalEndRegenerationDays: 0.0,
            totalBuCount: 0,
            totalKCount: 0,
            totalKkCount: 0,
            totalKaCount: 0,
            totalKoCount: 0,
        );
    }
}
