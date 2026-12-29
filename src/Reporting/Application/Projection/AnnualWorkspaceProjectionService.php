<?php

declare(strict_types=1);

namespace App\Reporting\Application\Projection;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\TimeTracking\TrackedDaySummary;
use App\Contracts\TimeTracking\TrackedWorkTimeProviderInterface;
use App\Contracts\Workspace\DailyDistributionMode;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\OvertimeCreditRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ResolvedWeekContract;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentLookupInterface;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\AnnualSummaryPeriod;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use App\ShiftPlanning\Domain\AbsenceCategory;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\AnnualCounters;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\BreakCalculator;
use App\ShiftPlanning\Domain\DailyShiftEntry;
use App\ShiftPlanning\Domain\DailyWorkTimeCalculator;
use App\ShiftPlanning\Domain\RollingAccounts;
use App\ShiftPlanning\Domain\WeeklyBalanceCalculator;
use App\ShiftPlanning\Domain\WeeklyBalanceResult;
use App\ShiftPlanning\Domain\WeeklyCalculationInput;

final readonly class AnnualWorkspaceProjectionService
{
    public function __construct(
        private AbsenceCodeCatalog $catalog = new AbsenceCodeCatalog(),
        private WeeklyBalanceCalculator $weeklyCalculator = new WeeklyBalanceCalculator(),
        private ?TrackedWorkTimeProviderInterface $trackedWorkTimeProvider = null,
        private BreakCalculator $breakCalculator = new BreakCalculator(),
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
        private ?StaffSecondmentLookupInterface $secondmentLookup = null,
        private ?PlanningWorkspaceRepositoryInterface $workspaceRepository = null,
    ) {
    }

    /**
     * @param list<FacilityAreaSummary>|null     $areasOverride
     * @param array<string, array<string, true>> $openPastPunchDatesByStaff
     */
    public function project(
        WorkspaceSnapshot $snapshot,
        ?array $areasOverride = null,
        bool $useTrackedTime = false,
        bool $publishedOnly = false,
        ?ScheduleCodeCatalog $scheduleCodeCatalog = null,
        bool $timeTrackingEnabled = false,
        ?\DateTimeImmutable $timeTrackingEnabledFrom = null,
        ?\DateTimeImmutable $today = null,
        array $openPastPunchDatesByStaff = [],
    ): WorkspaceAnnualProjection {
        $period = AnnualCutoffDate::calendarYear()->resolvePeriodByEndYear($snapshot->planningYear);

        return $this->projectPeriod(
            period: $period,
            primarySnapshot: $snapshot,
            snapshotsByYear: [$snapshot->planningYear => $snapshot],
            areasOverride: $areasOverride,
            useTrackedTime: $useTrackedTime,
            publishedOnly: $publishedOnly,
            scheduleCodeCatalog: $scheduleCodeCatalog,
            timeTrackingEnabled: $timeTrackingEnabled,
            timeTrackingEnabledFrom: $timeTrackingEnabledFrom,
            today: $today,
            openPastPunchDatesByStaff: $openPastPunchDatesByStaff,
        );
    }

    /**
     * Projects an entire AnnualSummaryPeriod across one or two calendar years
     * (e.g. 01.01.2026 - 31.12.2026 for 31.12. cutoff, or 01.08.2025 - 31.07.2026 for 31.07. Kita-Jahr).
     *
     * @param array<int, WorkspaceSnapshot>      $snapshotsByYear
     * @param list<FacilityAreaSummary>|null     $areasOverride
     * @param array<string, array<string, true>> $openPastPunchDatesByStaff
     */
    public function projectPeriod(
        AnnualSummaryPeriod $period,
        WorkspaceSnapshot $primarySnapshot,
        array $snapshotsByYear,
        ?array $areasOverride = null,
        bool $useTrackedTime = false,
        bool $publishedOnly = false,
        ?ScheduleCodeCatalog $scheduleCodeCatalog = null,
        bool $timeTrackingEnabled = false,
        ?\DateTimeImmutable $timeTrackingEnabledFrom = null,
        ?\DateTimeImmutable $today = null,
        array $openPastPunchDatesByStaff = [],
        ?\DateTimeImmutable $completedBeforeDate = null,
        ?\DateTimeImmutable $projectUntilDate = null,
    ): WorkspaceAnnualProjection {
        $effectiveCatalog = $scheduleCodeCatalog ?? (
            $primarySnapshot->scheduleCodeTemplates !== []
                ? ScheduleCodeCatalog::merge(facilityCodes: $primarySnapshot->scheduleCodeTemplates)
                : null
        );
        $activeCatalog = $effectiveCatalog !== null
            ? new AbsenceCodeCatalog($effectiveCatalog)
            : $this->catalog;
        $activeWeeklyCalculator = $effectiveCatalog !== null
            ? new WeeklyBalanceCalculator($activeCatalog)
            : $this->weeklyCalculator;
        $activeBreakCalculator = $effectiveCatalog !== null
            ? new BreakCalculator($activeCatalog)
            : $this->breakCalculator;

        $periodWeeks = $period->isoWeeks();
        $breakMode = $this->resolveBreakMode($primarySnapshot->breakCalculationSetting);

        $areas = $areasOverride ?? $primarySnapshot->areas;
        /** @var array<string, FacilityAreaSummary> $areasById */
        $areasById = [];
        foreach ($areas as $area) {
            $areasById[$area->id->toString()] = $area;
        }

        $effectiveSnapshots = $snapshotsByYear;
        $effectiveSnapshots[$primarySnapshot->planningYear] ??= $primarySnapshot;

        /** @var array<int, array<int, WeekScheduleRecord>> $weeksByYearAndNumber */
        $weeksByYearAndNumber = [];
        $periodStartIso = $period->startIso();
        $periodEndIso = $period->endIso();
        /** @var array<string, true> $seenCreditIds */
        $seenCreditIds = [];
        /** @var array<string, list<OvertimeCreditRecord>> $overtimeCreditsByStaff */
        $overtimeCreditsByStaff = [];
        $completedBeforeIso = $completedBeforeDate?->format('Y-m-d');
        foreach ($effectiveSnapshots as $yearKey => $yearSnapshot) {
            foreach ($yearSnapshot->weeks as $weekRecord) {
                $visibleWeek = $this->resolveVisibleWeek($weekRecord, $yearKey, $publishedOnly, $completedBeforeIso);
                if ($visibleWeek === null) {
                    continue;
                }

                $weeksByYearAndNumber[$yearKey][$visibleWeek->weekNumber] = $visibleWeek;
            }
            foreach ($yearSnapshot->overtimeCredits as $credit) {
                if (isset($seenCreditIds[$credit->id])) {
                    continue;
                }
                $seenCreditIds[$credit->id] = true;

                if ($credit->creditDate < $periodStartIso || $credit->creditDate > $periodEndIso) {
                    continue;
                }

                $overtimeCreditsByStaff[$credit->staffId][] = $credit;
            }
        }

        $lookupFrom = $period->startDate;
        $lookupTo = $period->endDate;
        if ($periodWeeks !== []) {
            $firstWeekMonday = $periodWeeks[0]->monday();
            $lastWeekSunday = $periodWeeks[count($periodWeeks) - 1]->sunday();
            if ($firstWeekMonday->format('Y-m-d') < $lookupFrom->format('Y-m-d')) {
                $lookupFrom = $firstWeekMonday;
            }
            if ($lastWeekSunday->format('Y-m-d') > $lookupTo->format('Y-m-d')) {
                $lookupTo = $lastWeekSunday;
            }
        }
        if ($projectUntilDate !== null) {
            $untilWeekSunday = IsoWeek::fromDate($projectUntilDate)->sunday();
            if ($untilWeekSunday->format('Y-m-d') < $lookupTo->format('Y-m-d')) {
                $lookupTo = $untilWeekSunday;
            }
        }

        /** @var array<string, array<string, TrackedDaySummary>> $trackedByStaffAndDate */
        $trackedByStaffAndDate = [];
        $shouldLoadTrackedTime = $useTrackedTime || $timeTrackingEnabled;
        if ($shouldLoadTrackedTime && $this->trackedWorkTimeProvider !== null) {
            $trackedByStaffAndDate = $this->trackedWorkTimeProvider->findConfirmedOrActiveInDateRange(
                $primarySnapshot->facilityId,
                $lookupFrom,
                $lookupTo,
            );
        }

        /** @var array<string, list<StaffSecondmentRecord>> $outgoingSecondmentsByStaff */
        $outgoingSecondmentsByStaff = [];
        /** @var array<string, array<int, array<int, WeekScheduleRecord>>> $targetWeeksByFacilityYearWeek */
        $targetWeeksByFacilityYearWeek = [];
        /** @var array<string, array<string, array<string, TrackedDaySummary>>> $targetTrackedByFacilityStaffDate */
        $targetTrackedByFacilityStaffDate = [];

        if ($this->secondmentLookup !== null) {
            $lookupFromIso = $lookupFrom->format('Y-m-d');
            $lookupToIso = $lookupTo->format('Y-m-d');
            $outgoingSecondments = $this->secondmentLookup->findActiveForSourceFacilityInRange(
                $primarySnapshot->facilityId,
                $lookupFromIso,
                $lookupToIso,
            );

            if ($outgoingSecondments !== []) {
                /** @var array<string, array{minStart: string, maxEnd: string}> $targetDateBounds */
                $targetDateBounds = [];
                foreach ($outgoingSecondments as $sec) {
                    $outgoingSecondmentsByStaff[$sec->staffId][] = $sec;
                    $clampedStart = max($sec->startDate, $lookupFromIso);
                    $clampedEnd = min($sec->endDate, $lookupToIso);
                    if (!isset($targetDateBounds[$sec->targetFacilityId])) {
                        $targetDateBounds[$sec->targetFacilityId] = [
                            'minStart' => $clampedStart,
                            'maxEnd' => $clampedEnd,
                        ];
                    } else {
                        if ($clampedStart < $targetDateBounds[$sec->targetFacilityId]['minStart']) {
                            $targetDateBounds[$sec->targetFacilityId]['minStart'] = $clampedStart;
                        }
                        if ($clampedEnd > $targetDateBounds[$sec->targetFacilityId]['maxEnd']) {
                            $targetDateBounds[$sec->targetFacilityId]['maxEnd'] = $clampedEnd;
                        }
                    }
                }

                /** @var array<int, true> $requiredIsoYears */
                $requiredIsoYears = [];
                foreach ($periodWeeks as $pw) {
                    $requiredIsoYears[$pw->year] = true;
                }
                $requiredIsoYears[IsoWeek::fromDate($period->startDate)->year] = true;
                $requiredIsoYears[IsoWeek::fromDate($period->endDate)->year] = true;

                $utc = new \DateTimeZone('UTC');
                foreach ($targetDateBounds as $targetFacIdStr => $bounds) {
                    $targetFacId = FacilityId::fromString($targetFacIdStr);
                    $minYear = (int) substr($bounds['minStart'], 0, 4);
                    $maxYear = (int) substr($bounds['maxEnd'], 0, 4);

                    if ($this->workspaceRepository !== null) {
                        foreach (array_keys($requiredIsoYears) as $isoYear) {
                            if ($isoYear < $minYear - 1 || $isoYear > $maxYear + 1) {
                                continue;
                            }
                            $targetSnap = $this->workspaceRepository->load($targetFacId, $isoYear);
                            if ($targetSnap === null) {
                                continue;
                            }
                            foreach ($targetSnap->weeks as $targetWeekRecord) {
                                $visibleTargetWeek = $this->resolveVisibleWeek($targetWeekRecord, $isoYear, $publishedOnly, $completedBeforeIso);
                                if ($visibleTargetWeek === null) {
                                    continue;
                                }
                                $targetWeeksByFacilityYearWeek[$targetFacIdStr][$isoYear][$visibleTargetWeek->weekNumber] = $visibleTargetWeek;
                            }
                        }
                    }

                    if ($shouldLoadTrackedTime && $this->trackedWorkTimeProvider !== null) {
                        $targetFromDate = new \DateTimeImmutable($bounds['minStart'].' 00:00:00', $utc);
                        $targetToDate = new \DateTimeImmutable($bounds['maxEnd'].' 00:00:00', $utc);
                        $targetTrackedByFacilityStaffDate[$targetFacIdStr] = $this->trackedWorkTimeProvider->findConfirmedOrActiveInDateRange(
                            $targetFacId,
                            $targetFromDate,
                            $targetToDate,
                        );
                    }
                }
            }
        }

        /** @var array<string, EmployeeAnnualProjection> $employeesByStaffId */
        $employeesByStaffId = [];

        $timeTrackingEnabledFromIso = $timeTrackingEnabledFrom?->format('Y-m-d');
        $todayIso = $today?->format('Y-m-d');

        foreach ($primarySnapshot->staffMembers as $staff) {
            $areaName = $staff->areaId !== null
                ? ($areasById[$staff->areaId->toString()]->name ?? null)
                : null;

            $staffIdKey = $staff->id->toString();
            $employeesByStaffId[$staffIdKey] = $this->projectEmployeeAcrossWeeks(
                staff: $staff,
                areaName: $areaName,
                periodWeeks: $periodWeeks,
                weeksByYearAndNumber: $weeksByYearAndNumber,
                breakMode: $breakMode,
                trackedDaysByDate: $trackedByStaffAndDate[$staffIdKey] ?? [],
                periodOvertimeCredits: $overtimeCreditsByStaff[$staffIdKey] ?? [],
                activeCatalog: $activeCatalog,
                activeWeeklyCalculator: $activeWeeklyCalculator,
                activeBreakCalculator: $activeBreakCalculator,
                useTrackedTimeGlobally: $useTrackedTime,
                timeTrackingEnabled: $timeTrackingEnabled || $useTrackedTime,
                timeTrackingEnabledFromIso: $timeTrackingEnabledFromIso,
                todayIso: $todayIso,
                openPastPunchDates: $openPastPunchDatesByStaff[$staffIdKey] ?? [],
                periodStartIso: $periodStartIso,
                periodEndIso: $periodEndIso,
                outgoingSecondments: $outgoingSecondmentsByStaff[$staffIdKey] ?? [],
                targetWeeksByFacilityYearWeek: $targetWeeksByFacilityYearWeek,
                targetTrackedByFacilityStaffDate: $targetTrackedByFacilityStaffDate,
            );
        }

        return new WorkspaceAnnualProjection(
            weeksInYear: count($periodWeeks),
            employeesByStaffId: $employeesByStaffId,
        );
    }

    public function resolveTimesheetRemark(
        ?string $dayNote,
        ?string $facilityDayNotice,
        ?string $override,
        ?AbsenceCodeCatalog $catalogOverride = null,
    ): string {
        if ($override !== null) {
            $trimmedOverride = trim($override);
            if ($trimmedOverride !== '') {
                if (strtolower($trimmedOverride) === 'x') {
                    return '';
                }

                return $trimmedOverride;
            }
        }

        $baseNote = ($dayNote !== null && trim($dayNote) !== '')
            ? $dayNote
            : $facilityDayNotice;

        return ($catalogOverride ?? $this->catalog)->expandLabel($baseNote);
    }

    /**
     * @param list<IsoWeek>                                                  $periodWeeks
     * @param array<int, array<int, WeekScheduleRecord>>                     $weeksByYearAndNumber
     * @param array<string, TrackedDaySummary>                               $trackedDaysByDate
     * @param list<OvertimeCreditRecord>                                     $periodOvertimeCredits
     * @param array<string, true>                                            $openPastPunchDates
     * @param list<StaffSecondmentRecord>                                    $outgoingSecondments
     * @param array<string, array<int, array<int, WeekScheduleRecord>>>      $targetWeeksByFacilityYearWeek
     * @param array<string, array<string, array<string, TrackedDaySummary>>> $targetTrackedByFacilityStaffDate
     */
    private function projectEmployeeAcrossWeeks(
        StaffMemberRecord $staff,
        ?string $areaName,
        array $periodWeeks,
        array $weeksByYearAndNumber,
        BreakCalculationMode $breakMode,
        array $trackedDaysByDate = [],
        array $periodOvertimeCredits = [],
        ?AbsenceCodeCatalog $activeCatalog = null,
        ?WeeklyBalanceCalculator $activeWeeklyCalculator = null,
        ?BreakCalculator $activeBreakCalculator = null,
        bool $useTrackedTimeGlobally = false,
        bool $timeTrackingEnabled = false,
        ?string $timeTrackingEnabledFromIso = null,
        ?string $todayIso = null,
        array $openPastPunchDates = [],
        ?string $periodStartIso = null,
        ?string $periodEndIso = null,
        array $outgoingSecondments = [],
        array $targetWeeksByFacilityYearWeek = [],
        array $targetTrackedByFacilityStaffDate = [],
    ): EmployeeAnnualProjection {
        $resolvedCatalog = $activeCatalog ?? $this->catalog;
        $resolvedWeeklyCalculator = $activeWeeklyCalculator ?? $this->weeklyCalculator;
        $resolvedBreakCalculator = $activeBreakCalculator ?? $this->breakCalculator;
        $sortedCredits = $periodOvertimeCredits;
        usort(
            $sortedCredits,
            static fn (OvertimeCreditRecord $left, OvertimeCreditRecord $right): int => [$left->creditDate, $left->grantedAt->getTimestamp(), $left->id] <=> [$right->creditDate, $right->grantedAt->getTimestamp(), $right->id],
        );

        /** @var array<string, true> $periodWeekKeys */
        $periodWeekKeys = [];
        foreach ($periodWeeks as $periodWeek) {
            $periodWeekKeys[sprintf('%04d-%02d', $periodWeek->year, $periodWeek->week)] = true;
        }

        $lastWeekSundayIso = $periodWeeks !== [] ? $periodWeeks[count($periodWeeks) - 1]->sunday()->format('Y-m-d') : null;

        /** @var array<string, int> $creditMinutesByIsoWeek */
        $creditMinutesByIsoWeek = [];
        $openingBoundaryCreditMinutes = 0;
        $trailingBoundaryCreditMinutes = 0;
        $totalOvertimeCreditMinutes = 0;
        foreach ($sortedCredits as $credit) {
            if (!$credit->isActive()) {
                continue;
            }
            $totalOvertimeCreditMinutes += $credit->minutes;
            $creditWeekKey = sprintf('%04d-%02d', $credit->isoYear(), $credit->isoWeek());
            if (isset($periodWeekKeys[$creditWeekKey])) {
                $creditMinutesByIsoWeek[$creditWeekKey] = ($creditMinutesByIsoWeek[$creditWeekKey] ?? 0) + $credit->minutes;
            } elseif ($lastWeekSundayIso !== null && $credit->creditDate > $lastWeekSundayIso) {
                $trailingBoundaryCreditMinutes += $credit->minutes;
            } else {
                $openingBoundaryCreditMinutes += $credit->minutes;
            }
        }

        $startOvertimeBalance = Minutes::fromInt($staff->overtimeCarryoverMinutes);
        $startAccounts = new RollingAccounts(
            vacationDays: round($staff->annualLeaveDays + $staff->additionalLeaveDays + $staff->carryoverLeaveDays, 2),
            azvDays: round($staff->azvDays, 2),
            regenerationDays: round($staff->regenerationDays, 2),
        );

        $runningOvertime = $startOvertimeBalance->add(Minutes::fromInt($openingBoundaryCreditMinutes));
        $runningAccounts = $startAccounts;
        $runningCounters = new AnnualCounters();
        /** @var array<string, float> $customAnnualCounters */
        $customAnnualCounters = [];
        /** @var array<string, ScheduleCodeDefinition> $customCounterTokenMap */
        $customCounterTokenMap = [];
        foreach ($resolvedCatalog->customCatalog()?->allCustomDefinitionsForHistory() ?? [] as $customDef) {
            if (!$customDef->showInAnnualSummary) {
                continue;
            }
            foreach ($customDef->allNormalizedTokens() as $tok) {
                $customCounterTokenMap[$tok] = $customDef;
            }
        }

        $totalTargetMinutes = 0;
        $totalNetMinutes = 0;

        /** @var array<string, WeeklyBalanceResult> $weeklyResults */
        $weeklyResults = [];
        /** @var array<string, ProjectedDay> $daysByIsoDate */
        $daysByIsoDate = [];

        $staffIdString = $staff->id->toString();

        foreach ($periodWeeks as $isoWeek) {
            $weekNumber = $isoWeek->week;
            $weekYear = $isoWeek->year;
            $resolvedWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($staff, $isoWeek->monday());
            $weekRecord = $weeksByYearAndNumber[$weekYear][$weekNumber] ?? null;
            $employeeRow = $this->findEmployeeWeekRow($weekRecord, $staffIdString);
            $facilityNotices = $weekRecord !== null ? $weekRecord->facilityDayNotices : [];

            /** @var list<DailyShiftEntry> $domainDays */
            $domainDays = [];
            /** @var array<int, ?DayEntryRecord> $dayRecords */
            $dayRecords = [];
            /** @var array<int, ?TrackedDaySummary> $appliedTrackedDays */
            $appliedTrackedDays = [];
            /** @var array<int, ?ShiftBlockRecord> $displayBlock1 */
            $displayBlock1 = [];
            /** @var array<int, ?ShiftBlockRecord> $displayBlock2 */
            $displayBlock2 = [];
            /** @var array<int, list<ShiftBlockRecord>> $displayAdditionalBlocks */
            $displayAdditionalBlocks = [];
            /** @var array<int, bool> $flextimeDayFlags */
            $flextimeDayFlags = [];
            /** @var array<int, bool> $unpunchedPastWorkdayFlags */
            $unpunchedPastWorkdayFlags = [];
            /** @var array<int, bool> $unpunchedFlextimeCandidateFlags */
            $unpunchedFlextimeCandidateFlags = [];

            /** @var array<int, ?string> $effectiveFacilityNotices */
            $effectiveFacilityNotices = [];
            /** @var array<int, ?TrackedDaySummary> $effectiveRawTrackedDays */
            $effectiveRawTrackedDays = [];

            for ($day = 1; $day <= 7; ++$day) {
                $date = $isoWeek->weekday($day);
                $isoDate = $date->format('Y-m-d');
                $homeDayRecord = $employeeRow?->days[$day] ?? null;
                $homeFacilityNotice = $facilityNotices[$day] ?? null;
                $homeTrackedDay = $trackedDaysByDate[$isoDate] ?? null;

                $dayRecord = $homeDayRecord;
                $facilityNotice = $homeFacilityNotice;
                $trackedDay = $homeTrackedDay;

                $activeSecondment = $this->findOutgoingSecondmentForDate($outgoingSecondments, $isoDate);
                if ($activeSecondment !== null) {
                    $targetWeekRecord = $targetWeeksByFacilityYearWeek[$activeSecondment->targetFacilityId][$weekYear][$weekNumber] ?? null;
                    $targetRow = $this->findEmployeeWeekRow($targetWeekRecord, $staffIdString);
                    $targetDayRecord = $targetRow?->days[$day] ?? null;

                    if ($targetDayRecord !== null) {
                        $dayRecord = $targetDayRecord;
                    } elseif (!$resolvedCatalog->isTrueFullDayAbsence($homeDayRecord?->dayNote)) {
                        $dayRecord = null;
                    }

                    if (!$resolvedCatalog->isFacilityFreeDay($homeFacilityNotice)) {
                        $facilityNotice = $targetWeekRecord?->facilityDayNotices[$day] ?? $homeFacilityNotice;
                    }

                    $targetTrackedDay = $targetTrackedByFacilityStaffDate[$activeSecondment->targetFacilityId][$staffIdString][$isoDate] ?? null;
                    // On seconded dates prefer target facility tracked time (never sum home + target).
                    $trackedDay = $targetTrackedDay ?? $homeTrackedDay;
                }

                $dayRecords[$day] = $dayRecord;
                $effectiveFacilityNotices[$day] = $facilityNotice;
                $effectiveRawTrackedDays[$day] = $trackedDay;
                $isActiveDay = $resolvedWeek->dailyActive[$day];
                $dayIsMinor = $resolvedWeek->dailyIsMinor[$day];
                $isFlextimeDay = $this->employmentResolver->isFlextimeDayForEmployee($staff, $dayRecord, $date);
                $flextimeDayFlags[$day] = $isFlextimeDay;
                $unpunchedPastWorkdayFlags[$day] = false;
                $unpunchedFlextimeCandidateFlags[$day] = false;

                $isAfterTrackingStart = $timeTrackingEnabledFromIso === null || $isoDate >= $timeTrackingEnabledFromIso;
                $isTrackedTimeEffectiveForDate = $useTrackedTimeGlobally && $isAfterTrackingStart;
                $shouldUseTrackedForDay = $isTrackedTimeEffectiveForDate || ($timeTrackingEnabled && $isFlextimeDay && $isAfterTrackingStart);
                if ($isActiveDay && $shouldUseTrackedForDay && $trackedDay !== null && $this->shouldApplyTrackedDay($dayRecord, $facilityNotice, $resolvedCatalog, $trackedDay)) {
                    $allTrackedBlocks = $trackedDay->allEffectiveBlocks();
                    $trackedBlock1 = $allTrackedBlocks[0];
                    $trackedBlock2 = $allTrackedBlocks[1] ?? null;
                    $trackedAdditionalBlocks = $trackedDay->additionalBlocks();

                    $appliedTrackedDays[$day] = $trackedDay;
                    $displayBlock1[$day] = $trackedBlock1;
                    $displayBlock2[$day] = $trackedBlock2;
                    $displayAdditionalBlocks[$day] = $trackedAdditionalBlocks;
                    $domainDays[] = $this->toTrackedDailyShiftEntry(
                        staff: $staff,
                        resolvedWeek: $resolvedWeek,
                        dayOfWeek: $day,
                        trackedDay: $trackedDay,
                        trackedBlock1: $trackedBlock1,
                        trackedBlock2: $trackedBlock2,
                        trackedAdditionalBlocks: $trackedAdditionalBlocks,
                        scheduleRecord: $dayRecord,
                        facilityDayNotice: $facilityNotice,
                        isMinor: $dayIsMinor,
                        hasWeeklyWorkDaysOverride: $employeeRow?->weeklyWorkDaysOverride !== null,
                    );
                } else {
                    $appliedTrackedDays[$day] = null;
                    $isWorkLikeUnstamped = $shouldUseTrackedForDay
                        && $dayRecord !== null
                        && !$resolvedCatalog->isTrueFullDayAbsence($dayRecord->dayNote)
                        && !$resolvedCatalog->isFacilityFreeDay($facilityNotice)
                        && (
                            $resolvedCatalog->classify($dayRecord->dayNote) === AbsenceCategory::FullPaid
                            || $resolvedCatalog->isWorkLikeInfoNote($dayRecord->dayNote)
                            || $this->employmentResolver->matchesExternalWorkDay($staff, $dayRecord->dayNote)
                        );

                    $isPastDay = $todayIso !== null && $isoDate < $todayIso;
                    $hasOpenPastPunch = isset($openPastPunchDates[$isoDate]);
                    $dayCategory = $resolvedCatalog->classify($dayRecord?->dayNote);
                    $hasAbsenceOrExemptCode = $resolvedCatalog->isFacilityFreeDay($facilityNotice)
                        || $resolvedCatalog->isTrueFullDayAbsence($dayRecord?->dayNote)
                        || (
                            $dayCategory !== null && (
                                $dayCategory === AbsenceCategory::FullPaid
                                || $dayCategory->isPartialPaid()
                                || $dayCategory === AbsenceCategory::NonWorkingDayTargetReduction
                                || $dayCategory === AbsenceCategory::UnpaidNoTargetReduction
                            )
                        )
                        || $resolvedCatalog->isWorkLikeInfoNote($dayRecord?->dayNote)
                        || ($dayRecord !== null && $this->employmentResolver->matchesExternalWorkDay($staff, $dayRecord->dayNote));

                    $hasPlannedBlocks = $dayRecord !== null
                        && $day <= 5
                        && (
                            $dayRecord->block1 !== null
                            || $dayRecord->block2 !== null
                            || $dayRecord->additionalBlocks !== []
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

                    $unpunchedPastWorkdayFlags[$day] = $isUnpunchedPastRegularShift;
                    $unpunchedFlextimeCandidateFlags[$day] = $isUnpunchedExpectedWorkday;

                    $suppressPlannedBlocks = $isWorkLikeUnstamped || $isUnpunchedPastRegularShift;
                    if ($suppressPlannedBlocks) {
                        $displayBlock1[$day] = null;
                        $displayBlock2[$day] = null;
                        $displayAdditionalBlocks[$day] = [];
                    } elseif (!$shouldUseTrackedForDay && $dayRecord !== null && $dayRecord->actualBlock1 !== null) {
                        $displayBlock1[$day] = $dayRecord->actualBlock1;
                        $displayBlock2[$day] = $dayRecord->actualBlock2;
                        $displayAdditionalBlocks[$day] = $dayRecord->actualAdditionalBlocks;
                    } else {
                        $displayBlock1[$day] = $dayRecord?->block1;
                        $displayBlock2[$day] = $dayRecord?->block2;
                        $displayAdditionalBlocks[$day] = $dayRecord->additionalBlocks ?? [];
                    }
                    $domainDays[] = $this->toDailyShiftEntry(
                        $staff,
                        $resolvedWeek,
                        $day,
                        $dayRecord,
                        $facilityNotice,
                        suppressPlannedWorkBlocks: $suppressPlannedBlocks,
                        hasUnpunchedExpectedWorkday: $isUnpunchedExpectedWorkday,
                        hasWeeklyWorkDaysOverride: $employeeRow?->weeklyWorkDaysOverride !== null,
                    );
                }
            }

            $baseWorkdays = ($employeeRow !== null && $employeeRow->weeklyWorkDaysOverride !== null)
                ? $employeeRow->weeklyWorkDaysOverride
                : $resolvedWeek->baseWeeklyWorkDays;

            $weekKey = sprintf('%04d-%02d', $weekYear, $weekNumber);
            $weekResult = $resolvedWeeklyCalculator->calculate(new WeeklyCalculationInput(
                baseWorkdays: $baseWorkdays,
                contractWeeklyHours: $resolvedWeek->averageWeeklyHours,
                days: $domainDays,
                isYouth: $resolvedWeek->anyMinorInWeek,
                breakMode: $breakMode,
                previousOvertimeBalance: $runningOvertime,
                previousAccounts: $runningAccounts,
                previousCounters: $runningCounters,
                overtimeCreditMinutes: $creditMinutesByIsoWeek[$weekKey] ?? 0,
            ));

            $runningOvertime = $weekResult->newOvertimeBalance;
            $runningAccounts = $weekResult->accounts;
            $runningCounters = $weekResult->annualCounters;
            $totalTargetMinutes += $weekResult->weeklyTarget->toInt();
            $totalNetMinutes += $weekResult->weeklyActual->toInt();
            $weeklyResults[$weekKey] = $weekResult;
            $reconciledDailyTargets = $this->reconcileWeeklyDailyTargets(
                weekResult: $weekResult,
                domainDays: $domainDays,
                resolvedWeek: $resolvedWeek,
                resolvedCatalog: $resolvedCatalog,
                flextimeDayFlags: $flextimeDayFlags,
            );

            for ($day = 1; $day <= 7; ++$day) {
                $index = $day - 1;
                $date = $isoWeek->weekday($day);
                $isoDate = $date->format('Y-m-d');
                $dayRecord = $dayRecords[$day];
                $domainDay = $domainDays[$index];
                $dayResult = $weekResult->dailyResults[$index];
                $facilityNotice = $effectiveFacilityNotices[$day] ?? null;

                $hasAnyEntry = $domainDay->hasAnyEntry($resolvedCatalog);
                $isFlextimeDay = $flextimeDayFlags[$day];
                $effectiveDailyTarget = $reconciledDailyTargets[$day];

                $dailyDelta = $dayResult->netTime->subtract($effectiveDailyTarget);
                $weeklyHoursReference = ($dayRecord !== null && $dayRecord->weeklyHoursOverride !== null)
                    ? $dayRecord->weeklyHoursOverride
                    : $resolvedWeek->dailyWeeklyHours[$day];

                $rawNote = $dayRecord?->dayNote;
                if ($rawNote !== null && trim($rawNote) !== '' && $customCounterTokenMap !== [] && $resolvedWeek->dailyActive[$day] && !$resolvedCatalog->isFacilityFreeDay($facilityNotice)) {
                    /** @var array<string, true> $countedDefsForDay */
                    $countedDefsForDay = [];
                    foreach ($resolvedCatalog->splitTokens($rawNote) as $rawToken) {
                        $normTok = $resolvedCatalog->normalize($rawToken);
                        if (!isset($customCounterTokenMap[$normTok])) {
                            continue;
                        }
                        $matchedCustom = $customCounterTokenMap[$normTok];
                        $defKey = $matchedCustom->normalizedCode();
                        if (isset($countedDefsForDay[$defKey])) {
                            continue;
                        }
                        $countedDefsForDay[$defKey] = true;
                        $increment = $matchedCustom->counterDelta > 0.0 ? $matchedCustom->counterDelta : 1.0;
                        $customAnnualCounters[$defKey] = round(($customAnnualCounters[$defKey] ?? 0.0) + $increment, 2);
                    }
                }
                $expandedScheduleNote = $resolvedCatalog->expandLabel($rawNote ?? $facilityNotice);
                $resolvedTimesheetRemark = $this->resolveTimesheetRemark(
                    dayNote: $rawNote,
                    facilityDayNotice: $facilityNotice,
                    override: $dayRecord?->timesheetRemarkOverride,
                    catalogOverride: $resolvedCatalog,
                );
                if ($resolvedTimesheetRemark === '' && $dayRecord !== null && $dayRecord->isFlextimeDay) {
                    $resolvedTimesheetRemark = $dayRecord->flextimeLabel !== ''
                        ? sprintf('Gleitzeit: %s', $dayRecord->flextimeLabel)
                        : 'Gleitzeit';
                }

                $appliedTracked = $appliedTrackedDays[$day];
                $rawTrackedDay = $effectiveRawTrackedDays[$day] ?? null;
                $isActiveDay = $resolvedWeek->dailyActive[$day];
                $calendarTracked = ($isActiveDay && $rawTrackedDay !== null) ? $rawTrackedDay : null;
                $flextimeLabel = $isFlextimeDay
                    ? $this->employmentResolver->resolveFlextimeLabelForDay($staff, $dayRecord, $date)
                    : null;
                $isAfterTrackingStart = $timeTrackingEnabledFromIso === null || $isoDate >= $timeTrackingEnabledFromIso;
                $shouldUseTrackedForDay = ($useTrackedTimeGlobally && $isAfterTrackingStart) || ($timeTrackingEnabled && $isFlextimeDay && $isAfterTrackingStart);
                $actualCorrectionUsed = !$shouldUseTrackedForDay && $appliedTracked === null && $dayRecord !== null && $dayRecord->actualBlock1 !== null;
                $plannedShiftLabel = $actualCorrectionUsed ? $this->formatShiftBlocksLabel($dayRecord->allPlannedBlocks()) : null;
                $isUnpunchedPastWorkday = $unpunchedPastWorkdayFlags[$day]
                    || ($unpunchedFlextimeCandidateFlags[$day] && $effectiveDailyTarget->isPositive());

                $daysByIsoDate[$isoDate] = new ProjectedDay(
                    block1: $displayBlock1[$day],
                    block2: $displayBlock2[$day],
                    rawDayNote: $rawNote,
                    facilityDayNotice: $facilityNotice,
                    timesheetRemarkOverride: $dayRecord?->timesheetRemarkOverride,
                    expandedScheduleNote: $expandedScheduleNote,
                    resolvedTimesheetRemark: $resolvedTimesheetRemark,
                    breakMinutes: $dayResult->breakTime->toInt(),
                    weeklyHoursReference: $weeklyHoursReference,
                    effectiveDailyTarget: $effectiveDailyTarget,
                    workedTime: $dayResult->workedTime,
                    netTime: $dayResult->netTime,
                    manualCorrectionTime: $dayResult->manualCorrectionTime,
                    dailyDelta: $dailyDelta,
                    hasAnyEntry: $hasAnyEntry,
                    trackedTimeUsed: $appliedTracked !== null,
                    wasRetroactivelyEdited: $appliedTracked !== null && $appliedTracked->wasRetroactivelyEdited,
                    trackedConfirmationStatus: $appliedTracked?->confirmationStatus,
                    actualCorrectionUsed: $actualCorrectionUsed,
                    plannedShiftLabel: $plannedShiftLabel,
                    actualCorrectionReason: $actualCorrectionUsed ? $dayRecord->actualCorrectionReason : null,
                    physicalPresenceLabel: $appliedTracked?->physicalPresenceLabel,
                    spontaneousOvertimeReason: $appliedTracked?->spontaneousOvertimeReason,
                    additionalBlocks: $displayAdditionalBlocks[$day],
                    employeeTimesheetNote: $dayRecord?->employeeTimesheetNote,
                    hasRemoteWork: $appliedTracked !== null && $appliedTracked->hasRemoteWork,
                    remoteWorkMinutes: $appliedTracked !== null ? $appliedTracked->remoteWorkMinutes : 0,
                    plannedBlock1: $dayRecord?->block1,
                    plannedBlock2: $dayRecord?->block2,
                    plannedAdditionalBlocks: $dayRecord->additionalBlocks ?? [],
                    trackedBlocks: $calendarTracked !== null ? $calendarTracked->allEffectiveBlocks() : [],
                    trackedBlockWorkLocations: $calendarTracked !== null ? $calendarTracked->blockWorkLocations : [],
                    trackedBreakBlocks: $calendarTracked !== null ? $calendarTracked->breakBlocks : [],
                    isFlextimeDay: $isFlextimeDay,
                    flextimeLabel: $flextimeLabel,
                    dayEvents: $dayRecord->dayEvents ?? [],
                    isActiveDay: $isActiveDay,
                    inactiveReason: $resolvedWeek->dailyInactiveReason[$day],
                    plannedDailyTargetNetMinutes: $resolvedWeek->dailyTargetNetMinutes[$day],
                    isUnpunchedPastWorkday: $isUnpunchedPastWorkday,
                    continuesNextDay: $appliedTracked !== null && $appliedTracked->continuesNextDay,
                    continuesFromPreviousDay: $appliedTracked !== null && $appliedTracked->continuesFromPreviousDay,
                );
            }
        }

        $runningOvertime = $runningOvertime->add(Minutes::fromInt($trailingBoundaryCreditMinutes));

        // Project calendar boundary days inside [periodStartIso .. periodEndIso] that belong to an
        // adjacent ISO week-year or adjacent cutoff period (e.g. 2027-01-01 Friday falls in 2026-W53,
        // or 2025-08-01 in a 31.07. Kita-Jahr). Runs for BOTH Schedule and Tracked-Time modes with
        // dailyDelta = 0 and effectiveDailyTarget = 0 so shifts/holidays/overnight spillovers display
        // cleanly without double-counting weekly balances already settled in the adjacent period.
        if ($periodStartIso !== null && $periodEndIso !== null && $periodWeeks !== []) {
            $periodStartDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $periodStartIso, new \DateTimeZone('UTC'));
            $periodEndDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $periodEndIso, new \DateTimeZone('UTC'));
            if ($periodStartDate !== false && $periodEndDate !== false) {
                /** @var list<\DateTimeImmutable> $boundaryDates */
                $boundaryDates = [];
                $firstWeekMonday = $periodWeeks[0]->monday();
                for ($cursor = $periodStartDate; $cursor < $firstWeekMonday; $cursor = $cursor->modify('+1 day')) {
                    $boundaryDates[] = $cursor;
                }
                $lastWeekSunday = $periodWeeks[count($periodWeeks) - 1]->sunday();
                for ($cursor = $lastWeekSunday->modify('+1 day'); $cursor <= $periodEndDate; $cursor = $cursor->modify('+1 day')) {
                    $boundaryDates[] = $cursor;
                }

                $dailyCalculator = new DailyWorkTimeCalculator($resolvedCatalog, $resolvedBreakCalculator);

                foreach ($boundaryDates as $boundaryDate) {
                    $isoDate = $boundaryDate->format('Y-m-d');
                    if (isset($daysByIsoDate[$isoDate])) {
                        continue;
                    }

                    $boundaryIsoWeek = IsoWeek::fromDate($boundaryDate);
                    $boundaryDayOfWeek = (int) $boundaryDate->format('N');
                    $resolvedBoundaryWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($staff, $boundaryIsoWeek->monday());
                    $isActiveDay = $resolvedBoundaryWeek->dailyActive[$boundaryDayOfWeek];

                    $boundaryWeekRecord = $weeksByYearAndNumber[$boundaryIsoWeek->year][$boundaryIsoWeek->week] ?? null;
                    $boundaryRow = $this->findEmployeeWeekRow($boundaryWeekRecord, $staffIdString);
                    $homeDayRecord = $boundaryRow?->days[$boundaryDayOfWeek] ?? null;
                    $homeFacilityNotice = $boundaryWeekRecord?->facilityDayNotices[$boundaryDayOfWeek] ?? null;
                    $dayRecord = $homeDayRecord;
                    $facilityNotice = $homeFacilityNotice;
                    $trackedDay = $trackedDaysByDate[$isoDate] ?? null;

                    $boundarySecondment = $this->findOutgoingSecondmentForDate($outgoingSecondments, $isoDate);
                    if ($boundarySecondment !== null) {
                        $targetBoundaryWeek = $targetWeeksByFacilityYearWeek[$boundarySecondment->targetFacilityId][$boundaryIsoWeek->year][$boundaryIsoWeek->week] ?? null;
                        $targetBoundaryRow = $this->findEmployeeWeekRow($targetBoundaryWeek, $staffIdString);
                        $targetBoundaryDay = $targetBoundaryRow?->days[$boundaryDayOfWeek] ?? null;

                        if ($targetBoundaryDay !== null) {
                            $dayRecord = $targetBoundaryDay;
                        } elseif (!$resolvedCatalog->isTrueFullDayAbsence($homeDayRecord?->dayNote)) {
                            $dayRecord = null;
                        }

                        if (!$resolvedCatalog->isFacilityFreeDay($homeFacilityNotice)) {
                            $facilityNotice = $targetBoundaryWeek?->facilityDayNotices[$boundaryDayOfWeek] ?? $homeFacilityNotice;
                        }

                        $targetBoundaryTracked = $targetTrackedByFacilityStaffDate[$boundarySecondment->targetFacilityId][$staffIdString][$isoDate] ?? null;
                        $trackedDay = $targetBoundaryTracked ?? $trackedDay;
                    }

                    if (!$isActiveDay) {
                        $daysByIsoDate[$isoDate] = new ProjectedDay(
                            block1: null,
                            block2: null,
                            rawDayNote: $dayRecord?->dayNote,
                            facilityDayNotice: $facilityNotice,
                            timesheetRemarkOverride: $dayRecord?->timesheetRemarkOverride,
                            expandedScheduleNote: '',
                            resolvedTimesheetRemark: $resolvedBoundaryWeek->dailyInactiveReason[$boundaryDayOfWeek] ?? 'Nicht beschaeftigt',
                            breakMinutes: 0,
                            weeklyHoursReference: 0.0,
                            effectiveDailyTarget: Minutes::zero(),
                            workedTime: Minutes::zero(),
                            netTime: Minutes::zero(),
                            manualCorrectionTime: Minutes::zero(),
                            dailyDelta: Minutes::zero(),
                            hasAnyEntry: false,
                            isActiveDay: false,
                            inactiveReason: $resolvedBoundaryWeek->dailyInactiveReason[$boundaryDayOfWeek],
                            plannedDailyTargetNetMinutes: 0,
                            isAdjacentPeriodBoundaryDay: true,
                        );
                        continue;
                    }

                    $isFlextimeDay = $this->employmentResolver->isFlextimeDayForEmployee($staff, $dayRecord, $boundaryDate);
                    $isAfterTrackingStart = $timeTrackingEnabledFromIso === null || $isoDate >= $timeTrackingEnabledFromIso;
                    $isTrackedTimeEffectiveForDate = $useTrackedTimeGlobally && $isAfterTrackingStart;
                    $shouldUseTrackedForDay = $isTrackedTimeEffectiveForDate || ($timeTrackingEnabled && $isFlextimeDay && $isAfterTrackingStart);
                    $dayIsMinor = $resolvedBoundaryWeek->dailyIsMinor[$boundaryDayOfWeek];
                    $rawBoundaryTarget = ($boundaryDayOfWeek <= 5 || $resolvedBoundaryWeek->dailyTargetNetMinutes[$boundaryDayOfWeek] > 0)
                        ? Minutes::fromInt($resolvedBoundaryWeek->dailyTargetNetMinutes[$boundaryDayOfWeek])
                        : Minutes::zero();
                    $boundaryInfoNote = sprintf('Saldo in %s beruecksichtigt', $boundaryIsoWeek->format());

                    $rawNote = $dayRecord?->dayNote;
                    $baseRemark = $this->resolveTimesheetRemark(
                        dayNote: $rawNote,
                        facilityDayNotice: $facilityNotice,
                        override: $dayRecord?->timesheetRemarkOverride,
                        catalogOverride: $resolvedCatalog,
                    );
                    $resolvedTimesheetRemark = $baseRemark !== ''
                        ? sprintf('%s (%s)', $baseRemark, $boundaryInfoNote)
                        : $boundaryInfoNote;

                    if ($shouldUseTrackedForDay && $trackedDay !== null && $this->shouldApplyTrackedDay($dayRecord, $facilityNotice, $resolvedCatalog, $trackedDay)) {
                        $allTrackedBlocks = $trackedDay->allEffectiveBlocks();
                        $trackedBlock1 = $allTrackedBlocks[0];
                        $trackedBlock2 = $allTrackedBlocks[1] ?? null;
                        $trackedAdditionalBlocks = $trackedDay->additionalBlocks();

                        $domainEntry = $this->toTrackedDailyShiftEntry(
                            staff: $staff,
                            resolvedWeek: $resolvedBoundaryWeek,
                            dayOfWeek: $boundaryDayOfWeek,
                            trackedDay: $trackedDay,
                            trackedBlock1: $trackedBlock1,
                            trackedBlock2: $trackedBlock2,
                            trackedAdditionalBlocks: $trackedAdditionalBlocks,
                            scheduleRecord: $dayRecord,
                            facilityDayNotice: $facilityNotice,
                            isMinor: $dayIsMinor,
                            hasWeeklyWorkDaysOverride: $boundaryRow?->weeklyWorkDaysOverride !== null,
                        );

                        $dayResult = $dailyCalculator->calculate(
                            entry: $domainEntry,
                            dailyTarget: $rawBoundaryTarget,
                            isYouth: $dayIsMinor,
                            breakMode: $breakMode,
                        );

                        $daysByIsoDate[$isoDate] = new ProjectedDay(
                            block1: $trackedBlock1,
                            block2: $trackedBlock2,
                            rawDayNote: $rawNote,
                            facilityDayNotice: $facilityNotice,
                            timesheetRemarkOverride: $dayRecord?->timesheetRemarkOverride,
                            expandedScheduleNote: $resolvedCatalog->expandLabel($rawNote ?? $facilityNotice),
                            resolvedTimesheetRemark: $resolvedTimesheetRemark,
                            breakMinutes: $dayResult->breakTime->toInt(),
                            weeklyHoursReference: $resolvedBoundaryWeek->dailyContracts[$boundaryDayOfWeek]->weeklyHours,
                            effectiveDailyTarget: Minutes::zero(),
                            workedTime: $dayResult->workedTime,
                            netTime: $dayResult->netTime,
                            manualCorrectionTime: $dayResult->manualCorrectionTime,
                            dailyDelta: Minutes::zero(),
                            hasAnyEntry: true,
                            trackedTimeUsed: true,
                            wasRetroactivelyEdited: $trackedDay->wasRetroactivelyEdited,
                            trackedConfirmationStatus: $trackedDay->confirmationStatus,
                            physicalPresenceLabel: $trackedDay->physicalPresenceLabel,
                            spontaneousOvertimeReason: $trackedDay->spontaneousOvertimeReason,
                            additionalBlocks: $trackedAdditionalBlocks,
                            employeeTimesheetNote: $dayRecord?->employeeTimesheetNote,
                            hasRemoteWork: $trackedDay->hasRemoteWork,
                            remoteWorkMinutes: $trackedDay->remoteWorkMinutes,
                            plannedBlock1: $dayRecord?->block1,
                            plannedBlock2: $dayRecord?->block2,
                            plannedAdditionalBlocks: $dayRecord->additionalBlocks ?? [],
                            trackedBlocks: $allTrackedBlocks,
                            trackedBlockWorkLocations: $trackedDay->blockWorkLocations,
                            trackedBreakBlocks: $trackedDay->breakBlocks,
                            isFlextimeDay: $isFlextimeDay,
                            flextimeLabel: $isFlextimeDay ? $this->employmentResolver->resolveFlextimeLabelForDay($staff, $dayRecord, $boundaryDate) : null,
                            dayEvents: $dayRecord->dayEvents ?? [],
                            isActiveDay: true,
                            inactiveReason: null,
                            plannedDailyTargetNetMinutes: $resolvedBoundaryWeek->dailyTargetNetMinutes[$boundaryDayOfWeek],
                            isUnpunchedPastWorkday: false,
                            continuesNextDay: $trackedDay->continuesNextDay,
                            continuesFromPreviousDay: $trackedDay->continuesFromPreviousDay,
                            isAdjacentPeriodBoundaryDay: true,
                        );
                        continue;
                    }

                    $suppressPlannedBlocks = $shouldUseTrackedForDay
                        && $dayRecord !== null
                        && !$resolvedCatalog->isTrueFullDayAbsence($dayRecord->dayNote)
                        && !$resolvedCatalog->isFacilityFreeDay($facilityNotice)
                        && (
                            $resolvedCatalog->classify($dayRecord->dayNote) === AbsenceCategory::FullPaid
                            || $resolvedCatalog->isWorkLikeInfoNote($dayRecord->dayNote)
                            || $this->employmentResolver->matchesExternalWorkDay($staff, $dayRecord->dayNote)
                        );
                    $actualCorrectionUsed = !$shouldUseTrackedForDay && $dayRecord !== null && $dayRecord->actualBlock1 !== null;
                    if ($suppressPlannedBlocks) {
                        $b1 = null;
                        $b2 = null;
                        $extraBlocks = [];
                    } elseif ($actualCorrectionUsed) {
                        $b1 = $dayRecord->actualBlock1;
                        $b2 = $dayRecord->actualBlock2;
                        $extraBlocks = $dayRecord->actualAdditionalBlocks;
                    } else {
                        $b1 = $dayRecord?->block1;
                        $b2 = $dayRecord?->block2;
                        $extraBlocks = $dayRecord->additionalBlocks ?? [];
                    }

                    $domainEntry = $this->toDailyShiftEntry(
                        $staff,
                        $resolvedBoundaryWeek,
                        $boundaryDayOfWeek,
                        $dayRecord,
                        $facilityNotice,
                        suppressPlannedWorkBlocks: $suppressPlannedBlocks,
                    );
                    $hasAnyEntry = $domainEntry->hasAnyEntry($resolvedCatalog);

                    // Keep completely empty weekend boundary days unprojected so they render as blank weekends.
                    if ($boundaryDayOfWeek >= 6 && !$hasAnyEntry && $facilityNotice === null && $dayRecord === null && $trackedDay === null) {
                        continue;
                    }

                    $dayResult = $dailyCalculator->calculate(
                        entry: $domainEntry,
                        dailyTarget: $rawBoundaryTarget,
                        isYouth: $dayIsMinor,
                        breakMode: $breakMode,
                    );

                    $daysByIsoDate[$isoDate] = new ProjectedDay(
                        block1: $b1,
                        block2: $b2,
                        rawDayNote: $rawNote,
                        facilityDayNotice: $facilityNotice,
                        timesheetRemarkOverride: $dayRecord?->timesheetRemarkOverride,
                        expandedScheduleNote: $resolvedCatalog->expandLabel($rawNote ?? $facilityNotice),
                        resolvedTimesheetRemark: $resolvedTimesheetRemark,
                        breakMinutes: $dayResult->breakTime->toInt(),
                        weeklyHoursReference: ($dayRecord !== null && $dayRecord->weeklyHoursOverride !== null)
                            ? $dayRecord->weeklyHoursOverride
                            : $resolvedBoundaryWeek->dailyWeeklyHours[$boundaryDayOfWeek],
                        effectiveDailyTarget: Minutes::zero(),
                        workedTime: $dayResult->workedTime,
                        netTime: $dayResult->netTime,
                        manualCorrectionTime: $dayResult->manualCorrectionTime,
                        dailyDelta: Minutes::zero(),
                        hasAnyEntry: $hasAnyEntry,
                        trackedTimeUsed: false,
                        actualCorrectionUsed: $actualCorrectionUsed,
                        plannedShiftLabel: $actualCorrectionUsed ? $this->formatShiftBlocksLabel($dayRecord->allPlannedBlocks()) : null,
                        actualCorrectionReason: $actualCorrectionUsed ? $dayRecord->actualCorrectionReason : null,
                        additionalBlocks: $extraBlocks,
                        employeeTimesheetNote: $dayRecord?->employeeTimesheetNote,
                        plannedBlock1: $dayRecord?->block1,
                        plannedBlock2: $dayRecord?->block2,
                        plannedAdditionalBlocks: $dayRecord->additionalBlocks ?? [],
                        trackedBlocks: $trackedDay !== null ? $trackedDay->allEffectiveBlocks() : [],
                        trackedBlockWorkLocations: $trackedDay !== null ? $trackedDay->blockWorkLocations : [],
                        trackedBreakBlocks: $trackedDay !== null ? $trackedDay->breakBlocks : [],
                        isFlextimeDay: $isFlextimeDay,
                        flextimeLabel: $isFlextimeDay ? $this->employmentResolver->resolveFlextimeLabelForDay($staff, $dayRecord, $boundaryDate) : null,
                        dayEvents: $dayRecord->dayEvents ?? [],
                        isActiveDay: true,
                        inactiveReason: null,
                        plannedDailyTargetNetMinutes: $resolvedBoundaryWeek->dailyTargetNetMinutes[$boundaryDayOfWeek],
                        isUnpunchedPastWorkday: false,
                        isAdjacentPeriodBoundaryDay: true,
                    );
                }
            }
        }

        ksort($daysByIsoDate);

        return new EmployeeAnnualProjection(
            staff: $staff,
            areaName: $areaName,
            daysByIsoDate: $daysByIsoDate,
            weeklyResults: $weeklyResults,
            totalTargetTime: Minutes::fromInt($totalTargetMinutes),
            totalNetTime: Minutes::fromInt($totalNetMinutes),
            startOvertimeBalance: $startOvertimeBalance,
            endOvertimeBalance: $runningOvertime,
            startAccounts: $startAccounts,
            endAccounts: $runningAccounts,
            annualCounters: $runningCounters,
            totalOvertimeCreditTime: Minutes::fromInt($totalOvertimeCreditMinutes),
            overtimeCredits: $sortedCredits,
            customAnnualCounters: $customAnnualCounters,
        );
    }

    /**
     * Reconciles per-day target minutes within one ISO week so that the sum of daily targets
     * equals WeeklyBalanceResult::$weeklyTarget exactly (handling part-time extra days and
     * unlogged full-time/time-only weekdays).
     *
     * @param list<DailyShiftEntry> $domainDays
     * @param array<int, bool>      $flextimeDayFlags
     *
     * @return array<int, Minutes>
     */
    private function reconcileWeeklyDailyTargets(
        WeeklyBalanceResult $weekResult,
        array $domainDays,
        ResolvedWeekContract $resolvedWeek,
        AbsenceCodeCatalog $resolvedCatalog,
        array $flextimeDayFlags,
    ): array {
        /** @var array<int, Minutes> $targets */
        $targets = [];
        for ($day = 1; $day <= 7; ++$day) {
            $targets[$day] = Minutes::zero();
        }

        if ($weekResult->isEmptyWeek) {
            return $targets;
        }

        $remainingTarget = $weekResult->weeklyTarget->toInt();
        if ($remainingTarget <= 0) {
            return $targets;
        }

        /** @var list<int> $eligibleWithEntry */
        $eligibleWithEntry = [];
        /** @var list<int> $eligibleUnlogged */
        $eligibleUnlogged = [];
        /** @var array<int, int> $rawTargets */
        $rawTargets = [];

        for ($day = 1; $day <= 7; ++$day) {
            $index = $day - 1;
            $isTargetReduction = $weekResult->dailyResults[$index]->absenceCategory === AbsenceCategory::NonWorkingDayTargetReduction;
            if (!$resolvedWeek->dailyActive[$day] || $isTargetReduction) {
                continue;
            }
            if ($day >= 6 && $weekResult->dailyTargets[$index]->isZero()) {
                continue;
            }

            $rawTargets[$day] = $weekResult->dailyTargets[$index]->toInt();
            if ($domainDays[$index]->hasAnyEntry($resolvedCatalog) || $flextimeDayFlags[$day]) {
                $eligibleWithEntry[] = $day;
            } else {
                $eligibleUnlogged[] = $day;
            }
        }

        foreach ($eligibleWithEntry as $day) {
            if ($remainingTarget <= 0) {
                break;
            }
            $alloc = min($rawTargets[$day], $remainingTarget);
            $targets[$day] = Minutes::fromInt($alloc);
            $remainingTarget -= $alloc;
        }

        foreach ($eligibleUnlogged as $day) {
            if ($remainingTarget <= 0) {
                break;
            }
            $alloc = min($rawTargets[$day], $remainingTarget);
            $targets[$day] = Minutes::fromInt($alloc);
            $remainingTarget -= $alloc;
        }

        if ($remainingTarget > 0) {
            $fallbackDays = $eligibleWithEntry !== [] ? $eligibleWithEntry : $eligibleUnlogged;
            if ($fallbackDays !== []) {
                $lastDay = $fallbackDays[count($fallbackDays) - 1];
                $targets[$lastDay] = Minutes::fromInt($targets[$lastDay]->toInt() + $remainingTarget);
            }
        }

        return $targets;
    }

    private function resolveVisibleWeek(
        WeekScheduleRecord $weekRecord,
        int $isoYear,
        bool $publishedOnly,
        ?string $completedBeforeIso,
    ): ?WeekScheduleRecord {
        if ($publishedOnly) {
            return $weekRecord->publishedAsWeekRecord();
        }

        if ($completedBeforeIso !== null && $weekRecord->isPublished()) {
            $weekEndIso = (new IsoWeek($isoYear, $weekRecord->weekNumber))->sunday()->format('Y-m-d');
            if ($weekEndIso < $completedBeforeIso) {
                return $weekRecord->publishedAsWeekRecord();
            }
        }

        return $weekRecord;
    }

    /**
     * @param list<StaffSecondmentRecord> $outgoingSecondments
     */
    private function findOutgoingSecondmentForDate(array $outgoingSecondments, string $isoDate): ?StaffSecondmentRecord
    {
        foreach ($outgoingSecondments as $sec) {
            if ($sec->coversDate($isoDate)) {
                return $sec;
            }
        }

        return null;
    }

    private function findEmployeeWeekRow(?WeekScheduleRecord $weekRecord, string $staffIdString): ?EmployeeWeekRecord
    {
        if ($weekRecord === null) {
            return null;
        }

        foreach ($weekRecord->employeeRows as $row) {
            if ($row->staffId->toString() === $staffIdString) {
                return $row;
            }
        }

        return null;
    }

    private function toDailyShiftEntry(
        StaffMemberRecord $staff,
        ResolvedWeekContract $resolvedWeek,
        int $dayOfWeek,
        ?DayEntryRecord $record,
        ?string $facilityDayNotice,
        bool $suppressPlannedWorkBlocks = false,
        bool $hasUnpunchedExpectedWorkday = false,
        bool $hasWeeklyWorkDaysOverride = false,
    ): DailyShiftEntry {
        $isActiveDay = $resolvedWeek->dailyActive[$dayOfWeek];
        $dayIsMinor = $resolvedWeek->dailyIsMinor[$dayOfWeek];
        $phaseWeeklyHours = $isActiveDay ? $resolvedWeek->dailyContracts[$dayOfWeek]->weeklyHours : 0.0;
        $phaseWeeklyWorkDays = ($isActiveDay && !$hasWeeklyWorkDaysOverride)
            ? $resolvedWeek->dailyContracts[$dayOfWeek]->weeklyWorkDays
            : null;
        $customDailyTarget = (
            $isActiveDay
            && $record?->weeklyHoursOverride === null
            && $resolvedWeek->dailyContracts[$dayOfWeek]->distributionMode === DailyDistributionMode::CustomFixed
        ) ? Minutes::fromInt($resolvedWeek->dailyTargetNetMinutes[$dayOfWeek]) : null;

        if ($record === null) {
            return new DailyShiftEntry(
                facilityDayInfo: $facilityDayNotice,
                isYouthOverride: $dayIsMinor,
                isInactiveDay: !$isActiveDay,
                phaseWeeklyHours: $phaseWeeklyHours,
                customDailyTarget: $customDailyTarget,
                hasUnstampedScheduledShift: $hasUnpunchedExpectedWorkday,
                phaseWeeklyWorkDays: $phaseWeeklyWorkDays,
            );
        }

        $hasPlannedBlocks = $dayOfWeek <= 5 && (
            $record->block1 !== null
            || $record->block2 !== null
            || $record->additionalBlocks !== []
        );

        $firstBlock = $suppressPlannedWorkBlocks ? null : $this->toTimeRange($record->block1);
        $secondBlock = $suppressPlannedWorkBlocks ? null : $this->toTimeRange($record->block2);
        $additionalRanges = $suppressPlannedWorkBlocks ? [] : $this->toTimeRanges($record->additionalBlocks);
        $actualFirst = $suppressPlannedWorkBlocks ? null : $this->toTimeRange($record->actualBlock1);
        $actualSecond = $actualFirst !== null ? $this->toTimeRange($record->actualBlock2) : null;
        $actualAdditionalRanges = $actualFirst !== null ? $this->toTimeRanges($record->actualAdditionalBlocks) : [];
        $actualBreak = ($actualFirst !== null && $record->actualBreakCorrectionMinutes !== null)
            ? Minutes::fromInt($record->actualBreakCorrectionMinutes)
            : null;
        $isExternal = $isActiveDay && $this->employmentResolver->matchesExternalWorkDay($staff, $record->dayNote);
        $externalDuration = ($isExternal && $staff->nonFacilityDayRule?->externalWorkHours !== null)
            ? Minutes::fromDecimalHours($staff->nonFacilityDayRule->externalWorkHours)
            : null;

        return new DailyShiftEntry(
            firstBlock: $firstBlock,
            secondBlock: $secondBlock,
            note: $record->dayNote,
            facilityDayInfo: $facilityDayNotice,
            manualBreakCorrection: Minutes::fromInt($record->manualBreakCorrectionMinutes),
            manualOvertimeCorrectionDecimalHours: $record->manualOvertimeCorrectionDecimal,
            manualOvertimeCorrectionTime: Minutes::fromInt($record->manualOvertimeCorrectionMinutes),
            overrideWeeklyTargetHours: $record->weeklyHoursOverride,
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
            hasUnstampedScheduledShift: ($suppressPlannedWorkBlocks && $hasPlannedBlocks) || $hasUnpunchedExpectedWorkday,
            phaseWeeklyWorkDays: $phaseWeeklyWorkDays,
        );
    }

    /**
     * @param list<ShiftBlockRecord> $blocks
     */
    private function formatShiftBlocksLabel(array $blocks): ?string
    {
        if ($blocks === []) {
            return null;
        }

        $parts = [];
        foreach ($blocks as $block) {
            $parts[] = sprintf(
                '%02d:%02d-%02d:%02d',
                $block->startHour,
                $block->startMinute,
                $block->endHour,
                $block->endMinute,
            );
        }

        return implode(', ', $parts);
    }

    private function shouldApplyTrackedDay(
        ?DayEntryRecord $scheduleRecord,
        ?string $facilityDayNotice,
        ?AbsenceCodeCatalog $catalogOverride = null,
        ?TrackedDaySummary $trackedDay = null,
    ): bool {
        $catalog = $catalogOverride ?? $this->catalog;
        if ($catalog->isFacilityFreeDay($facilityDayNotice)) {
            return $trackedDay !== null && $trackedDay->continuesFromPreviousDay;
        }

        return !$catalog->isTrueFullDayAbsence($scheduleRecord?->dayNote);
    }

    /**
     * @param list<ShiftBlockRecord> $trackedAdditionalBlocks
     */
    private function toTrackedDailyShiftEntry(
        StaffMemberRecord $staff,
        ResolvedWeekContract $resolvedWeek,
        int $dayOfWeek,
        TrackedDaySummary $trackedDay,
        ShiftBlockRecord $trackedBlock1,
        ?ShiftBlockRecord $trackedBlock2,
        array $trackedAdditionalBlocks,
        ?DayEntryRecord $scheduleRecord,
        ?string $facilityDayNotice,
        bool $isMinor,
        bool $hasWeeklyWorkDaysOverride = false,
    ): DailyShiftEntry {
        $firstRange = $this->toTimeRange($trackedBlock1);
        $secondRange = $this->toTimeRange($trackedBlock2);
        $additionalRanges = $this->toTimeRanges($trackedAdditionalBlocks);

        $isActiveDay = $resolvedWeek->dailyActive[$dayOfWeek];
        $phaseWeeklyHours = $isActiveDay ? $resolvedWeek->dailyContracts[$dayOfWeek]->weeklyHours : 0.0;
        $phaseWeeklyWorkDays = ($isActiveDay && !$hasWeeklyWorkDaysOverride)
            ? $resolvedWeek->dailyContracts[$dayOfWeek]->weeklyWorkDays
            : null;
        $customDailyTarget = (
            $isActiveDay
            && $scheduleRecord?->weeklyHoursOverride === null
            && $resolvedWeek->dailyContracts[$dayOfWeek]->distributionMode === DailyDistributionMode::CustomFixed
        ) ? Minutes::fromInt($resolvedWeek->dailyTargetNetMinutes[$dayOfWeek]) : null;
        $isExternal = $isActiveDay && $this->employmentResolver->matchesExternalWorkDay($staff, $scheduleRecord?->dayNote);
        $externalDuration = ($isExternal && $staff->nonFacilityDayRule?->externalWorkHours !== null)
            ? Minutes::fromDecimalHours($staff->nonFacilityDayRule->externalWorkHours)
            : null;

        return new DailyShiftEntry(
            firstBlock: $firstRange,
            secondBlock: $secondRange,
            note: $scheduleRecord?->dayNote,
            facilityDayInfo: $facilityDayNotice,
            manualBreakCorrection: Minutes::zero(),
            manualOvertimeCorrectionDecimalHours: $scheduleRecord->manualOvertimeCorrectionDecimal ?? 0.0,
            manualOvertimeCorrectionTime: Minutes::fromInt($scheduleRecord->manualOvertimeCorrectionMinutes ?? 0),
            overrideWeeklyTargetHours: $scheduleRecord?->weeklyHoursOverride,
            isYouthOverride: $isMinor,
            isInactiveDay: !$isActiveDay,
            isExternalWorkDay: $isExternal,
            externalWorkDayDuration: $externalDuration,
            phaseWeeklyHours: $phaseWeeklyHours,
            customDailyTarget: $customDailyTarget,
            additionalBlocks: $additionalRanges,
            isTrackedWorkTime: true,
            trackedGrossMinutesOverride: $trackedDay->resolvedGrossMinutes(),
            trackedBreakMinutesOverride: $trackedDay->effectiveBreakMinutes,
            phaseWeeklyWorkDays: $phaseWeeklyWorkDays,
        );
    }

    /**
     * @param list<ShiftBlockRecord> $blocks
     *
     * @return list<TimeRange>
     */
    private function toTimeRanges(array $blocks): array
    {
        $ranges = [];
        foreach ($blocks as $block) {
            $range = $this->toTimeRange($block);
            if ($range !== null) {
                $ranges[] = $range;
            }
        }

        return $ranges;
    }

    private function toTimeRange(?ShiftBlockRecord $block): ?TimeRange
    {
        if ($block === null) {
            return null;
        }

        $start = new TimeOfDay($block->startHour, $block->startMinute);
        if ($block->endHour === 24 && $block->endMinute === 0) {
            return TimeRange::untilMidnight($start);
        }

        return new TimeRange(
            $start,
            new TimeOfDay($block->endHour, $block->endMinute),
        );
    }

    private function resolveBreakMode(BreakCalculationSetting $setting): BreakCalculationMode
    {
        return match ($setting) {
            BreakCalculationSetting::MinuteExact => BreakCalculationMode::MinuteExact,
            BreakCalculationSetting::FullDeduction => BreakCalculationMode::FullDeduction,
        };
    }
}
