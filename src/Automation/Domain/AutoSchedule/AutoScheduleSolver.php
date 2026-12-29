<?php

declare(strict_types=1);

namespace App\Automation\Domain\AutoSchedule;

use App\Automation\Domain\ApplyConflictMode;
use App\Automation\Domain\CoverageIntervalSplitter;
use App\Automation\Domain\Rules\EffectiveEmployeeRulesResolver;
use App\Automation\Domain\Rules\ResolvedEmployeeRules;
use App\Automation\Domain\Rules\RollingShiftCountEvaluator;
use App\Automation\Domain\StaffingCoverageEvaluator;
use App\Contracts\Automation\AutoPlanningMode;
use App\Contracts\Automation\CoverageStatus;
use App\Contracts\Automation\DayRuleCoverageFinding;
use App\Contracts\Automation\StaffingCoverageEvaluatorInterface;
use App\Contracts\Automation\WeekCoverageReport;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DailyDistributionMode;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EmployeeSchedulingProfileRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\FairnessLimitRuleRecord;
use App\Contracts\Workspace\FairnessLimitTargetMode;
use App\Contracts\Workspace\FairnessPolicyRecord;
use App\Contracts\Workspace\NonFacilityDayKind;
use App\Contracts\Workspace\NonFacilityDayMode;
use App\Contracts\Workspace\PlanningCellState;
use App\Contracts\Workspace\ResolvedWeekContract;
use App\Contracts\Workspace\RollingRotationRecord;
use App\Contracts\Workspace\RulePriority;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\ShiftTypeRecord;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffingRuleScopeMode;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\AbsenceCategory;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\BreakCalculator;

final readonly class AutoScheduleSolver
{
    private const int MINUTES_PER_DAY = 1440;
    private const int START_TIME_STEP_MINUTES = 15;
    private const int DEFAULT_MAIN_OPENING_MINUTES = 450; // 07:30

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

    private CoverageIntervalSplitter $intervalSplitter;
    private BreakCalculator $breakCalculator;

    public function __construct(
        private DailyShiftDurationCalculator $durationCalculator = new DailyShiftDurationCalculator(),
        private StaffingCoverageEvaluatorInterface $coverageEvaluator = new StaffingCoverageEvaluator(),
        private AbsenceCodeCatalog $absenceCatalog = new AbsenceCodeCatalog(),
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
        ?CoverageIntervalSplitter $intervalSplitter = null,
        private EffectiveEmployeeRulesResolver $employeeRulesResolver = new EffectiveEmployeeRulesResolver(),
        private RollingRosterResolver $rollingRosterResolver = new RollingRosterResolver(),
    ) {
        $this->intervalSplitter = $intervalSplitter ?? new CoverageIntervalSplitter($absenceCatalog, $employmentResolver);
        $this->breakCalculator = new BreakCalculator($absenceCatalog);
    }

    public function solve(AutoScheduleRequest $request): AutoScheduleDraftResult
    {
        $snapshot = $request->snapshot;
        $this->assertValidWeekRange($snapshot->planningYear, $request->fromWeek, $request->toWeek);

        $config = $snapshot->automationConfig ?? AutomationConfigRecord::withDefaultShiftTypes();
        $policy = $config->effectiveFairnessPolicy();
        $breakMode = BreakCalculationMode::from($snapshot->breakCalculationSetting->value);

        $activeStaff = $this->sortedActiveStaff($snapshot->staffMembers);
        $areaNamesById = [];
        foreach ($snapshot->areas as $area) {
            $areaNamesById[$area->id->toString()] = $area->name;
        }

        $rawActiveRules = array_values(array_filter(
            $config->staffingRules,
            static fn (StaffingRuleRecord $rule): bool => $rule->isActive,
        ));
        usort($rawActiveRules, static fn (StaffingRuleRecord $a, StaffingRuleRecord $b): int => $a->id <=> $b->id);
        $activeRules = $this->expandEachAreaRules($rawActiveRules, $snapshot->areas);

        $earlyShiftType = $this->resolveShiftType($config, $policy->earlyShiftTypeCode, ['fd', 'fruehdienst']);
        $lateShiftType = $this->resolveShiftType($config, $policy->lateShiftTypeCode, ['sd', 'spaetdienst']);
        $lateGapShiftType = $this->resolveShiftType($config, $policy->lateGapShiftTypeCode, ['ss', 'spaetschicht']);

        [$earlyRules, $lateRules, $lateGapRules] = $this->classifyBoundaryRules(
            $activeRules,
            $earlyShiftType,
            $lateShiftType,
            $lateGapShiftType,
        );

        [$facilityEarliestMinutes, $facilityLatestMinutes] = $this->resolveFacilityBounds($activeRules, $config->shiftTypes);

        $templatesById = [];
        foreach ($request->ruleTemplates as $ruleTemplate) {
            $templatesById[$ruleTemplate->id] = $ruleTemplate;
        }
        $shiftTypesById = [];
        foreach ($config->shiftTypes as $shiftType) {
            $shiftTypesById[$shiftType->id] = $shiftType;
        }

        /** @var array<string, EmployeeSchedulingProfileRecord> $profilesByStaff */
        $profilesByStaff = [];
        /** @var array<string, ResolvedEmployeeRules> $resolvedRulesByStaff */
        $resolvedRulesByStaff = [];
        foreach ($activeStaff as $staff) {
            $staffKey = $staff->id->toString();
            $defaultProfile = EmployeeSchedulingProfileRecord::defaultFor(
                staff: $staff,
                earliestStartHour: intdiv($facilityEarliestMinutes, 60),
                earliestStartMinute: $facilityEarliestMinutes % 60,
                latestEndHour: intdiv($facilityLatestMinutes, 60),
                latestEndMinute: $facilityLatestMinutes % 60,
            );
            $directProfile = $config->findEmployeeProfile($staff->id) ?? $defaultProfile;
            $resolved = $this->employeeRulesResolver->resolve(
                directProfile: $directProfile,
                templatesById: $templatesById,
                shiftTypesById: $shiftTypesById,
                defaultProfile: $defaultProfile,
            );
            $resolvedRulesByStaff[$staffKey] = $resolved;
            $profilesByStaff[$staffKey] = $resolved->effectiveProfile;
        }

        /** @var array<int, WeekScheduleRecord> $weeksByNumber */
        $weeksByNumber = [];
        foreach ($snapshot->weeks as $week) {
            $weeksByNumber[$week->weekNumber] = $week;
        }

        [$lateWindowStart, $lateWindowEnd] = $this->resolveLateWindow($lateRules, $lateShiftType);
        $earlyWindow = $this->resolvePhaseWindow($earlyRules, $earlyShiftType);
        $lateGapWindow = $this->resolvePhaseWindow($lateGapRules, $lateGapShiftType);

        $weeksByYear = $request->priorYearWeeks;
        $weeksByYear[$snapshot->planningYear] = $weeksByNumber;
        $rollingEvaluator = RollingShiftCountEvaluator::fromWeeksByYear(
            weeksByYear: $weeksByYear,
            lateWindowStart: $lateWindowStart,
            lateWindowEnd: $lateWindowEnd,
            earlyWindow: $earlyWindow,
            lateGapWindow: $lateGapWindow,
            targetYear: $snapshot->planningYear,
            skipFromWeek: $request->fromWeek,
            skipToWeek: $request->toWeek,
            skipAllInTargetRange: $request->conflictMode === ApplyConflictMode::PreserveAbsencesOnly,
            skipReplaceableAutoInTargetRange: $request->replaceAutoGenerated,
        );

        $resolvedUnifiedFairnessRules = $this->resolveUnifiedFairnessRules(
            policy: $policy,
            shiftTypes: $config->shiftTypes,
            lateWindowStart: $lateWindowStart,
            lateWindowEnd: $lateWindowEnd,
            earlyWindow: $earlyWindow,
            lateGapWindow: $lateGapWindow,
        );

        $draftWeeks = [];
        $totalAssigned = 0;
        $totalPreservedAbsences = 0;
        $totalPreservedHolidays = 0;
        $totalPreservedExisting = 0;
        $totalPreferencesFulfilled = 0;
        $totalPreferencesMissed = 0;
        $fairnessWarnings = [];
        $coverageExplanations = [];
        $infoNotes = [];

        $activeRollingTracks = array_values(array_filter(
            $config->rollingRotations,
            static fn (RollingRotationRecord $track): bool => $track->isActive,
        ));
        if ($request->planningMode === AutoPlanningMode::Rolling && $activeRollingTracks === []) {
            $infoNotes[] = 'Keine aktiven Rotations-Bahnen konfiguriert - Planung erfolgte nach Regelwerk.';
        }

        $skippedOutOfScopeStaff = 0;
        foreach ($activeStaff as $staff) {
            if (!$this->isStaffInScope($staff, $request->allowedAreaIds)) {
                ++$skippedOutOfScopeStaff;
            }
        }

        for ($weekNumber = $request->fromWeek; $weekNumber <= $request->toWeek; ++$weekNumber) {
            $existingWeek = $weeksByNumber[$weekNumber] ?? new WeekScheduleRecord($weekNumber);
            $prevWeekLastEnds = $this->extractPreviousWeekEndInfo($weeksByNumber[$weekNumber - 1] ?? null);

            $weekResult = $this->solveSingleWeek(
                planningYear: $snapshot->planningYear,
                weekNumber: $weekNumber,
                toWeek: $request->toWeek,
                weeksByNumber: $weeksByNumber,
                existingWeek: $existingWeek,
                activeStaff: $activeStaff,
                allStaff: $snapshot->staffMembers,
                profilesByStaff: $profilesByStaff,
                resolvedRulesByStaff: $resolvedRulesByStaff,
                activeRules: $activeRules,
                earlyRules: $earlyRules,
                lateRules: $lateRules,
                lateGapRules: $lateGapRules,
                earlyShiftType: $earlyShiftType,
                lateShiftType: $lateShiftType,
                lateGapShiftType: $lateGapShiftType,
                policy: $policy,
                breakMode: $breakMode,
                conflictMode: $request->conflictMode,
                allowedAreaIds: $request->allowedAreaIds,
                areaNamesById: $areaNamesById,
                rollingEvaluator: $rollingEvaluator,
                prevWeekLastEnds: $prevWeekLastEnds,
                lateWindowStart: $lateWindowStart,
                lateWindowEnd: $lateWindowEnd,
                earlyWindow: $earlyWindow,
                lateGapWindow: $lateGapWindow,
                includeWeekend: $request->includeWeekend,
                variationSeed: $request->variationSeed,
                replaceAutoGenerated: $request->replaceAutoGenerated,
                planningMode: $request->planningMode,
                activeRollingTracks: $activeRollingTracks,
                shiftTypesById: $shiftTypesById,
                resolvedUnifiedFairnessRules: $resolvedUnifiedFairnessRules,
                isMultiWeek: $request->fromWeek !== $request->toWeek,
            );

            $draftWeeks[] = $weekResult['draftWeek'];
            $weeksByNumber[$weekNumber] = $weekResult['draftWeek']->schedule;

            $totalAssigned += $weekResult['assignedShifts'];
            $totalPreservedAbsences += $weekResult['preservedAbsences'];
            $totalPreservedHolidays += $weekResult['preservedHolidays'];
            $totalPreservedExisting += $weekResult['preservedExisting'];
            $totalPreferencesFulfilled += $weekResult['preferencesFulfilled'];
            $totalPreferencesMissed += $weekResult['preferencesMissed'];

            foreach ($weekResult['fairnessWarnings'] as $warning) {
                $fairnessWarnings[] = $warning;
            }
            foreach ($weekResult['coverageExplanations'] as $explanation) {
                $coverageExplanations[] = $explanation;
            }
            foreach ($weekResult['infoNotes'] as $note) {
                $infoNotes[] = $note;
            }
        }

        return new AutoScheduleDraftResult(
            planningYear: $snapshot->planningYear,
            fromWeek: $request->fromWeek,
            toWeek: $request->toWeek,
            conflictMode: $request->conflictMode,
            weeks: $draftWeeks,
            diagnostics: new AutoScheduleDiagnostics(
                assignedShifts: $totalAssigned,
                preservedAbsences: $totalPreservedAbsences,
                preservedHolidays: $totalPreservedHolidays,
                preservedExistingShifts: $totalPreservedExisting,
                skippedOutOfScopeStaff: $skippedOutOfScopeStaff,
                preferencesFulfilled: $totalPreferencesFulfilled,
                preferencesMissed: $totalPreferencesMissed,
                fairnessWarnings: $fairnessWarnings,
                coverageExplanations: $coverageExplanations,
                infoNotes: $infoNotes,
            ),
            variationSeed: $request->variationSeed,
            includeWeekend: $request->includeWeekend,
            planningMode: $request->planningMode,
        );
    }

    /**
     * @param array<int, WeekScheduleRecord>                                   $weeksByNumber
     * @param list<StaffMemberRecord>                                          $activeStaff
     * @param list<StaffMemberRecord>                                          $allStaff
     * @param array<string, EmployeeSchedulingProfileRecord>                   $profilesByStaff
     * @param array<string, ResolvedEmployeeRules>                             $resolvedRulesByStaff
     * @param list<StaffingRuleRecord>                                         $activeRules
     * @param list<StaffingRuleRecord>                                         $earlyRules
     * @param list<StaffingRuleRecord>                                         $lateRules
     * @param list<StaffingRuleRecord>                                         $lateGapRules
     * @param list<AreaId>                                                     $allowedAreaIds
     * @param array<string, string>                                            $areaNamesById
     * @param array<string, array{dayOfWeek: int, endMinutes: int}>            $prevWeekLastEnds
     * @param ?array{0: int, 1: int}                                           $earlyWindow
     * @param ?array{0: int, 1: int}                                           $lateGapWindow
     * @param list<RollingRotationRecord>                                      $activeRollingTracks
     * @param array<string, ShiftTypeRecord>                                   $shiftTypesById
     * @param list<array{rule: FairnessLimitRuleRecord, start: int, end: int}> $resolvedUnifiedFairnessRules
     *
     * @return array{
     *     draftWeek: AutoScheduleDraftWeek,
     *     assignedShifts: int,
     *     preservedAbsences: int,
     *     preservedHolidays: int,
     *     preservedExisting: int,
     *     preferencesFulfilled: int,
     *     preferencesMissed: int,
     *     fairnessWarnings: list<string>,
     *     coverageExplanations: list<string>,
     *     infoNotes: list<string>,
     * }
     */
    private function solveSingleWeek(
        int $planningYear,
        int $weekNumber,
        int $toWeek,
        array $weeksByNumber,
        WeekScheduleRecord $existingWeek,
        array $activeStaff,
        array $allStaff,
        array $profilesByStaff,
        array $resolvedRulesByStaff,
        array $activeRules,
        array $earlyRules,
        array $lateRules,
        array $lateGapRules,
        ?ShiftTypeRecord $earlyShiftType,
        ?ShiftTypeRecord $lateShiftType,
        ?ShiftTypeRecord $lateGapShiftType,
        FairnessPolicyRecord $policy,
        BreakCalculationMode $breakMode,
        ApplyConflictMode $conflictMode,
        array $allowedAreaIds,
        array $areaNamesById,
        RollingShiftCountEvaluator $rollingEvaluator,
        array $prevWeekLastEnds,
        int $lateWindowStart,
        int $lateWindowEnd,
        ?array $earlyWindow,
        ?array $lateGapWindow,
        bool $includeWeekend = false,
        int $variationSeed = 0,
        bool $replaceAutoGenerated = false,
        AutoPlanningMode $planningMode = AutoPlanningMode::Rules,
        array $activeRollingTracks = [],
        array $shiftTypesById = [],
        array $resolvedUnifiedFairnessRules = [],
        bool $isMultiWeek = false,
    ): array {
        /** @var array<string, EmployeeWeekRecord> $existingRowsByStaff */
        $existingRowsByStaff = [];
        foreach ($existingWeek->employeeRows as $row) {
            $existingRowsByStaff[$row->staffId->toString()] = $row;
        }

        /** @var array<string, StaffMemberRecord> $activeStaffById */
        $activeStaffById = [];
        foreach ($activeStaff as $staff) {
            $activeStaffById[$staff->id->toString()] = $staff;
        }

        $targetIsoWeek = new IsoWeek($planningYear, $weekNumber);

        /** @var array<string, ResolvedWeekContract> $resolvedWeeksByStaff */
        $resolvedWeeksByStaff = [];
        /** @var array<string, array<int, bool>> $dailyQualifiedByStaff */
        $dailyQualifiedByStaff = [];
        /** @var array<string, array<int, bool>> $dailyMinorByStaff */
        $dailyMinorByStaff = [];

        foreach ($activeStaff as $staff) {
            $staffKey = $staff->id->toString();
            $resolvedWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($staff, $targetIsoWeek->monday());
            $resolvedWeeksByStaff[$staffKey] = $resolvedWeek;
            for ($d = 1; $d <= 7; ++$d) {
                $dayDate = $targetIsoWeek->weekday($d);
                $dailyMinorByStaff[$staffKey][$d] = $resolvedWeek->dailyIsMinor[$d];
                $dailyQualifiedByStaff[$staffKey][$d] = $this->employmentResolver->isQualifiedAdultOnDate($staff, $dayDate);
            }
        }

        /** @var array<string, array<int, DailyShiftDuration>> $durationsByStaffDay */
        $durationsByStaffDay = [];
        /** @var array<string, array<int, DayEntryRecord>> $workingDaysByStaff */
        $workingDaysByStaff = [];
        /** @var array<string, array<int, bool>> $schedulable */
        $schedulable = [];
        /** @var array<string, int> $remainingWorkdays */
        $remainingWorkdays = [];
        /** @var array<string, int> $consumedNonExternalWorkdays */
        $consumedNonExternalWorkdays = [];
        /** @var array<string, int> $consumedExternalWorkdays */
        $consumedExternalWorkdays = [];

        $preservedAbsences = 0;
        $preservedHolidays = 0;
        $preservedExisting = 0;
        $assignedShifts = 0;
        $fairnessWarnings = [];
        $infoNotes = [];
        $weekNotes = [];

        /** @var array<int, bool> $isHolidayDay */
        $isHolidayDay = [];
        for ($d = 1; $d <= 7; ++$d) {
            $isHolidayDay[$d] = $this->absenceCatalog->isFacilityFreeDay($existingWeek->facilityDayNotices[$d] ?? null);
            if ($isHolidayDay[$d] && $d <= 5) {
                ++$preservedHolidays;
            }
        }

        foreach ($activeStaff as $staff) {
            $staffKey = $staff->id->toString();
            $existingRow = $existingRowsByStaff[$staffKey] ?? null;
            $profile = $profilesByStaff[$staffKey];
            $resolvedWeek = $resolvedWeeksByStaff[$staffKey];
            $inScope = $this->isStaffInScope($staff, $allowedAreaIds);

            $workingDaysByStaff[$staffKey] = [];
            $schedulable[$staffKey] = [];
            $consumedWorkdays = 0;
            $consumedExternal = 0;

            for ($d = 1; $d <= 7; ++$d) {
                $existingDay = $existingRow->days[$d] ?? null;

                // Weekend days (Sat=6, Sun=7): strictly manual by default; existing manual weekend
                // shifts are ALWAYS preserved untouched even when includeWeekend=true or PreserveAbsencesOnly.
                // Previously auto-generated weekend cells can be replaced only when replaceAutoGenerated=true.
                if ($staff->flextimeConfig->isFullFlextime()) {
                    if ($existingDay !== null) {
                        $workingDaysByStaff[$staffKey][$d] = $existingDay;
                    }
                    $schedulable[$staffKey][$d] = false;
                    continue;
                }

                if ($d >= 6) {
                    if ($existingDay !== null) {
                        $isReplaceableAutoWeekend = $replaceAutoGenerated
                            && $existingDay->autoGenerated
                            && !$existingDay->planningState->isProtectedFromAutoSchedule()
                            && !$this->isProtectedAbsence($existingDay)
                            && $inScope
                            && $profile->autoScheduleEnabled;
                        if (!$isReplaceableAutoWeekend) {
                            $workingDaysByStaff[$staffKey][$d] = $existingDay;
                            if ($this->isProtectedAbsence($existingDay)) {
                                ++$preservedAbsences;
                            } elseif ($this->hasExistingShift($existingDay)) {
                                ++$preservedExisting;
                            }
                            $schedulable[$staffKey][$d] = false;
                            continue;
                        }
                    }

                    if (
                        !$includeWeekend
                        || !$resolvedWeek->dailyActive[$d]
                        || $isHolidayDay[$d]
                        || !$inScope
                        || !$profile->autoScheduleEnabled
                    ) {
                        $schedulable[$staffKey][$d] = false;
                        continue;
                    }

                    $schedulable[$staffKey][$d] = true;
                    continue;
                }

                if (!$resolvedWeek->dailyActive[$d]) {
                    if ($existingDay !== null) {
                        $workingDaysByStaff[$staffKey][$d] = $existingDay;
                    }
                    $schedulable[$staffKey][$d] = false;
                    continue;
                }

                if ($isHolidayDay[$d]) {
                    if ($existingDay !== null) {
                        $workingDaysByStaff[$staffKey][$d] = $existingDay;
                    }
                    ++$consumedWorkdays;
                    $schedulable[$staffKey][$d] = false;
                    continue;
                }

                if ($existingDay !== null && $this->employmentResolver->matchesExternalWorkDay($staff, $existingDay->dayNote)) {
                    $workingDaysByStaff[$staffKey][$d] = $existingDay;
                    ++$preservedAbsences;
                    ++$consumedExternal;
                    $schedulable[$staffKey][$d] = false;
                    continue;
                }

                if ($this->isProtectedAbsence($existingDay)) {
                    if ($existingDay !== null) {
                        $workingDaysByStaff[$staffKey][$d] = $existingDay;
                    }
                    ++$preservedAbsences;
                    $category = $existingDay !== null ? $this->absenceCatalog->classify($existingDay->dayNote) : null;
                    if ($category !== AbsenceCategory::NonWorkingDayTargetReduction) {
                        ++$consumedWorkdays;
                    }
                    $schedulable[$staffKey][$d] = false;
                    continue;
                }

                if (!$inScope || !$profile->autoScheduleEnabled) {
                    if ($existingDay !== null) {
                        $workingDaysByStaff[$staffKey][$d] = $existingDay;
                        if ($this->hasExistingShift($existingDay)) {
                            ++$consumedWorkdays;
                        }
                    }
                    $schedulable[$staffKey][$d] = false;
                    continue;
                }

                if ($existingDay !== null && $existingDay->planningState === PlanningCellState::Pinned) {
                    $workingDaysByStaff[$staffKey][$d] = $existingDay;
                    if ($existingDay->isFlextimeDay || $this->hasExistingShift($existingDay)) {
                        ++$preservedExisting;
                        ++$consumedWorkdays;
                    }
                    $schedulable[$staffKey][$d] = false;
                    continue;
                }

                if (
                    $existingDay !== null
                    && $existingDay->isFlextimeDay
                    && $conflictMode === ApplyConflictMode::PreserveAbsencesAndExisting
                    && (!$replaceAutoGenerated || !$existingDay->autoGenerated || $existingDay->planningState->isProtectedFromAutoSchedule())
                ) {
                    $workingDaysByStaff[$staffKey][$d] = $existingDay;
                    ++$preservedExisting;
                    ++$consumedWorkdays;
                    $schedulable[$staffKey][$d] = false;
                    continue;
                }

                if (
                    $existingDay !== null
                    && $this->hasExistingShift($existingDay)
                    && $conflictMode === ApplyConflictMode::PreserveAbsencesAndExisting
                    && (!$replaceAutoGenerated || !$existingDay->autoGenerated || $existingDay->planningState->isProtectedFromAutoSchedule())
                ) {
                    $workingDaysByStaff[$staffKey][$d] = $existingDay;
                    ++$preservedExisting;
                    ++$consumedWorkdays;
                    $schedulable[$staffKey][$d] = false;
                    continue;
                }

                $dayContract = $resolvedWeek->dailyContracts[$d];
                if ($dayContract->distributionMode === DailyDistributionMode::CustomFixed && ($dayContract->fixedWeekdayHours[$d] ?? 0.0) <= 0.0) {
                    $schedulable[$staffKey][$d] = false;
                    continue;
                }

                if (!$profile->allowsWeekday($d)) {
                    if ($existingDay !== null && $conflictMode === ApplyConflictMode::PreserveAbsencesAndExisting) {
                        $workingDaysByStaff[$staffKey][$d] = $existingDay;
                    } elseif ($existingDay !== null && $this->hasPreservedNonShiftMetadata($existingDay)) {
                        $workingDaysByStaff[$staffKey][$d] = $this->buildPreservingDayEntry(
                            dayOfWeek: $d,
                            existingDay: $existingDay,
                            block1: null,
                            block2: null,
                            dayNote: $this->preserveNonAbsenceNote($existingDay),
                            autoGenerated: false,
                        );
                    }
                    $schedulable[$staffKey][$d] = false;
                    continue;
                }

                $schedulable[$staffKey][$d] = true;
            }

            $consumedNonExternalWorkdays[$staffKey] = $consumedWorkdays;
            $consumedExternalWorkdays[$staffKey] = $consumedExternal;
        }

        /** @var array<string, array<int, list<DayEventRecord>>> $existingEventsByStaffDay */
        $existingEventsByStaffDay = [];
        foreach ($existingRowsByStaff as $staffKey => $existingRow) {
            foreach ($existingRow->days as $dayNum => $existingDay) {
                if ($existingDay->dayEvents !== []) {
                    $existingEventsByStaffDay[$staffKey][$dayNum] = $existingDay->dayEvents;
                }
            }
        }

        // Pre-Phase 1: Assign configured NonFacilityDayRule (Frei or ExternalWorkDay such as IT-Tag)
        $this->assignNonFacilityDays(
            weekNumber: $weekNumber,
            activeStaff: $activeStaff,
            profilesByStaff: $profilesByStaff,
            activeRules: $activeRules,
            allowedAreaIds: $allowedAreaIds,
            existingRowsByStaff: $existingRowsByStaff,
            workingDaysByStaff: $workingDaysByStaff,
            schedulable: $schedulable,
            consumedExternalWorkdays: $consumedExternalWorkdays,
            existingEventsByStaffDay: $existingEventsByStaffDay,
            variationSeed: $variationSeed,
        );

        // Pre-Phase 1b: Assign HybridFlextime fixed and optimal flexible flextime days
        $assignedShifts += $this->assignHybridFlextimeDays(
            weekNumber: $weekNumber,
            activeStaff: $activeStaff,
            profilesByStaff: $profilesByStaff,
            activeRules: $activeRules,
            allowedAreaIds: $allowedAreaIds,
            existingRowsByStaff: $existingRowsByStaff,
            workingDaysByStaff: $workingDaysByStaff,
            schedulable: $schedulable,
            consumedNonExternalWorkdays: $consumedNonExternalWorkdays,
            existingEventsByStaffDay: $existingEventsByStaffDay,
            variationSeed: $variationSeed,
        );

        // Compute per-day shift durations (respecting contract phases, CustomFixed, CustomFlexiblePool, and day-exact minor status)
        foreach ($activeStaff as $staff) {
            $staffKey = $staff->id->toString();
            $existingRow = $existingRowsByStaff[$staffKey] ?? null;
            $resolvedWeek = $resolvedWeeksByStaff[$staffKey];

            [$dayDurations, $remainingCount] = $this->resolveWeeklyStaffDurations(
                staff: $staff,
                resolvedWeek: $resolvedWeek,
                existingRow: $existingRow,
                workingDays: $workingDaysByStaff[$staffKey],
                schedulableDays: $schedulable[$staffKey],
                consumedNonExternalWorkdays: $consumedNonExternalWorkdays[$staffKey],
                consumedExternalWorkdays: $consumedExternalWorkdays[$staffKey],
                activeRules: $activeRules,
                breakMode: $breakMode,
                enforceMaxDailyWorkTime: $policy->enforceMaxDailyWorkTime,
                includeWeekend: $includeWeekend,
            );

            $durationsByStaffDay[$staffKey] = $dayDurations;
            $remainingWorkdays[$staffKey] = $remainingCount;

            for ($d = 1; $d <= 7; ++$d) {
                if (($schedulable[$staffKey][$d] ?? false) && $durationsByStaffDay[$staffKey][$d]->grossMinutes <= 0) {
                    $schedulable[$staffKey][$d] = false;
                }
            }
        }

        // Preserve any rows belonging to inactive staff unchanged
        foreach ($existingRowsByStaff as $staffKey => $row) {
            if (!isset($activeStaffById[$staffKey])) {
                $workingDaysByStaff[$staffKey] = $row->days;
            }
        }

        // Track boundary shift counts per staff for this week (including locked shifts)
        $lateCountByStaff = [];
        $earlyCountByStaff = [];
        $lateGapCountByStaff = [];

        /** @var array<int, string> $weekMonthKeys */
        $weekMonthKeys = [];
        for ($d = 1; $d <= 7; ++$d) {
            $weekMonthKeys[$d] = $targetIsoWeek->weekday($d)->format('Y-m');
        }

        [$monthlyPhaseCounts, $monthlyWeekdayPhaseCounts] = $this->collectMonthlyPhaseCounts(
            planningYear: $planningYear,
            targetWeekNumber: $weekNumber,
            toWeek: $toWeek,
            conflictMode: $conflictMode,
            touchedMonths: array_values(array_unique($weekMonthKeys)),
            weeksByNumber: $weeksByNumber,
            lateWindowStart: $lateWindowStart,
            lateWindowEnd: $lateWindowEnd,
            earlyWindow: $earlyWindow,
            lateGapWindow: $lateGapWindow,
            replaceAutoGenerated: $replaceAutoGenerated,
        );

        foreach ($activeStaff as $staff) {
            $staffKey = $staff->id->toString();
            $lateCountByStaff[$staffKey] = 0;
            $earlyCountByStaff[$staffKey] = 0;
            $lateGapCountByStaff[$staffKey] = 0;

            for ($d = 1; $d <= 5; ++$d) {
                $dayEntry = $workingDaysByStaff[$staffKey][$d] ?? null;
                if ($dayEntry === null || !$this->hasExistingShift($dayEntry)) {
                    continue;
                }
                $mKey = $weekMonthKeys[$d];
                if ($this->entryCoversWindow($dayEntry, $lateWindowStart, $lateWindowEnd)) {
                    ++$lateCountByStaff[$staffKey];
                    $monthlyPhaseCounts['late'][$mKey][$staffKey] = ($monthlyPhaseCounts['late'][$mKey][$staffKey] ?? 0) + 1;
                    $monthlyWeekdayPhaseCounts['late'][$mKey][$d][$staffKey] = ($monthlyWeekdayPhaseCounts['late'][$mKey][$d][$staffKey] ?? 0) + 1;
                }
                if ($earlyWindow !== null && $this->entryCoversWindow($dayEntry, $earlyWindow[0], $earlyWindow[1])) {
                    ++$earlyCountByStaff[$staffKey];
                    $monthlyPhaseCounts['early'][$mKey][$staffKey] = ($monthlyPhaseCounts['early'][$mKey][$staffKey] ?? 0) + 1;
                    $monthlyWeekdayPhaseCounts['early'][$mKey][$d][$staffKey] = ($monthlyWeekdayPhaseCounts['early'][$mKey][$d][$staffKey] ?? 0) + 1;
                }
                if ($lateGapWindow !== null && $this->entryCoversWindow($dayEntry, $lateGapWindow[0], $lateGapWindow[1])) {
                    ++$lateGapCountByStaff[$staffKey];
                    $monthlyPhaseCounts['late_gap'][$mKey][$staffKey] = ($monthlyPhaseCounts['late_gap'][$mKey][$staffKey] ?? 0) + 1;
                    $monthlyWeekdayPhaseCounts['late_gap'][$mKey][$d][$staffKey] = ($monthlyWeekdayPhaseCounts['late_gap'][$mKey][$d][$staffKey] ?? 0) + 1;
                }
            }
        }

        /** @var array<int, array<string, int>> $lateBoundaryAreasByDay */
        $lateBoundaryAreasByDay = [1 => [], 2 => [], 3 => [], 4 => [], 5 => [], 6 => [], 7 => []];

        // -----------------------------------------------------------------
        // PHASE 0: Rolling Roster Tracks (only in AutoPlanningMode::Rolling)
        // -----------------------------------------------------------------
        if ($planningMode === AutoPlanningMode::Rolling && $activeRollingTracks !== []) {
            $assignedShifts += $this->assignRollingRosterTracks(
                planningYear: $planningYear,
                targetIsoWeek: $targetIsoWeek,
                activeRollingTracks: $activeRollingTracks,
                shiftTypesById: $shiftTypesById,
                activeStaffById: $activeStaffById,
                profilesByStaff: $profilesByStaff,
                resolvedRulesByStaff: $resolvedRulesByStaff,
                resolvedWeeksByStaff: $resolvedWeeksByStaff,
                durationsByStaffDay: $durationsByStaffDay,
                dailyMinorByStaff: $dailyMinorByStaff,
                earlyShiftType: $earlyShiftType,
                lateShiftType: $lateShiftType,
                lateGapShiftType: $lateGapShiftType,
                policy: $policy,
                allowedAreaIds: $allowedAreaIds,
                isHolidayDay: $isHolidayDay,
                weekMonthKeys: $weekMonthKeys,
                workingDaysByStaff: $workingDaysByStaff,
                schedulable: $schedulable,
                remainingWorkdays: $remainingWorkdays,
                earlyCountByStaff: $earlyCountByStaff,
                lateCountByStaff: $lateCountByStaff,
                lateGapCountByStaff: $lateGapCountByStaff,
                monthlyPhaseCounts: $monthlyPhaseCounts,
                monthlyWeekdayPhaseCounts: $monthlyWeekdayPhaseCounts,
                rollingEvaluator: $rollingEvaluator,
                prevWeekLastEnds: $prevWeekLastEnds,
                lateWindowStart: $lateWindowStart,
                lateWindowEnd: $lateWindowEnd,
                earlyWindow: $earlyWindow,
                lateGapWindow: $lateGapWindow,
                existingEventsByStaffDay: $existingEventsByStaffDay,
                existingRowsByStaff: $existingRowsByStaff,
                infoNotes: $infoNotes,
                weekNotes: $weekNotes,
                resolvedUnifiedFairnessRules: $resolvedUnifiedFairnessRules,
            );
        }

        // -----------------------------------------------------------------
        // PHASE 1a: Late Shifts (Spaetdienst, Monday-Friday)
        // -----------------------------------------------------------------
        foreach ($lateRules as $rule) {
            $ruleStart = ($rule->startHour * 60) + $rule->startMinute;
            $ruleEnd = ($rule->endHour * 60) + $rule->endMinute;

            foreach ($rule->weekdays as $dayOfWeek) {
                if ($dayOfWeek > 5 || $isHolidayDay[$dayOfWeek]) {
                    continue;
                }

                $assignedToday = $this->assignBoundaryRuleForDay(
                    phase: 'late',
                    weekNumber: $weekNumber,
                    dayOfWeek: $dayOfWeek,
                    referenceDate: $targetIsoWeek->weekday($dayOfWeek),
                    monthKey: $weekMonthKeys[$dayOfWeek],
                    rule: $rule,
                    ruleStart: $ruleStart,
                    ruleEnd: $ruleEnd,
                    shiftType: $lateShiftType,
                    activeStaff: $activeStaff,
                    profilesByStaff: $profilesByStaff,
                    resolvedRulesByStaff: $resolvedRulesByStaff,
                    durationsByStaffDay: $durationsByStaffDay,
                    dailyQualifiedByStaff: $dailyQualifiedByStaff,
                    dailyMinorByStaff: $dailyMinorByStaff,
                    activeRules: $activeRules,
                    policy: $policy,
                    workingDaysByStaff: $workingDaysByStaff,
                    schedulable: $schedulable,
                    remainingWorkdays: $remainingWorkdays,
                    earlyCountByStaff: $earlyCountByStaff,
                    lateCountByStaff: $lateCountByStaff,
                    lateGapCountByStaff: $lateGapCountByStaff,
                    monthlyPhaseCounts: $monthlyPhaseCounts,
                    monthlyWeekdayPhaseCounts: $monthlyWeekdayPhaseCounts,
                    rollingEvaluator: $rollingEvaluator,
                    prevWeekLastEnds: $prevWeekLastEnds,
                    fairnessWarnings: $fairnessWarnings,
                    weekNotes: $weekNotes,
                    assignedAreasToday: $lateBoundaryAreasByDay[$dayOfWeek],
                    existingEventsByStaffDay: $existingEventsByStaffDay,
                    variationSeed: $variationSeed,
                    resolvedUnifiedFairnessRules: $resolvedUnifiedFairnessRules,
                    existingRowsByStaff: $existingRowsByStaff,
                );
                $assignedShifts += $assignedToday;
            }
        }

        // -----------------------------------------------------------------
        // PHASE 1b: Early Shifts (Fruehdienst, Monday-Friday)
        // -----------------------------------------------------------------
        foreach ($earlyRules as $rule) {
            $ruleStart = ($rule->startHour * 60) + $rule->startMinute;
            $ruleEnd = ($rule->endHour * 60) + $rule->endMinute;

            foreach ($rule->weekdays as $dayOfWeek) {
                if ($dayOfWeek > 5 || $isHolidayDay[$dayOfWeek]) {
                    continue;
                }

                $earlyAreasToday = [];
                $assignedToday = $this->assignBoundaryRuleForDay(
                    phase: 'early',
                    weekNumber: $weekNumber,
                    dayOfWeek: $dayOfWeek,
                    referenceDate: $targetIsoWeek->weekday($dayOfWeek),
                    monthKey: $weekMonthKeys[$dayOfWeek],
                    rule: $rule,
                    ruleStart: $ruleStart,
                    ruleEnd: $ruleEnd,
                    shiftType: $earlyShiftType,
                    activeStaff: $activeStaff,
                    profilesByStaff: $profilesByStaff,
                    resolvedRulesByStaff: $resolvedRulesByStaff,
                    durationsByStaffDay: $durationsByStaffDay,
                    dailyQualifiedByStaff: $dailyQualifiedByStaff,
                    dailyMinorByStaff: $dailyMinorByStaff,
                    activeRules: $activeRules,
                    policy: $policy,
                    workingDaysByStaff: $workingDaysByStaff,
                    schedulable: $schedulable,
                    remainingWorkdays: $remainingWorkdays,
                    earlyCountByStaff: $earlyCountByStaff,
                    lateCountByStaff: $lateCountByStaff,
                    lateGapCountByStaff: $lateGapCountByStaff,
                    monthlyPhaseCounts: $monthlyPhaseCounts,
                    monthlyWeekdayPhaseCounts: $monthlyWeekdayPhaseCounts,
                    rollingEvaluator: $rollingEvaluator,
                    prevWeekLastEnds: $prevWeekLastEnds,
                    fairnessWarnings: $fairnessWarnings,
                    weekNotes: $weekNotes,
                    assignedAreasToday: $earlyAreasToday,
                    existingEventsByStaffDay: $existingEventsByStaffDay,
                    variationSeed: $variationSeed,
                    resolvedUnifiedFairnessRules: $resolvedUnifiedFairnessRules,
                    existingRowsByStaff: $existingRowsByStaff,
                );
                $assignedShifts += $assignedToday;
            }
        }

        // -----------------------------------------------------------------
        // PHASE 1c: Late-Gap Shifts (Spaetschicht, Monday-Friday)
        // -----------------------------------------------------------------
        foreach ($lateGapRules as $rule) {
            $ruleStart = ($rule->startHour * 60) + $rule->startMinute;
            $ruleEnd = ($rule->endHour * 60) + $rule->endMinute;

            foreach ($rule->weekdays as $dayOfWeek) {
                if ($dayOfWeek > 5 || $isHolidayDay[$dayOfWeek]) {
                    continue;
                }

                $assignedToday = $this->assignBoundaryRuleForDay(
                    phase: 'late_gap',
                    weekNumber: $weekNumber,
                    dayOfWeek: $dayOfWeek,
                    referenceDate: $targetIsoWeek->weekday($dayOfWeek),
                    monthKey: $weekMonthKeys[$dayOfWeek],
                    rule: $rule,
                    ruleStart: $ruleStart,
                    ruleEnd: $ruleEnd,
                    shiftType: $lateGapShiftType,
                    activeStaff: $activeStaff,
                    profilesByStaff: $profilesByStaff,
                    resolvedRulesByStaff: $resolvedRulesByStaff,
                    durationsByStaffDay: $durationsByStaffDay,
                    dailyQualifiedByStaff: $dailyQualifiedByStaff,
                    dailyMinorByStaff: $dailyMinorByStaff,
                    activeRules: $activeRules,
                    policy: $policy,
                    workingDaysByStaff: $workingDaysByStaff,
                    schedulable: $schedulable,
                    remainingWorkdays: $remainingWorkdays,
                    earlyCountByStaff: $earlyCountByStaff,
                    lateCountByStaff: $lateCountByStaff,
                    lateGapCountByStaff: $lateGapCountByStaff,
                    monthlyPhaseCounts: $monthlyPhaseCounts,
                    monthlyWeekdayPhaseCounts: $monthlyWeekdayPhaseCounts,
                    rollingEvaluator: $rollingEvaluator,
                    prevWeekLastEnds: $prevWeekLastEnds,
                    fairnessWarnings: $fairnessWarnings,
                    weekNotes: $weekNotes,
                    assignedAreasToday: $lateBoundaryAreasByDay[$dayOfWeek],
                    existingEventsByStaffDay: $existingEventsByStaffDay,
                    variationSeed: $variationSeed,
                    resolvedUnifiedFairnessRules: $resolvedUnifiedFairnessRules,
                    existingRowsByStaff: $existingRowsByStaff,
                );
                $assignedShifts += $assignedToday;
            }
        }

        // -----------------------------------------------------------------
        // PHASE 2: Core & Area Coverage Shifts
        // -----------------------------------------------------------------
        for ($dayOfWeek = 1; $dayOfWeek <= 5; ++$dayOfWeek) {
            if ($isHolidayDay[$dayOfWeek]) {
                continue;
            }

            /** @var list<StaffMemberRecord> $unassignedToday */
            $unassignedToday = [];
            foreach ($activeStaff as $staff) {
                $staffKey = $staff->id->toString();
                if (!($schedulable[$staffKey][$dayOfWeek] ?? false)) {
                    continue;
                }
                if (($remainingWorkdays[$staffKey] ?? 0) <= 0) {
                    continue;
                }
                $unassignedToday[] = $staff;
            }

            // Place most constrained employees (fewest non-max-violating feasible start times) first (true MRV heuristic)
            /** @var array<string, int> $feasibleCountByStaff */
            $feasibleCountByStaff = [];
            foreach ($unassignedToday as $candidateStaff) {
                $cKey = $candidateStaff->id->toString();
                $feasibleCountByStaff[$cKey] = $this->countFeasibleNonViolatingStarts(
                    dayOfWeek: $dayOfWeek,
                    dayDate: $targetIsoWeek->weekday($dayOfWeek),
                    staff: $candidateStaff,
                    profile: $profilesByStaff[$cKey],
                    grossMinutes: $durationsByStaffDay[$cKey][$dayOfWeek]->grossMinutes,
                    activeStaff: $activeStaff,
                    dailyQualifiedByStaff: $dailyQualifiedByStaff,
                    activeRules: $activeRules,
                    workingDaysByStaff: $workingDaysByStaff,
                );
            }

            usort($unassignedToday, function (StaffMemberRecord $a, StaffMemberRecord $b) use ($feasibleCountByStaff, $profilesByStaff, $durationsByStaffDay, $weekNumber, $dayOfWeek, $variationSeed): int {
                $aKey = $a->id->toString();
                $bKey = $b->id->toString();
                $aSlack = ($profilesByStaff[$aKey]->latestEndMinutes() - $profilesByStaff[$aKey]->earliestStartMinutes()) - $durationsByStaffDay[$aKey][$dayOfWeek]->grossMinutes;
                $bSlack = ($profilesByStaff[$bKey]->latestEndMinutes() - $profilesByStaff[$bKey]->earliestStartMinutes()) - $durationsByStaffDay[$bKey][$dayOfWeek]->grossMinutes;

                $primaryCmp = [$feasibleCountByStaff[$aKey], $aSlack] <=> [$feasibleCountByStaff[$bKey], $bSlack];
                if ($primaryCmp !== 0) {
                    return $primaryCmp;
                }

                if ($variationSeed > 0) {
                    $aHash = $this->deterministicVariationHash($variationSeed, sprintf('core-order|%d|%d|%s', $weekNumber, $dayOfWeek, $aKey));
                    $bHash = $this->deterministicVariationHash($variationSeed, sprintf('core-order|%d|%d|%s', $weekNumber, $dayOfWeek, $bKey));
                    if ($aHash !== $bHash) {
                        return $aHash <=> $bHash;
                    }
                }

                return [$a->sortOrder, $a->displayName, $aKey]
                    <=> [$b->sortOrder, $b->displayName, $bKey];
            });

            foreach ($unassignedToday as $staff) {
                $staffKey = $staff->id->toString();
                $profile = $profilesByStaff[$staffKey];
                $duration = $durationsByStaffDay[$staffKey][$dayOfWeek];

                $bestBlock = $this->chooseBestCoreShiftBlock(
                    weekNumber: $weekNumber,
                    dayOfWeek: $dayOfWeek,
                    referenceDate: $targetIsoWeek->weekday($dayOfWeek),
                    monthKey: $weekMonthKeys[$dayOfWeek],
                    staff: $staff,
                    profile: $profile,
                    resolvedRules: $resolvedRulesByStaff[$staffKey],
                    grossMinutes: $duration->grossMinutes,
                    isQualified: $dailyQualifiedByStaff[$staffKey][$dayOfWeek],
                    isMinor: $dailyMinorByStaff[$staffKey][$dayOfWeek],
                    activeStaff: $activeStaff,
                    dailyQualifiedByStaff: $dailyQualifiedByStaff,
                    activeRules: $activeRules,
                    shiftTypesById: $shiftTypesById,
                    earlyShiftType: $earlyShiftType,
                    lateShiftType: $lateShiftType,
                    lateGapShiftType: $lateGapShiftType,
                    policy: $policy,
                    workingDaysByStaff: $workingDaysByStaff,
                    earlyCountByStaff: $earlyCountByStaff,
                    lateCountByStaff: $lateCountByStaff,
                    lateGapCountByStaff: $lateGapCountByStaff,
                    monthlyPhaseCounts: $monthlyPhaseCounts,
                    monthlyWeekdayPhaseCounts: $monthlyWeekdayPhaseCounts,
                    rollingEvaluator: $rollingEvaluator,
                    prevWeekLastEnds: $prevWeekLastEnds,
                    resolvedUnifiedFairnessRules: $resolvedUnifiedFairnessRules,
                    variationSeed: $variationSeed,
                );

                if ($bestBlock === null) {
                    continue;
                }

                $existingDay = $existingRowsByStaff[$staffKey]->days[$dayOfWeek] ?? null;
                $workingDaysByStaff[$staffKey][$dayOfWeek] = $this->buildPreservingDayEntry(
                    dayOfWeek: $dayOfWeek,
                    existingDay: $existingDay,
                    block1: $bestBlock,
                    block2: null,
                    dayNote: $this->preserveNonAbsenceNote($existingDay),
                    fallbackDayEvents: $existingEventsByStaffDay[$staffKey][$dayOfWeek] ?? [],
                    autoGenerated: true,
                );
                $schedulable[$staffKey][$dayOfWeek] = false;
                --$remainingWorkdays[$staffKey];
                ++$assignedShifts;
            }
        }

        // -----------------------------------------------------------------
        // PHASE 3: Explicit Per-Week Weekend Opt-In (Saturday & Sunday)
        // Never executes unless includeWeekend === true; never overwrites manual Sa/So shifts.
        // -----------------------------------------------------------------
        if ($includeWeekend) {
            $assignedShifts += $this->assignWeekendOptInShifts(
                weekNumber: $weekNumber,
                targetIsoWeek: $targetIsoWeek,
                weekMonthKeys: $weekMonthKeys,
                activeStaff: $activeStaff,
                profilesByStaff: $profilesByStaff,
                resolvedRulesByStaff: $resolvedRulesByStaff,
                durationsByStaffDay: $durationsByStaffDay,
                dailyQualifiedByStaff: $dailyQualifiedByStaff,
                dailyMinorByStaff: $dailyMinorByStaff,
                activeRules: $activeRules,
                shiftTypesById: $shiftTypesById,
                earlyShiftType: $earlyShiftType,
                lateShiftType: $lateShiftType,
                lateGapShiftType: $lateGapShiftType,
                breakMode: $breakMode,
                isHolidayDay: $isHolidayDay,
                policy: $policy,
                workingDaysByStaff: $workingDaysByStaff,
                schedulable: $schedulable,
                remainingWorkdays: $remainingWorkdays,
                earlyCountByStaff: $earlyCountByStaff,
                lateCountByStaff: $lateCountByStaff,
                lateGapCountByStaff: $lateGapCountByStaff,
                monthlyPhaseCounts: $monthlyPhaseCounts,
                monthlyWeekdayPhaseCounts: $monthlyWeekdayPhaseCounts,
                rollingEvaluator: $rollingEvaluator,
                existingRowsByStaff: $existingRowsByStaff,
                existingEventsByStaffDay: $existingEventsByStaffDay,
                prevWeekLastEnds: $prevWeekLastEnds,
                resolvedUnifiedFairnessRules: $resolvedUnifiedFairnessRules,
                variationSeed: $variationSeed,
            );
        }

        // Preserve any pre-existing non-shift metadata (events, actuals, notes, overtime corrections, overrides)
        // on days that remained unscheduled
        foreach ($existingRowsByStaff as $staffKey => $existingRow) {
            foreach ($existingRow->days as $dayNum => $existingDay) {
                if (isset($workingDaysByStaff[$staffKey][$dayNum])) {
                    continue;
                }
                if (!$this->hasPreservedNonShiftMetadata($existingDay)) {
                    continue;
                }

                $workingDaysByStaff[$staffKey][$dayNum] = $this->buildPreservingDayEntry(
                    dayOfWeek: $dayNum,
                    existingDay: $existingDay,
                    block1: null,
                    block2: null,
                    dayNote: $this->preserveNonAbsenceNote($existingDay),
                    fallbackDayEvents: $existingEventsByStaffDay[$staffKey][$dayNum] ?? [],
                    autoGenerated: false,
                );
            }
        }

        // Build generated WeekScheduleRecord
        $employeeRows = [];
        foreach ($workingDaysByStaff as $staffKey => $days) {
            if ($days === []) {
                continue;
            }
            $existingRow = $existingRowsByStaff[$staffKey] ?? null;
            $staffId = $activeStaffById[$staffKey]->id ?? $existingRow?->staffId;
            if ($staffId === null) {
                continue;
            }

            $employeeRows[] = new EmployeeWeekRecord(
                staffId: $staffId,
                days: $days,
                weeklyWorkDaysOverride: $existingRow?->weeklyWorkDaysOverride,
                extraRowVisible: $existingRow->extraRowVisible ?? false,
            );
        }

        $generatedWeek = $existingWeek->withDraftContent(
            facilityDayNotices: $existingWeek->facilityDayNotices,
            employeeRows: $employeeRows,
        );

        // Record all final shifts into the cross-year rolling evaluator for subsequent weeks
        foreach ($activeStaff as $staff) {
            $staffKey = $staff->id->toString();
            for ($d = 1; $d <= 7; ++$d) {
                $finalEntry = $workingDaysByStaff[$staffKey][$d] ?? null;
                if ($finalEntry === null || !$this->hasExistingShift($finalEntry)) {
                    continue;
                }
                $dateYmd = $targetIsoWeek->weekday($d)->format('Y-m-d');
                $rollingEvaluator->recordDayEntryBlocks($staffKey, $dateYmd, $finalEntry);
                if ($this->entryCoversWindow($finalEntry, $lateWindowStart, $lateWindowEnd)) {
                    $rollingEvaluator->recordShift($staffKey, 'late', $dateYmd, $d === 5);
                }
                if ($earlyWindow !== null && $this->entryCoversWindow($finalEntry, $earlyWindow[0], $earlyWindow[1])) {
                    $rollingEvaluator->recordShift($staffKey, 'early', $dateYmd, false);
                }
                if ($lateGapWindow !== null && $this->entryCoversWindow($finalEntry, $lateGapWindow[0], $lateGapWindow[1])) {
                    $rollingEvaluator->recordShift($staffKey, 'late_gap', $dateYmd, false);
                }
            }
        }

        // Evaluate soft preferences (preferredWeekdays)
        $preferencesFulfilled = 0;
        $preferencesMissed = 0;
        foreach ($activeStaff as $staff) {
            if (!$this->isStaffInScope($staff, $allowedAreaIds)) {
                continue;
            }
            $staffKey = $staff->id->toString();
            $profile = $profilesByStaff[$staffKey];
            if (!$profile->autoScheduleEnabled) {
                continue;
            }

            foreach ($profile->shiftAllowances as $allowance) {
                if ($allowance->preferredWeekdays === [] || $allowance->maxPerWeek === 0) {
                    continue;
                }

                $shiftType = $this->findShiftTypeByIdFromTypes($allowance->shiftTypeId, $earlyShiftType, $lateShiftType, $lateGapShiftType);
                if ($shiftType === null) {
                    continue;
                }
                $stStart = $this->shiftTypeStart($shiftType);
                $stEnd = $this->shiftTypeEnd($shiftType);

                foreach ($allowance->preferredWeekdays as $prefDay) {
                    if ($isHolidayDay[$prefDay] || !$profile->allowsWeekday($prefDay)) {
                        continue;
                    }
                    $existingBefore = $existingRowsByStaff[$staffKey]->days[$prefDay] ?? null;
                    if ($this->isProtectedAbsence($existingBefore)) {
                        continue;
                    }

                    $finalDay = $workingDaysByStaff[$staffKey][$prefDay] ?? null;
                    if ($finalDay !== null && $this->entryCoversWindow($finalDay, $stStart, $stEnd)) {
                        ++$preferencesFulfilled;
                        $infoNotes[] = sprintf(
                            'KW %d %s: Wunschschicht "%s" fuer %s beruecksichtigt.',
                            $weekNumber,
                            self::WEEKDAY_LABELS[$prefDay],
                            $shiftType->name,
                            $staff->displayName,
                        );
                    } else {
                        ++$preferencesMissed;
                    }
                }
            }
        }

        // Run StaffingCoverageEvaluator on the generated draft week
        $coverageReport = $this->coverageEvaluator->evaluate(
            weekSchedule: $generatedWeek,
            staffMembers: $allStaff,
            rules: $activeRules,
            areaNamesById: $areaNamesById,
            planningYear: $planningYear,
        );

        $coverageExplanations = [];
        foreach ($coverageReport->findings as $finding) {
            if ($finding->status !== CoverageStatus::Violation && $finding->status !== CoverageStatus::BelowIdeal) {
                continue;
            }

            $issueSummaries = [];
            foreach ($finding->issues as $issue) {
                $issueSummaries[] = $issue->formatSummary();
            }

            $statusLabel = $finding->status === CoverageStatus::Violation ? 'Verstoss' : 'Unter Ideal';
            $message = sprintf(
                'KW %d %s - %s (%s, %s) [%s]: %s',
                $weekNumber,
                self::WEEKDAY_LABELS[$finding->dayOfWeek],
                $finding->ruleName,
                $finding->scopeLabel(),
                $finding->timeRangeLabel(),
                $statusLabel,
                $issueSummaries !== [] ? implode('; ', $issueSummaries) : 'Besetzung nicht vollstaendig erreicht',
            );
            $coverageExplanations[] = $message;
            $weekNotes[] = $message;
        }

        foreach ($this->collectHardShortfallInfoNotes(
            weekNumber: $weekNumber,
            isMultiWeek: $isMultiWeek,
            includeWeekend: $includeWeekend,
            targetIsoWeek: $targetIsoWeek,
            weekMonthKeys: $weekMonthKeys,
            coverageReport: $coverageReport,
            activeRules: $activeRules,
            earlyRules: $earlyRules,
            lateRules: $lateRules,
            lateGapRules: $lateGapRules,
            earlyShiftType: $earlyShiftType,
            lateShiftType: $lateShiftType,
            lateGapShiftType: $lateGapShiftType,
            shiftTypesById: $shiftTypesById,
            activeStaff: $activeStaff,
            allowedAreaIds: $allowedAreaIds,
            profilesByStaff: $profilesByStaff,
            resolvedRulesByStaff: $resolvedRulesByStaff,
            resolvedWeeksByStaff: $resolvedWeeksByStaff,
            durationsByStaffDay: $durationsByStaffDay,
            dailyQualifiedByStaff: $dailyQualifiedByStaff,
            dailyMinorByStaff: $dailyMinorByStaff,
            policy: $policy,
            workingDaysByStaff: $workingDaysByStaff,
            earlyCountByStaff: $earlyCountByStaff,
            lateCountByStaff: $lateCountByStaff,
            lateGapCountByStaff: $lateGapCountByStaff,
            monthlyPhaseCounts: $monthlyPhaseCounts,
            monthlyWeekdayPhaseCounts: $monthlyWeekdayPhaseCounts,
            rollingEvaluator: $rollingEvaluator,
            prevWeekLastEnds: $prevWeekLastEnds,
            existingEventsByStaffDay: $existingEventsByStaffDay,
            resolvedUnifiedFairnessRules: $resolvedUnifiedFairnessRules,
        ) as $shortfallNote) {
            $infoNotes[] = $shortfallNote;
        }

        return [
            'draftWeek' => new AutoScheduleDraftWeek(
                weekNumber: $weekNumber,
                schedule: $generatedWeek,
                coverageReport: $coverageReport,
                assignedShifts: $assignedShifts,
                preservedAbsences: $preservedAbsences,
                preservedExistingShifts: $preservedExisting,
                notes: $weekNotes,
            ),
            'assignedShifts' => $assignedShifts,
            'preservedAbsences' => $preservedAbsences,
            'preservedHolidays' => $preservedHolidays,
            'preservedExisting' => $preservedExisting,
            'preferencesFulfilled' => $preferencesFulfilled,
            'preferencesMissed' => $preferencesMissed,
            'fairnessWarnings' => $fairnessWarnings,
            'coverageExplanations' => $coverageExplanations,
            'infoNotes' => $infoNotes,
        ];
    }

    /**
     * @param list<StaffMemberRecord>                         $activeStaff
     * @param array<string, EmployeeSchedulingProfileRecord>  $profilesByStaff
     * @param list<StaffingRuleRecord>                        $activeRules
     * @param list<AreaId>                                    $allowedAreaIds
     * @param array<string, EmployeeWeekRecord>               $existingRowsByStaff
     * @param array<string, array<int, DayEntryRecord>>       $workingDaysByStaff
     * @param array<string, array<int, bool>>                 $schedulable
     * @param array<string, int>                              $consumedExternalWorkdays
     * @param array<string, array<int, list<DayEventRecord>>> $existingEventsByStaffDay
     */
    private function assignNonFacilityDays(
        int $weekNumber,
        array $activeStaff,
        array $profilesByStaff,
        array $activeRules,
        array $allowedAreaIds,
        array $existingRowsByStaff,
        array &$workingDaysByStaff,
        array &$schedulable,
        array &$consumedExternalWorkdays,
        array $existingEventsByStaffDay = [],
        int $variationSeed = 0,
    ): void {
        foreach ($activeStaff as $staff) {
            $rule = $staff->nonFacilityDayRule;
            if ($rule === null || $rule->daysPerWeek <= 0) {
                continue;
            }

            if (!$this->isStaffInScope($staff, $allowedAreaIds)) {
                continue;
            }

            $staffKey = $staff->id->toString();
            if (!$profilesByStaff[$staffKey]->autoScheduleEnabled) {
                continue;
            }

            $alreadyAssigned = 0;
            for ($d = 1; $d <= 5; ++$d) {
                $existing = $workingDaysByStaff[$staffKey][$d] ?? null;
                if ($existing === null) {
                    continue;
                }
                if ($rule->kind === NonFacilityDayKind::ExternalWorkDay && $rule->matchesDayNote($existing->dayNote)) {
                    ++$alreadyAssigned;
                } elseif (
                    $rule->kind === NonFacilityDayKind::Frei
                    && $this->absenceCatalog->classify($existing->dayNote) === AbsenceCategory::NonWorkingDayTargetReduction
                ) {
                    ++$alreadyAssigned;
                }
            }

            $needed = max(0, $rule->daysPerWeek - $alreadyAssigned);
            if ($needed === 0) {
                continue;
            }

            $rawCandidates = match ($rule->mode) {
                NonFacilityDayMode::Fixed => $rule->fixedWeekdays,
                NonFacilityDayMode::AutoFromSelection => $rule->candidateWeekdays,
                NonFacilityDayMode::AutoOptimal => [1, 2, 3, 4, 5],
            };

            $candidates = array_values(array_filter(
                $rawCandidates,
                static fn (int $d): bool => $schedulable[$staffKey][$d] ?? false,
            ));

            if ($candidates === []) {
                continue;
            }

            if ($rule->mode !== NonFacilityDayMode::Fixed) {
                // Score candidate days by staffing surplus (prefer days where removing this employee causes least deficit)
                $scores = [];
                foreach ($candidates as $day) {
                    $availablePeers = 0;
                    foreach ($activeStaff as $other) {
                        $otherKey = $other->id->toString();
                        if ($otherKey === $staffKey) {
                            continue;
                        }
                        if ($staff->areaId !== null && ($other->areaId === null || !$other->areaId->equals($staff->areaId))) {
                            continue;
                        }
                        $otherEntry = $workingDaysByStaff[$otherKey][$day] ?? null;
                        if (
                            ($schedulable[$otherKey][$day] ?? false)
                            || ($otherEntry !== null && $this->hasExistingShift($otherEntry) && !$this->isFullAbsence($otherEntry) && !$this->employmentResolver->matchesExternalWorkDay($other, $otherEntry->dayNote))
                        ) {
                            ++$availablePeers;
                        }
                    }

                    $maxMinStaff = 0;
                    $totalRuleDemand = 0;
                    foreach ($activeRules as $sRule) {
                        if (!in_array($day, $sRule->weekdays, true) || !$this->staffMatchesRuleScope($staff, $sRule)) {
                            continue;
                        }
                        $maxMinStaff = max($maxMinStaff, $sRule->minStaff);
                        $duration = (($sRule->endHour * 60) + $sRule->endMinute) - (($sRule->startHour * 60) + $sRule->startMinute);
                        $totalRuleDemand += max(0, $duration) * $sRule->minStaff;
                    }

                    $surplus = $availablePeers - $maxMinStaff;
                    $tieBreaker = $variationSeed > 0
                        ? $this->deterministicVariationHash($variationSeed, sprintf('nonfac|%d|%s|%d', $weekNumber, $staffKey, $day))
                        : -$day;
                    $scores[$day] = [$surplus, -$totalRuleDemand, $tieBreaker];
                }

                usort($candidates, static fn (int $a, int $b): int => $scores[$b] <=> $scores[$a]);
            }

            $chosen = array_slice($candidates, 0, $needed);
            foreach ($chosen as $day) {
                $existingDay = $existingRowsByStaff[$staffKey]->days[$day] ?? null;
                $workingDaysByStaff[$staffKey][$day] = $this->buildPreservingDayEntry(
                    dayOfWeek: $day,
                    existingDay: $existingDay,
                    block1: null,
                    block2: null,
                    dayNote: $rule->label,
                    fallbackDayEvents: $existingEventsByStaffDay[$staffKey][$day] ?? [],
                    autoGenerated: true,
                );
                $schedulable[$staffKey][$day] = false;
                if ($rule->kind === NonFacilityDayKind::ExternalWorkDay) {
                    ++$consumedExternalWorkdays[$staffKey];
                }
            }
        }
    }

    /**
     * Places HybridFlextime day rules before regular Kita shift assignment:
     * 1. Locks all FixedWeekday rules onto their exact weekdays (skipping protected manual shifts/absences/holidays).
     * 2. Evaluates all FlexibleChoice rules and selects allowed weekday(s) with highest staffing surplus / lowest deficit,
     *    respecting variationSeed for deterministic alternative exploration.
     *
     * @param list<StaffMemberRecord>                         $activeStaff
     * @param array<string, EmployeeSchedulingProfileRecord>  $profilesByStaff
     * @param list<StaffingRuleRecord>                        $activeRules
     * @param list<AreaId>                                    $allowedAreaIds
     * @param array<string, EmployeeWeekRecord>               $existingRowsByStaff
     * @param array<string, array<int, DayEntryRecord>>       $workingDaysByStaff
     * @param array<string, array<int, bool>>                 $schedulable
     * @param array<string, int>                              $consumedNonExternalWorkdays
     * @param array<string, array<int, list<DayEventRecord>>> $existingEventsByStaffDay
     */
    private function assignHybridFlextimeDays(
        int $weekNumber,
        array $activeStaff,
        array $profilesByStaff,
        array $activeRules,
        array $allowedAreaIds,
        array $existingRowsByStaff,
        array &$workingDaysByStaff,
        array &$schedulable,
        array &$consumedNonExternalWorkdays,
        array $existingEventsByStaffDay = [],
        int $variationSeed = 0,
    ): int {
        $assignedFlextimeDays = 0;

        foreach ($activeStaff as $staff) {
            if (!$staff->flextimeConfig->isHybridFlextime()) {
                continue;
            }

            if (!$this->isStaffInScope($staff, $allowedAreaIds)) {
                continue;
            }

            $staffKey = $staff->id->toString();
            if (!$profilesByStaff[$staffKey]->autoScheduleEnabled) {
                continue;
            }

            // Step 1: Lock all FixedWeekday flextime rules onto their exact weekdays
            foreach ($staff->flextimeConfig->fixedRules() as $rule) {
                $day = $rule->fixedWeekday;
                if ($day === null || !($schedulable[$staffKey][$day] ?? false)) {
                    continue;
                }

                $existingDay = $existingRowsByStaff[$staffKey]->days[$day] ?? null;
                $workingDaysByStaff[$staffKey][$day] = $this->buildPreservingDayEntry(
                    dayOfWeek: $day,
                    existingDay: $existingDay,
                    block1: null,
                    block2: null,
                    dayNote: $this->preserveNonAbsenceNote($existingDay),
                    fallbackDayEvents: $existingEventsByStaffDay[$staffKey][$day] ?? [],
                    autoGenerated: true,
                    isFlextimeDay: true,
                    flextimeLabel: $rule->label,
                );
                $schedulable[$staffKey][$day] = false;
                $consumedNonExternalWorkdays[$staffKey] = ($consumedNonExternalWorkdays[$staffKey] ?? 0) + 1;
                ++$assignedFlextimeDays;
            }

            // Step 2: Evaluate all FlexibleChoice rules and pick highest-surplus candidate weekdays
            foreach ($staff->flextimeConfig->flexibleRules() as $rule) {
                $alreadyMatched = 0;
                $normalizedRuleLabel = mb_strtolower($rule->label);
                foreach ($rule->allowedWeekdays as $candidateDay) {
                    $existing = $workingDaysByStaff[$staffKey][$candidateDay] ?? null;
                    if (
                        $existing !== null
                        && $existing->isFlextimeDay
                        && mb_strtolower($existing->flextimeLabel) === $normalizedRuleLabel
                    ) {
                        ++$alreadyMatched;
                    }
                }

                $needed = max(0, $rule->daysPerWeek - $alreadyMatched);
                if ($needed === 0) {
                    continue;
                }

                $candidates = array_values(array_filter(
                    $rule->allowedWeekdays,
                    static fn (int $d): bool => $schedulable[$staffKey][$d] ?? false,
                ));

                if ($candidates === []) {
                    continue;
                }

                $scores = [];
                foreach ($candidates as $day) {
                    $availablePeers = 0;
                    foreach ($activeStaff as $other) {
                        $otherKey = $other->id->toString();
                        if ($otherKey === $staffKey || $other->flextimeConfig->isFullFlextime()) {
                            continue;
                        }
                        if ($staff->areaId !== null && ($other->areaId === null || !$other->areaId->equals($staff->areaId))) {
                            continue;
                        }
                        $otherEntry = $workingDaysByStaff[$otherKey][$day] ?? null;
                        if (
                            ($schedulable[$otherKey][$day] ?? false)
                            || (
                                $otherEntry !== null
                                && !$otherEntry->isFlextimeDay
                                && $this->hasExistingShift($otherEntry)
                                && !$this->isFullAbsence($otherEntry)
                                && !$this->employmentResolver->matchesExternalWorkDay($other, $otherEntry->dayNote)
                            )
                        ) {
                            ++$availablePeers;
                        }
                    }

                    $maxMinStaff = 0;
                    $totalRuleDemand = 0;
                    foreach ($activeRules as $sRule) {
                        if (!in_array($day, $sRule->weekdays, true) || !$this->staffMatchesRuleScope($staff, $sRule)) {
                            continue;
                        }
                        $maxMinStaff = max($maxMinStaff, $sRule->minStaff);
                        $duration = (($sRule->endHour * 60) + $sRule->endMinute) - (($sRule->startHour * 60) + $sRule->startMinute);
                        $totalRuleDemand += max(0, $duration) * $sRule->minStaff;
                    }

                    $surplus = $availablePeers - $maxMinStaff;
                    $tieBreaker = $variationSeed > 0
                        ? $this->deterministicVariationHash($variationSeed, sprintf('flextime|%d|%s|%s|%d', $weekNumber, $staffKey, $rule->id, $day))
                        : -$day;
                    $scores[$day] = [$surplus, -$totalRuleDemand, $tieBreaker];
                }

                usort($candidates, static fn (int $a, int $b): int => $scores[$b] <=> $scores[$a]);

                foreach (array_slice($candidates, 0, $needed) as $day) {
                    $existingDay = $existingRowsByStaff[$staffKey]->days[$day] ?? null;
                    $workingDaysByStaff[$staffKey][$day] = $this->buildPreservingDayEntry(
                        dayOfWeek: $day,
                        existingDay: $existingDay,
                        block1: null,
                        block2: null,
                        dayNote: $this->preserveNonAbsenceNote($existingDay),
                        fallbackDayEvents: $existingEventsByStaffDay[$staffKey][$day] ?? [],
                        autoGenerated: true,
                        isFlextimeDay: true,
                        flextimeLabel: $rule->label,
                    );
                    $schedulable[$staffKey][$day] = false;
                    $consumedNonExternalWorkdays[$staffKey] = ($consumedNonExternalWorkdays[$staffKey] ?? 0) + 1;
                    ++$assignedFlextimeDays;
                }
            }
        }

        return $assignedFlextimeDays;
    }

    /**
     * @param array<int, DayEntryRecord> $workingDays
     * @param array<int, bool>           $schedulableDays
     * @param list<StaffingRuleRecord>   $activeRules
     *
     * @return array{0: array<int, DailyShiftDuration>, 1: int}
     */
    private function resolveWeeklyStaffDurations(
        StaffMemberRecord $staff,
        ResolvedWeekContract $resolvedWeek,
        ?EmployeeWeekRecord $existingRow,
        array $workingDays,
        array $schedulableDays,
        int $consumedNonExternalWorkdays,
        int $consumedExternalWorkdays,
        array $activeRules,
        BreakCalculationMode $breakMode,
        bool $enforceMaxDailyWorkTime,
        bool $includeWeekend = false,
    ): array {
        $zeroDuration = new DailyShiftDuration(0, 0, 0, 0, false);
        /** @var array<int, DailyShiftDuration> $dayDurations */
        $dayDurations = [
            1 => $zeroDuration,
            2 => $zeroDuration,
            3 => $zeroDuration,
            4 => $zeroDuration,
            5 => $zeroDuration,
            6 => $zeroDuration,
            7 => $zeroDuration,
        ];

        $schedulableList = [];
        for ($d = 1; $d <= 5; ++$d) {
            if ($schedulableDays[$d] ?? false) {
                $schedulableList[] = $d;
            }
        }

        if ($resolvedWeek->isWholeWeekInactive) {
            return [$dayDurations, 0];
        }

        if ($includeWeekend) {
            for ($d = 6; $d <= 7; ++$d) {
                if (!$resolvedWeek->dailyActive[$d]) {
                    continue;
                }
                $dayDurations[$d] = $this->durationCalculator->calculate(
                    staff: $staff,
                    breakMode: $breakMode,
                    existingRow: $existingRow,
                    enforceMaxDailyWorkTime: $enforceMaxDailyWorkTime,
                    isMinorOverride: $resolvedWeek->dailyIsMinor[$d],
                    weeklyHoursOverride: $resolvedWeek->dailyContracts[$d]->weeklyHours,
                    weeklyWorkDaysOverride: ($existingRow !== null && $existingRow->weeklyWorkDaysOverride !== null)
                        ? $existingRow->weeklyWorkDaysOverride
                        : $resolvedWeek->dailyContracts[$d]->weeklyWorkDays,
                );
            }
        }

        $primaryContract = $resolvedWeek->primaryContract();

        if ($primaryContract->distributionMode === DailyDistributionMode::CustomFixed) {
            $remainingCount = 0;
            for ($d = 1; $d <= 5; ++$d) {
                if (!$resolvedWeek->dailyActive[$d]) {
                    continue;
                }
                $dayContract = $resolvedWeek->dailyContracts[$d];
                $hours = $dayContract->fixedWeekdayHours[$d] ?? 0.0;
                if ($hours <= 0.0) {
                    continue;
                }
                $dur = $this->durationCalculator->calculateForTargetNetMinutes(
                    rawTargetNetMinutes: (int) round($hours * 60.0),
                    isMinor: $resolvedWeek->dailyIsMinor[$d],
                    breakMode: $breakMode,
                    enforceMaxDailyWorkTime: $enforceMaxDailyWorkTime,
                );
                $dayDurations[$d] = $dur;
                if (($schedulableDays[$d] ?? false) && $dur->grossMinutes > 0) {
                    ++$remainingCount;
                }
            }

            return [$dayDurations, $remainingCount];
        }

        if ($primaryContract->distributionMode === DailyDistributionMode::CustomFlexiblePool) {
            $pool = $primaryContract->flexibleDailyHourPool;
            rsort($pool, \SORT_NUMERIC);

            $consumedTotal = $consumedNonExternalWorkdays + $consumedExternalWorkdays;
            if ($consumedTotal > 0 && $pool !== []) {
                $removeCount = min($consumedTotal, count($pool));
                $pool = array_slice($pool, 0, count($pool) - $removeCount);
            }

            // Rank schedulable days by total staffing rule demand (longest shifts on highest-demand days)
            $rankedDays = $schedulableList;
            $demandByDay = [];
            foreach ($rankedDays as $day) {
                $demand = 0;
                foreach ($activeRules as $rule) {
                    if (!in_array($day, $rule->weekdays, true) || !$this->staffMatchesRuleScope($staff, $rule)) {
                        continue;
                    }
                    $duration = (($rule->endHour * 60) + $rule->endMinute) - (($rule->startHour * 60) + $rule->startMinute);
                    $demand += max(0, $duration) * $rule->minStaff;
                }
                $demandByDay[$day] = $demand;
            }
            usort($rankedDays, static fn (int $a, int $b): int => [$demandByDay[$b] ?? 0, $a] <=> [$demandByDay[$a] ?? 0, $b]);

            $assignCount = min(count($pool), count($rankedDays));
            for ($i = 0; $i < $assignCount; ++$i) {
                $day = $rankedDays[$i];
                $hours = $pool[$i];
                $dayDurations[$day] = $this->durationCalculator->calculateForTargetNetMinutes(
                    rawTargetNetMinutes: (int) round($hours * 60.0),
                    isMinor: $resolvedWeek->dailyIsMinor[$day],
                    breakMode: $breakMode,
                    enforceMaxDailyWorkTime: $enforceMaxDailyWorkTime,
                    effectiveWorkdays: count($primaryContract->flexibleDailyHourPool),
                );
            }

            return [$dayDurations, $assignCount];
        }

        // Standard Even distribution (with NonFacilityDayRule support)
        $rule = $staff->nonFacilityDayRule;
        $baseWorkdays = ($existingRow !== null && $existingRow->weeklyWorkDaysOverride !== null)
            ? $existingRow->weeklyWorkDaysOverride
            : $resolvedWeek->baseWeeklyWorkDays;

        if ($rule !== null && $rule->kind === NonFacilityDayKind::ExternalWorkDay && $consumedExternalWorkdays > 0) {
            $externalHoursPerDay = $rule->externalWorkHours ?? ($primaryContract->weeklyHours / max(1, $baseWorkdays));
            $targetFacilityDays = max(0, $baseWorkdays - $consumedExternalWorkdays);
            for ($d = 1; $d <= 5; ++$d) {
                if (!$resolvedWeek->dailyActive[$d]) {
                    continue;
                }
                $dayWeeklyHours = $resolvedWeek->dailyContracts[$d]->weeklyHours;
                $remainingHours = max(0.0, $dayWeeklyHours - ($consumedExternalWorkdays * $externalHoursPerDay));
                $rawNet = $targetFacilityDays > 0 ? (int) round(($remainingHours * 60.0) / $targetFacilityDays) : 0;
                $dayDurations[$d] = $this->durationCalculator->calculateForTargetNetMinutes(
                    rawTargetNetMinutes: $rawNet,
                    isMinor: $resolvedWeek->dailyIsMinor[$d],
                    breakMode: $breakMode,
                    enforceMaxDailyWorkTime: $enforceMaxDailyWorkTime,
                    effectiveWorkdays: $targetFacilityDays,
                );
            }

            return [$dayDurations, max(0, $targetFacilityDays - $consumedNonExternalWorkdays)];
        }

        if ($rule !== null && $rule->kind === NonFacilityDayKind::Frei) {
            $freiDays = 0;
            for ($d = 1; $d <= 5; ++$d) {
                $entry = $workingDays[$d] ?? null;
                if ($entry !== null && $this->absenceCatalog->classify($entry->dayNote) === AbsenceCategory::NonWorkingDayTargetReduction) {
                    ++$freiDays;
                }
            }
            $targetFacilityDays = min($baseWorkdays, max(0, 5 - $freiDays));
            for ($d = 1; $d <= 5; ++$d) {
                if (!$resolvedWeek->dailyActive[$d]) {
                    continue;
                }
                $dayWeeklyHours = $resolvedWeek->dailyContracts[$d]->weeklyHours;
                $rawNet = $targetFacilityDays > 0 ? (int) round(($dayWeeklyHours * 60.0) / $targetFacilityDays) : 0;
                $dayDurations[$d] = $this->durationCalculator->calculateForTargetNetMinutes(
                    rawTargetNetMinutes: $rawNet,
                    isMinor: $resolvedWeek->dailyIsMinor[$d],
                    breakMode: $breakMode,
                    enforceMaxDailyWorkTime: $enforceMaxDailyWorkTime,
                    effectiveWorkdays: $targetFacilityDays,
                );
            }

            return [$dayDurations, max(0, $targetFacilityDays - $consumedNonExternalWorkdays)];
        }

        $effectiveWorkdaysRef = 0;
        for ($d = 1; $d <= 5; ++$d) {
            if (!$resolvedWeek->dailyActive[$d]) {
                continue;
            }
            $dur = $this->durationCalculator->calculate(
                staff: $staff,
                breakMode: $breakMode,
                existingRow: $existingRow,
                enforceMaxDailyWorkTime: $enforceMaxDailyWorkTime,
                isMinorOverride: $resolvedWeek->dailyIsMinor[$d],
                weeklyHoursOverride: $resolvedWeek->dailyContracts[$d]->weeklyHours,
                weeklyWorkDaysOverride: ($existingRow !== null && $existingRow->weeklyWorkDaysOverride !== null)
                    ? $existingRow->weeklyWorkDaysOverride
                    : $resolvedWeek->dailyContracts[$d]->weeklyWorkDays,
            );
            $dayDurations[$d] = $dur;
            if ($effectiveWorkdaysRef === 0) {
                $effectiveWorkdaysRef = $dur->effectiveWorkdays;
            }
        }

        return [$dayDurations, max(0, $effectiveWorkdaysRef - $consumedNonExternalWorkdays)];
    }

    /**
     * Phase 0: Assigns configured rolling roster tracks in fixed weekly rotation order,
     * automatically skipping unavailable/rule-excluded/limit-reached staff without double-punishing next week.
     *
     * @param list<RollingRotationRecord>                                                     $activeRollingTracks
     * @param array<string, ShiftTypeRecord>                                                  $shiftTypesById
     * @param array<string, StaffMemberRecord>                                                $activeStaffById
     * @param array<string, EmployeeSchedulingProfileRecord>                                  $profilesByStaff
     * @param array<string, ResolvedEmployeeRules>                                            $resolvedRulesByStaff
     * @param array<string, ResolvedWeekContract>                                             $resolvedWeeksByStaff
     * @param array<string, array<int, DailyShiftDuration>>                                   $durationsByStaffDay
     * @param array<string, array<int, bool>>                                                 $dailyMinorByStaff
     * @param list<AreaId>                                                                    $allowedAreaIds
     * @param array<int, bool>                                                                $isHolidayDay
     * @param array<int, string>                                                              $weekMonthKeys
     * @param array<string, array<int, DayEntryRecord>>                                       $workingDaysByStaff
     * @param array<string, array<int, bool>>                                                 $schedulable
     * @param array<string, int>                                                              $remainingWorkdays
     * @param array<string, int>                                                              $earlyCountByStaff
     * @param array<string, int>                                                              $lateCountByStaff
     * @param array<string, int>                                                              $lateGapCountByStaff
     * @param array<'early'|'late'|'late_gap', array<string, array<string, int>>>             $monthlyPhaseCounts
     * @param array<'early'|'late'|'late_gap', array<string, array<int, array<string, int>>>> $monthlyWeekdayPhaseCounts
     * @param array<string, array{dayOfWeek: int, endMinutes: int}>                           $prevWeekLastEnds
     * @param ?array{0: int, 1: int}                                                          $earlyWindow
     * @param ?array{0: int, 1: int}                                                          $lateGapWindow
     * @param array<string, array<int, list<DayEventRecord>>>                                 $existingEventsByStaffDay
     * @param array<string, EmployeeWeekRecord>                                               $existingRowsByStaff
     * @param list<string>                                                                    $infoNotes
     * @param list<string>                                                                    $weekNotes
     * @param list<array{rule: FairnessLimitRuleRecord, start: int, end: int}>                $resolvedUnifiedFairnessRules
     */
    private function assignRollingRosterTracks(
        int $planningYear,
        IsoWeek $targetIsoWeek,
        array $activeRollingTracks,
        array $shiftTypesById,
        array $activeStaffById,
        array $profilesByStaff,
        array $resolvedRulesByStaff,
        array $resolvedWeeksByStaff,
        array $durationsByStaffDay,
        array $dailyMinorByStaff,
        ?ShiftTypeRecord $earlyShiftType,
        ?ShiftTypeRecord $lateShiftType,
        ?ShiftTypeRecord $lateGapShiftType,
        FairnessPolicyRecord $policy,
        array $allowedAreaIds,
        array $isHolidayDay,
        array $weekMonthKeys,
        array &$workingDaysByStaff,
        array &$schedulable,
        array &$remainingWorkdays,
        array &$earlyCountByStaff,
        array &$lateCountByStaff,
        array &$lateGapCountByStaff,
        array &$monthlyPhaseCounts,
        array &$monthlyWeekdayPhaseCounts,
        RollingShiftCountEvaluator $rollingEvaluator,
        array $prevWeekLastEnds,
        int $lateWindowStart,
        int $lateWindowEnd,
        ?array $earlyWindow,
        ?array $lateGapWindow,
        array $existingEventsByStaffDay,
        array $existingRowsByStaff,
        array &$infoNotes,
        array &$weekNotes,
        array $resolvedUnifiedFairnessRules = [],
    ): int {
        $assigned = 0;

        /** @var array<string, string> $staffNamesById */
        $staffNamesById = [];
        foreach ($activeStaffById as $staffKey => $member) {
            $staffNamesById[$staffKey] = $member->displayName;
        }

        foreach ($activeRollingTracks as $track) {
            $trackStart = ($track->startHour * 60) + $track->startMinute;
            $trackEnd = ($track->endHour * 60) + $track->endMinute;
            $trackShiftType = $track->shiftTypeId !== null ? ($shiftTypesById[$track->shiftTypeId] ?? null) : null;
            $isLateAnchored = $trackEnd >= $lateWindowEnd || ($lateGapWindow !== null && $trackEnd >= $lateGapWindow[1]);

            foreach ($track->weekdays as $dayOfWeek) {
                if ($dayOfWeek > 5 || ($isHolidayDay[$dayOfWeek] ?? false)) {
                    continue;
                }

                $referenceDate = $targetIsoWeek->weekday($dayOfWeek);
                $monthKey = $weekMonthKeys[$dayOfWeek];
                /** @var array<string, ShiftBlockRecord> $candidateBlocks */
                $candidateBlocks = [];

                $resolution = $this->rollingRosterResolver->resolveSlot(
                    track: $track,
                    targetWeek: $targetIsoWeek,
                    fallbackAnchorYear: $planningYear,
                    dayOfWeek: $dayOfWeek,
                    evaluateCandidate: function (StaffId $candidateId) use (
                        $activeStaffById,
                        $allowedAreaIds,
                        $workingDaysByStaff,
                        $resolvedWeeksByStaff,
                        $profilesByStaff,
                        $resolvedRulesByStaff,
                        $schedulable,
                        $remainingWorkdays,
                        $durationsByStaffDay,
                        $dailyMinorByStaff,
                        $dayOfWeek,
                        $referenceDate,
                        $monthKey,
                        $trackStart,
                        $trackEnd,
                        $trackShiftType,
                        $earlyShiftType,
                        $lateShiftType,
                        $lateGapShiftType,
                        $isLateAnchored,
                        $policy,
                        $lateCountByStaff,
                        $monthlyPhaseCounts,
                        $monthlyWeekdayPhaseCounts,
                        $rollingEvaluator,
                        $prevWeekLastEnds,
                        $lateWindowStart,
                        $lateWindowEnd,
                        $earlyWindow,
                        $lateGapWindow,
                        $existingEventsByStaffDay,
                        $resolvedUnifiedFairnessRules,
                        &$candidateBlocks,
                    ): array {
                        $staffKey = $candidateId->toString();
                        $staff = $activeStaffById[$staffKey] ?? null;
                        if ($staff === null) {
                            return ['status' => 'skip', 'reason' => 'nicht aktiv'];
                        }

                        if (!$this->isStaffInScope($staff, $allowedAreaIds)) {
                            return ['status' => 'skip', 'reason' => 'anderer Bereich'];
                        }

                        $existingEntry = $workingDaysByStaff[$staffKey][$dayOfWeek] ?? null;
                        if ($existingEntry !== null && $this->hasExistingShift($existingEntry)) {
                            if ($this->entryCoversWindow($existingEntry, $trackStart, $trackEnd)) {
                                return ['status' => 'satisfied'];
                            }

                            return ['status' => 'skip', 'reason' => 'bereits manuell/fixiert belegt'];
                        }

                        if ($existingEntry !== null && $this->isProtectedAbsence($existingEntry)) {
                            return ['status' => 'skip', 'reason' => $this->neutralizeRollingAbsenceReason($existingEntry->dayNote)];
                        }

                        $resolvedWeek = $resolvedWeeksByStaff[$staffKey];
                        if (!$resolvedWeek->dailyActive[$dayOfWeek]) {
                            return ['status' => 'skip', 'reason' => 'inaktiv/Abordnung'];
                        }

                        $profile = $profilesByStaff[$staffKey];
                        if (!$profile->autoScheduleEnabled) {
                            return ['status' => 'skip', 'reason' => 'Auto-Planung deaktiviert'];
                        }

                        if (!$profile->allowsWeekday($dayOfWeek)) {
                            return ['status' => 'skip', 'reason' => 'Muss-Regel (Wochentag gesperrt)'];
                        }

                        if (!($schedulable[$staffKey][$dayOfWeek] ?? false)) {
                            return ['status' => 'skip', 'reason' => 'nicht verplanbar'];
                        }

                        if (($remainingWorkdays[$staffKey] ?? 0) <= 0) {
                            return ['status' => 'skip', 'reason' => 'Wochenarbeitstage ausgeschoepft'];
                        }

                        $grossMinutes = $durationsByStaffDay[$staffKey][$dayOfWeek]->grossMinutes;
                        if ($grossMinutes <= 0) {
                            return ['status' => 'skip', 'reason' => 'keine Arbeitszeit'];
                        }

                        $earliest = $profile->earliestStartMinutes();
                        $latest = $profile->latestEndMinutes();
                        if ($trackStart < $earliest || $trackEnd > $latest) {
                            return ['status' => 'skip', 'reason' => 'Muss-Regel (Zeitfenster)'];
                        }

                        $trackDuration = $trackEnd - $trackStart;
                        if ($grossMinutes >= $trackDuration) {
                            if ($isLateAnchored) {
                                $candEnd = $trackEnd;
                                $candStart = $candEnd - $grossMinutes;
                                if ($candStart < $earliest) {
                                    $candStart = $earliest;
                                    $candEnd = $candStart + $grossMinutes;
                                }
                            } else {
                                $candStart = $trackStart;
                                $candEnd = $candStart + $grossMinutes;
                                if ($candEnd > $latest) {
                                    $candEnd = $latest;
                                    $candStart = $candEnd - $grossMinutes;
                                }
                            }

                            if ($candStart < $earliest || $candEnd > $latest || $candStart > $trackStart || $candEnd < $trackEnd) {
                                return ['status' => 'skip', 'reason' => 'Muss-Regel (Zeitfenster)'];
                            }
                        } else {
                            if ($policy->enforceMaxDailyWorkTime) {
                                return ['status' => 'skip', 'reason' => 'Schicht laenger als Tageszeit'];
                            }
                            $candStart = $trackStart;
                            $candEnd = $trackEnd;
                        }

                        if ($trackShiftType !== null) {
                            $allowance = $profile->findShiftAllowance($trackShiftType->id);
                            if ($allowance !== null && (!$allowance->allowsWeekday($dayOfWeek) || $allowance->maxPerWeek === 0)) {
                                return ['status' => 'skip', 'reason' => 'Muss-Regel (Schichttyp gesperrt)'];
                            }
                        }

                        $coversLate = $candStart <= $lateWindowStart && $candEnd >= $lateWindowEnd;
                        $coversEarly = $earlyWindow !== null && $candStart <= $earlyWindow[0] && $candEnd >= $earlyWindow[1];
                        $coversLateGap = $lateGapWindow !== null && $candStart <= $lateGapWindow[0] && $candEnd >= $lateGapWindow[1];

                        $resolvedRules = $resolvedRulesByStaff[$staffKey];
                        $phaseTargets = [];
                        if ($coversLate) {
                            $phaseTargets['late'] = $lateShiftType->id ?? $trackShiftType?->id;
                        }
                        if ($coversEarly) {
                            $phaseTargets['early'] = $earlyShiftType->id ?? $trackShiftType?->id;
                        }
                        if ($coversLateGap) {
                            $phaseTargets['late_gap'] = $lateGapShiftType->id ?? $trackShiftType?->id;
                        }

                        foreach ($phaseTargets as $phaseKey => $phaseShiftTypeId) {
                            if ($phaseShiftTypeId !== null) {
                                $phaseAllowance = $profile->findShiftAllowance($phaseShiftTypeId);
                                if ($phaseAllowance !== null && (!$phaseAllowance->allowsWeekday($dayOfWeek) || $phaseAllowance->maxPerWeek === 0)) {
                                    return ['status' => 'skip', 'reason' => 'Muss-Regel (Schichttyp gesperrt)'];
                                }
                                foreach ($resolvedRules->hardRollingLimits as $hardLimit) {
                                    if ($hardLimit->shiftTypeId !== $phaseShiftTypeId) {
                                        continue;
                                    }
                                    if ($rollingEvaluator->countInPeriod($staffKey, $phaseKey, $referenceDate, $hardLimit->period) >= $hardLimit->maxCount) {
                                        return ['status' => 'skip', 'reason' => sprintf('Limit %s erreicht', $hardLimit->period->formatGerman())];
                                    }
                                }
                            }
                        }

                        if ($policy->limitRules !== null) {
                            foreach ($resolvedUnifiedFairnessRules as $unified) {
                                $uRule = $unified['rule'];
                                if (!$uRule->matchesWeekday($dayOfWeek)) {
                                    continue;
                                }
                                if ($candStart > $unified['start'] || $candEnd < $unified['end']) {
                                    continue;
                                }
                                $uCount = $rollingEvaluator->countMatchingWindow(
                                    staffKey: $staffKey,
                                    referenceDate: $referenceDate,
                                    period: $uRule->period,
                                    windowStart: $unified['start'],
                                    windowEnd: $unified['end'],
                                    weekdays: $uRule->weekdays,
                                );
                                if ($uRule->maxMust !== null && $uCount >= $uRule->maxMust) {
                                    return ['status' => 'skip', 'reason' => sprintf('Fairness-Muss-Limit (%s) erreicht', $uRule->period->formatGerman())];
                                }
                                if ($uRule->maxMust === null && $uRule->maxShould !== null && $uCount >= $uRule->maxShould) {
                                    return ['status' => 'skip', 'reason' => sprintf('Fairness-Soll-Limit (%s) erreicht', $uRule->period->formatGerman())];
                                }
                            }
                        } else {
                            if ($coversLate) {
                                $lateAllowance = $lateShiftType !== null ? $profile->findShiftAllowance($lateShiftType->id) : null;
                                $maxLateWeek = $lateAllowance !== null ? $lateAllowance->maxPerWeek : $policy->defaultMaxLateShiftsPerWeek;
                                if (($lateCountByStaff[$staffKey] ?? 0) >= $maxLateWeek) {
                                    return ['status' => 'skip', 'reason' => 'Wochenlimit Spaetdienst erreicht'];
                                }

                                $maxLateMonth = ($lateAllowance !== null && $lateAllowance->maxPerMonth !== null)
                                    ? $lateAllowance->maxPerMonth
                                    : $policy->defaultMaxLateShiftsPerMonth;
                                if ($maxLateMonth !== null && ($monthlyPhaseCounts['late'][$monthKey][$staffKey] ?? 0) >= $maxLateMonth) {
                                    return ['status' => 'skip', 'reason' => 'Monatslimit Spaetdienst erreicht'];
                                }

                                $maxLateWeekdayMonth = ($lateAllowance !== null && $lateAllowance->maxForWeekdayInMonth($dayOfWeek) !== null)
                                    ? $lateAllowance->maxForWeekdayInMonth($dayOfWeek)
                                    : $policy->defaultMaxLateShiftsForWeekdayInMonth($dayOfWeek);
                                if ($maxLateWeekdayMonth !== null && ($monthlyWeekdayPhaseCounts['late'][$monthKey][$dayOfWeek][$staffKey] ?? 0) >= $maxLateWeekdayMonth) {
                                    return ['status' => 'skip', 'reason' => 'Wochentag-Limit Spaetdienst erreicht'];
                                }

                                if ($lateAllowance?->rollingLimitCount === null && $lateAllowance?->maxPerMonth === null && $policy->defaultMaxLateShiftsLimit !== null && $policy->defaultLateShiftPeriod !== null) {
                                    if ($rollingEvaluator->countInPeriod($staffKey, 'late', $referenceDate, $policy->defaultLateShiftPeriod) >= $policy->defaultMaxLateShiftsLimit) {
                                        return ['status' => 'skip', 'reason' => sprintf('Limit %s erreicht', $policy->defaultLateShiftPeriod->formatGerman())];
                                    }
                                }

                                if ($dayOfWeek === 5) {
                                    $fridayPeriod = $policy->effectiveFridayLatePeriod();
                                    if ($rollingEvaluator->countPriorFridayLateInPeriod($staffKey, $referenceDate, $fridayPeriod) >= $policy->maxFridayLateShiftsPerRollingWeeks) {
                                        return ['status' => 'skip', 'reason' => sprintf('Freitags-Limit %s erreicht', $fridayPeriod->formatGerman())];
                                    }
                                }
                            }

                            if ($coversEarly) {
                                $earlyAllowance = $earlyShiftType !== null ? $profile->findShiftAllowance($earlyShiftType->id) : null;
                                if ($earlyAllowance?->rollingLimitCount === null) {
                                    $facilityEarlyLimit = $policy->effectiveEarlyShiftRollingLimit();
                                    if ($facilityEarlyLimit !== null && $rollingEvaluator->countInPeriod($staffKey, 'early', $referenceDate, $facilityEarlyLimit['period']) >= $facilityEarlyLimit['max']) {
                                        return ['status' => 'skip', 'reason' => sprintf('Limit %s erreicht', $facilityEarlyLimit['period']->formatGerman())];
                                    }
                                }
                            }
                        }

                        if (!$this->satisfiesRestPeriod(
                            dayOfWeek: $dayOfWeek,
                            candidateStart: $candStart,
                            candidateEnd: $candEnd,
                            isMinor: $dailyMinorByStaff[$staffKey][$dayOfWeek],
                            policy: $policy,
                            staffDays: $workingDaysByStaff[$staffKey],
                            prevWeekLastEnd: $prevWeekLastEnds[$staffKey] ?? null,
                        )) {
                            return ['status' => 'skip', 'reason' => $dailyMinorByStaff[$staffKey][$dayOfWeek] ? 'Ruhezeit < 12h' : 'Ruhezeit < 11h'];
                        }

                        if ($this->hasNonCoverageConflictWithWindow($existingEventsByStaffDay[$staffKey][$dayOfWeek] ?? [], $candStart, $candEnd)) {
                            return ['status' => 'skip', 'reason' => 'Terminkonflikt'];
                        }

                        $candidateBlocks[$staffKey] = $this->blockFromMinutes($candStart, $candEnd);

                        return ['status' => 'eligible'];
                    },
                    staffNamesById: $staffNamesById,
                );

                foreach ($resolution['infoNotes'] as $note) {
                    $infoNotes[] = $note;
                    $weekNotes[] = $note;
                }

                $winnerId = $resolution['assignedStaffId'];
                if ($winnerId === null) {
                    continue;
                }

                $winnerKey = $winnerId->toString();
                $block = $candidateBlocks[$winnerKey];
                $existingDay = $existingRowsByStaff[$winnerKey]->days[$dayOfWeek] ?? null;
                $trackNote = $track->dayNote !== '' ? $track->dayNote : $this->preserveNonAbsenceNote($existingDay);
                $entry = $this->buildPreservingDayEntry(
                    dayOfWeek: $dayOfWeek,
                    existingDay: $existingDay,
                    block1: $block,
                    block2: null,
                    dayNote: $trackNote,
                    fallbackDayEvents: $existingEventsByStaffDay[$winnerKey][$dayOfWeek] ?? [],
                    autoGenerated: true,
                );

                $workingDaysByStaff[$winnerKey][$dayOfWeek] = $entry;
                $schedulable[$winnerKey][$dayOfWeek] = false;
                --$remainingWorkdays[$winnerKey];
                ++$assigned;

                $dateYmd = $referenceDate->format('Y-m-d');
                $rollingEvaluator->recordShiftBlock(
                    $winnerKey,
                    $dateYmd,
                    ($block->startHour * 60) + $block->startMinute,
                    ($block->endHour * 60) + $block->endMinute,
                );
                if ($this->entryCoversWindow($entry, $lateWindowStart, $lateWindowEnd)) {
                    ++$lateCountByStaff[$winnerKey];
                    $monthlyPhaseCounts['late'][$monthKey][$winnerKey] = ($monthlyPhaseCounts['late'][$monthKey][$winnerKey] ?? 0) + 1;
                    $monthlyWeekdayPhaseCounts['late'][$monthKey][$dayOfWeek][$winnerKey] = ($monthlyWeekdayPhaseCounts['late'][$monthKey][$dayOfWeek][$winnerKey] ?? 0) + 1;
                    $rollingEvaluator->recordShift($winnerKey, 'late', $dateYmd, $dayOfWeek === 5);
                }
                if ($earlyWindow !== null && $this->entryCoversWindow($entry, $earlyWindow[0], $earlyWindow[1])) {
                    ++$earlyCountByStaff[$winnerKey];
                    $monthlyPhaseCounts['early'][$monthKey][$winnerKey] = ($monthlyPhaseCounts['early'][$monthKey][$winnerKey] ?? 0) + 1;
                    $monthlyWeekdayPhaseCounts['early'][$monthKey][$dayOfWeek][$winnerKey] = ($monthlyWeekdayPhaseCounts['early'][$monthKey][$dayOfWeek][$winnerKey] ?? 0) + 1;
                    $rollingEvaluator->recordShift($winnerKey, 'early', $dateYmd, false);
                }
                if ($lateGapWindow !== null && $this->entryCoversWindow($entry, $lateGapWindow[0], $lateGapWindow[1])) {
                    ++$lateGapCountByStaff[$winnerKey];
                    $monthlyPhaseCounts['late_gap'][$monthKey][$winnerKey] = ($monthlyPhaseCounts['late_gap'][$monthKey][$winnerKey] ?? 0) + 1;
                    $monthlyWeekdayPhaseCounts['late_gap'][$monthKey][$dayOfWeek][$winnerKey] = ($monthlyWeekdayPhaseCounts['late_gap'][$monthKey][$dayOfWeek][$winnerKey] ?? 0) + 1;
                    $rollingEvaluator->recordShift($winnerKey, 'late_gap', $dateYmd, false);
                }
            }
        }

        return $assigned;
    }

    /**
     * @param 'early'|'late'|'late_gap'                                                       $phase
     * @param list<StaffMemberRecord>                                                         $activeStaff
     * @param array<string, EmployeeSchedulingProfileRecord>                                  $profilesByStaff
     * @param array<string, ResolvedEmployeeRules>                                            $resolvedRulesByStaff
     * @param array<string, array<int, DailyShiftDuration>>                                   $durationsByStaffDay
     * @param array<string, array<int, bool>>                                                 $dailyQualifiedByStaff
     * @param array<string, array<int, bool>>                                                 $dailyMinorByStaff
     * @param list<StaffingRuleRecord>                                                        $activeRules
     * @param array<string, array<int, DayEntryRecord>>                                       $workingDaysByStaff
     * @param array<string, array<int, bool>>                                                 $schedulable
     * @param array<string, int>                                                              $remainingWorkdays
     * @param array<string, int>                                                              $earlyCountByStaff
     * @param array<string, int>                                                              $lateCountByStaff
     * @param array<string, int>                                                              $lateGapCountByStaff
     * @param array<'early'|'late'|'late_gap', array<string, array<string, int>>>             $monthlyPhaseCounts
     * @param array<'early'|'late'|'late_gap', array<string, array<int, array<string, int>>>> $monthlyWeekdayPhaseCounts
     * @param array<string, array{dayOfWeek: int, endMinutes: int}>                           $prevWeekLastEnds
     * @param list<string>                                                                    $fairnessWarnings
     * @param list<string>                                                                    $weekNotes
     * @param array<string, int>                                                              $assignedAreasToday
     * @param array<string, array<int, list<DayEventRecord>>>                                 $existingEventsByStaffDay
     * @param list<array{rule: FairnessLimitRuleRecord, start: int, end: int}>                $resolvedUnifiedFairnessRules
     * @param array<string, EmployeeWeekRecord>                                               $existingRowsByStaff
     */
    private function assignBoundaryRuleForDay(
        string $phase,
        int $weekNumber,
        int $dayOfWeek,
        \DateTimeImmutable $referenceDate,
        string $monthKey,
        StaffingRuleRecord $rule,
        int $ruleStart,
        int $ruleEnd,
        ?ShiftTypeRecord $shiftType,
        array $activeStaff,
        array $profilesByStaff,
        array $resolvedRulesByStaff,
        array $durationsByStaffDay,
        array $dailyQualifiedByStaff,
        array $dailyMinorByStaff,
        array $activeRules,
        FairnessPolicyRecord $policy,
        array &$workingDaysByStaff,
        array &$schedulable,
        array &$remainingWorkdays,
        array &$earlyCountByStaff,
        array &$lateCountByStaff,
        array &$lateGapCountByStaff,
        array &$monthlyPhaseCounts,
        array &$monthlyWeekdayPhaseCounts,
        RollingShiftCountEvaluator $rollingEvaluator,
        array $prevWeekLastEnds,
        array &$fairnessWarnings,
        array &$weekNotes,
        array &$assignedAreasToday,
        array $existingEventsByStaffDay = [],
        int $variationSeed = 0,
        array $resolvedUnifiedFairnessRules = [],
        array $existingRowsByStaff = [],
    ): int {
        $assigned = 0;

        while (true) {
            [$presentStaff, $presentQualified, $presentKeyHolders] = $this->measureRulePresence(
                dayOfWeek: $dayOfWeek,
                dayDate: $referenceDate,
                rule: $rule,
                ruleStart: $ruleStart,
                ruleEnd: $ruleEnd,
                activeStaff: $activeStaff,
                dailyQualifiedByStaff: $dailyQualifiedByStaff,
                workingDaysByStaff: $workingDaysByStaff,
            );

            $needStaff = $presentStaff < $rule->minStaff;
            $needQualified = $presentQualified < $rule->minQualifiedAdults;
            $needKeyHolder = $rule->requireKeyHolder && $presentKeyHolders < 1;

            if (!$needStaff && !$needQualified && !$needKeyHolder) {
                break;
            }

            if ($rule->maxStaff !== null && $presentStaff >= $rule->maxStaff) {
                break;
            }

            $remainingSlotsBeforeMin = max(1, $rule->minStaff - $presentStaff);
            $mustBeQualified = $needQualified && ($rule->minQualifiedAdults - $presentQualified) >= $remainingSlotsBeforeMin;
            $mustBeKeyHolder = $needKeyHolder && $remainingSlotsBeforeMin <= 1;

            $blockedByMonthlyCap = false;
            $bestCandidate = $this->selectBestBoundaryCandidate(
                phase: $phase,
                weekNumber: $weekNumber,
                dayOfWeek: $dayOfWeek,
                referenceDate: $referenceDate,
                monthKey: $monthKey,
                rule: $rule,
                ruleStart: $ruleStart,
                ruleEnd: $ruleEnd,
                shiftType: $shiftType,
                mustBeQualified: $mustBeQualified,
                mustBeKeyHolder: $mustBeKeyHolder,
                needQualified: $needQualified,
                needKeyHolder: $needKeyHolder,
                activeStaff: $activeStaff,
                profilesByStaff: $profilesByStaff,
                resolvedRulesByStaff: $resolvedRulesByStaff,
                durationsByStaffDay: $durationsByStaffDay,
                dailyQualifiedByStaff: $dailyQualifiedByStaff,
                dailyMinorByStaff: $dailyMinorByStaff,
                activeRules: $activeRules,
                policy: $policy,
                workingDaysByStaff: $workingDaysByStaff,
                schedulable: $schedulable,
                remainingWorkdays: $remainingWorkdays,
                earlyCountByStaff: $earlyCountByStaff,
                lateCountByStaff: $lateCountByStaff,
                lateGapCountByStaff: $lateGapCountByStaff,
                monthlyPhaseCounts: $monthlyPhaseCounts,
                monthlyWeekdayPhaseCounts: $monthlyWeekdayPhaseCounts,
                rollingEvaluator: $rollingEvaluator,
                prevWeekLastEnds: $prevWeekLastEnds,
                assignedAreasToday: $assignedAreasToday,
                blockedByMonthlyCap: $blockedByMonthlyCap,
                existingEventsByStaffDay: $existingEventsByStaffDay,
                variationSeed: $variationSeed,
                resolvedUnifiedFairnessRules: $resolvedUnifiedFairnessRules,
            );

            if ($bestCandidate === null) {
                if ($blockedByMonthlyCap) {
                    $warning = sprintf(
                        'KW %d %s - %s: Keine freie Person verfuegbar, da geeignete Mitarbeitende ihr Zeitfenster- oder Monatslimit (%s) erreicht haben.',
                        $weekNumber,
                        self::WEEKDAY_LABELS[$dayOfWeek],
                        $rule->name,
                        $monthKey,
                    );
                    $fairnessWarnings[] = $warning;
                    $weekNotes[] = $warning;
                }
                break;
            }

            $staff = $bestCandidate['staff'];
            $staffKey = $staff->id->toString();
            $block = $bestCandidate['block'];

            if ($bestCandidate['violatesRollingFriday']) {
                $warning = sprintf(
                    'KW %d Fr: Rollierende Freitags-Spaetdienst-Grenze fuer %s ueberschritten (keine freie Alternative verfuegbar).',
                    $weekNumber,
                    $staff->displayName,
                );
                $fairnessWarnings[] = $warning;
                $weekNotes[] = $warning;
            }

            $existingDay = $existingRowsByStaff[$staffKey]->days[$dayOfWeek] ?? null;
            $workingDaysByStaff[$staffKey][$dayOfWeek] = $this->buildPreservingDayEntry(
                dayOfWeek: $dayOfWeek,
                existingDay: $existingDay,
                block1: $block,
                block2: null,
                dayNote: $this->preserveNonAbsenceNote($existingDay),
                fallbackDayEvents: $existingEventsByStaffDay[$staffKey][$dayOfWeek] ?? [],
                autoGenerated: true,
            );
            $schedulable[$staffKey][$dayOfWeek] = false;
            --$remainingWorkdays[$staffKey];

            if ($phase === 'late') {
                ++$lateCountByStaff[$staffKey];
            } elseif ($phase === 'early') {
                ++$earlyCountByStaff[$staffKey];
            } else {
                ++$lateGapCountByStaff[$staffKey];
            }
            $monthlyPhaseCounts[$phase][$monthKey][$staffKey] = ($monthlyPhaseCounts[$phase][$monthKey][$staffKey] ?? 0) + 1;
            $monthlyWeekdayPhaseCounts[$phase][$monthKey][$dayOfWeek][$staffKey] = ($monthlyWeekdayPhaseCounts[$phase][$monthKey][$dayOfWeek][$staffKey] ?? 0) + 1;
            $rollingEvaluator->recordShift($staffKey, $phase, $referenceDate->format('Y-m-d'), $dayOfWeek === 5);
            $rollingEvaluator->recordShiftBlock(
                $staffKey,
                $referenceDate->format('Y-m-d'),
                ($block->startHour * 60) + $block->startMinute,
                ($block->endHour * 60) + $block->endMinute,
            );

            if ($staff->areaId !== null) {
                $areaKey = $staff->areaId->toString();
                $assignedAreasToday[$areaKey] = ($assignedAreasToday[$areaKey] ?? 0) + 1;
            }

            ++$assigned;
        }

        return $assigned;
    }

    /**
     * @param 'early'|'late'|'late_gap'                                                       $phase
     * @param list<StaffMemberRecord>                                                         $activeStaff
     * @param array<string, EmployeeSchedulingProfileRecord>                                  $profilesByStaff
     * @param array<string, ResolvedEmployeeRules>                                            $resolvedRulesByStaff
     * @param array<string, array<int, DailyShiftDuration>>                                   $durationsByStaffDay
     * @param array<string, array<int, bool>>                                                 $dailyQualifiedByStaff
     * @param array<string, array<int, bool>>                                                 $dailyMinorByStaff
     * @param list<StaffingRuleRecord>                                                        $activeRules
     * @param array<string, array<int, DayEntryRecord>>                                       $workingDaysByStaff
     * @param array<string, array<int, bool>>                                                 $schedulable
     * @param array<string, int>                                                              $remainingWorkdays
     * @param array<string, int>                                                              $earlyCountByStaff
     * @param array<string, int>                                                              $lateCountByStaff
     * @param array<string, int>                                                              $lateGapCountByStaff
     * @param array<'early'|'late'|'late_gap', array<string, array<string, int>>>             $monthlyPhaseCounts
     * @param array<'early'|'late'|'late_gap', array<string, array<int, array<string, int>>>> $monthlyWeekdayPhaseCounts
     * @param array<string, array{dayOfWeek: int, endMinutes: int}>                           $prevWeekLastEnds
     * @param array<string, int>                                                              $assignedAreasToday
     * @param array<string, array<int, list<DayEventRecord>>>                                 $existingEventsByStaffDay
     * @param list<array{rule: FairnessLimitRuleRecord, start: int, end: int}>                $resolvedUnifiedFairnessRules
     *
     * @return ?array{staff: StaffMemberRecord, block: ShiftBlockRecord, violatesRollingFriday: bool}
     */
    private function selectBestBoundaryCandidate(
        string $phase,
        int $weekNumber,
        int $dayOfWeek,
        \DateTimeImmutable $referenceDate,
        string $monthKey,
        StaffingRuleRecord $rule,
        int $ruleStart,
        int $ruleEnd,
        ?ShiftTypeRecord $shiftType,
        bool $mustBeQualified,
        bool $mustBeKeyHolder,
        bool $needQualified,
        bool $needKeyHolder,
        array $activeStaff,
        array $profilesByStaff,
        array $resolvedRulesByStaff,
        array $durationsByStaffDay,
        array $dailyQualifiedByStaff,
        array $dailyMinorByStaff,
        array $activeRules,
        FairnessPolicyRecord $policy,
        array $workingDaysByStaff,
        array $schedulable,
        array $remainingWorkdays,
        array $earlyCountByStaff,
        array $lateCountByStaff,
        array $lateGapCountByStaff,
        array $monthlyPhaseCounts,
        array $monthlyWeekdayPhaseCounts,
        RollingShiftCountEvaluator $rollingEvaluator,
        array $prevWeekLastEnds,
        array $assignedAreasToday,
        bool &$blockedByMonthlyCap,
        array $existingEventsByStaffDay = [],
        int $variationSeed = 0,
        array $resolvedUnifiedFairnessRules = [],
    ): ?array {
        /** @var list<array{staff: StaffMemberRecord, block: ShiftBlockRecord, score: int, violatesRollingFriday: bool}> $compliant */
        $compliant = [];
        /** @var list<array{staff: StaffMemberRecord, block: ShiftBlockRecord, score: int, violatesRollingFriday: bool}> $rollingFallback */
        $rollingFallback = [];

        foreach ($activeStaff as $staff) {
            $staffKey = $staff->id->toString();
            if (!($schedulable[$staffKey][$dayOfWeek] ?? false)) {
                continue;
            }
            if (($remainingWorkdays[$staffKey] ?? 0) <= 0) {
                continue;
            }
            if (!$this->staffMatchesRuleScope($staff, $rule)) {
                continue;
            }
            if ($this->hasNonCoverageConflictWithWindow($existingEventsByStaffDay[$staffKey][$dayOfWeek] ?? [], $ruleStart, $ruleEnd)) {
                continue;
            }

            $isQualified = $dailyQualifiedByStaff[$staffKey][$dayOfWeek];
            if ($mustBeQualified && !$isQualified) {
                continue;
            }
            if ($mustBeKeyHolder && !$staff->isKeyHolder) {
                continue;
            }

            $profile = $profilesByStaff[$staffKey];
            $duration = $durationsByStaffDay[$staffKey][$dayOfWeek];
            if ($duration->grossMinutes <= 0) {
                continue;
            }

            if ($phase === 'early') {
                $candidateStart = $ruleStart;
                $candidateEnd = $candidateStart + $duration->grossMinutes;
                if ($candidateEnd < $ruleEnd) {
                    continue;
                }
            } else {
                $candidateEnd = $ruleEnd;
                $candidateStart = $candidateEnd - $duration->grossMinutes;
                if ($candidateStart > $ruleStart) {
                    continue;
                }
            }

            if ($candidateStart < 0 || $candidateEnd > self::MINUTES_PER_DAY) {
                continue;
            }

            $allowance = $shiftType !== null ? $profile->findShiftAllowance($shiftType->id) : null;
            $currentPhaseCount = match ($phase) {
                'late' => $lateCountByStaff[$staffKey],
                'early' => $earlyCountByStaff[$staffKey],
                'late_gap' => $lateGapCountByStaff[$staffKey],
            };

            // Check explicit shift-type allowance vs. normal time window & caps
            if ($allowance !== null) {
                if (!$allowance->allowsWeekday($dayOfWeek)) {
                    continue;
                }
                if ($currentPhaseCount >= $allowance->maxPerWeek) {
                    continue;
                }
            } else {
                if ($policy->limitRules === null && $phase === 'late' && $currentPhaseCount >= $policy->defaultMaxLateShiftsPerWeek) {
                    continue;
                }
                if ($candidateStart < $profile->earliestStartMinutes() || $candidateEnd > $profile->latestEndMinutes()) {
                    continue;
                }
            }

            // Hard monthly, weekday-monthly, and flexible rolling period caps per shift type
            $effectiveMaxPerMonth = ($allowance !== null && $allowance->maxPerMonth !== null)
                ? $allowance->maxPerMonth
                : ($policy->limitRules === null && $phase === 'late' ? $policy->defaultMaxLateShiftsPerMonth : null);
            $effectiveMaxWeekdayInMonth = ($allowance !== null && $allowance->maxForWeekdayInMonth($dayOfWeek) !== null)
                ? $allowance->maxForWeekdayInMonth($dayOfWeek)
                : ($policy->limitRules === null && $phase === 'late' ? $policy->defaultMaxLateShiftsForWeekdayInMonth($dayOfWeek) : null);

            $currentMonthlyCount = $monthlyPhaseCounts[$phase][$monthKey][$staffKey] ?? 0;
            $currentWeekdayMonthlyCount = $monthlyWeekdayPhaseCounts[$phase][$monthKey][$dayOfWeek][$staffKey] ?? 0;

            if ($effectiveMaxPerMonth !== null && $currentMonthlyCount >= $effectiveMaxPerMonth) {
                $blockedByMonthlyCap = true;
                continue;
            }
            if ($effectiveMaxWeekdayInMonth !== null && $currentWeekdayMonthlyCount >= $effectiveMaxWeekdayInMonth) {
                $blockedByMonthlyCap = true;
                continue;
            }

            $resolvedRules = $resolvedRulesByStaff[$staffKey];
            $blockedByRollingLimit = false;
            if ($shiftType !== null) {
                foreach ($resolvedRules->hardRollingLimits as $hardLimit) {
                    if ($hardLimit->shiftTypeId !== $shiftType->id) {
                        continue;
                    }
                    if ($rollingEvaluator->countInPeriod($staffKey, $phase, $referenceDate, $hardLimit->period) >= $hardLimit->maxCount) {
                        $blockedByRollingLimit = true;
                        break;
                    }
                }
            }
            $unifiedSoftPenalty = 0;
            if ($policy->limitRules !== null) {
                foreach ($resolvedUnifiedFairnessRules as $unified) {
                    $uRule = $unified['rule'];
                    if (!$uRule->matchesWeekday($dayOfWeek)) {
                        continue;
                    }
                    if ($candidateStart > $unified['start'] || $candidateEnd < $unified['end']) {
                        continue;
                    }
                    $uCount = $rollingEvaluator->countMatchingWindow(
                        staffKey: $staffKey,
                        referenceDate: $referenceDate,
                        period: $uRule->period,
                        windowStart: $unified['start'],
                        windowEnd: $unified['end'],
                        weekdays: $uRule->weekdays,
                    );
                    if ($uRule->maxMust !== null && $uCount >= $uRule->maxMust) {
                        $blockedByRollingLimit = true;
                        break;
                    }
                    if ($uRule->maxShould !== null && $uCount >= $uRule->maxShould) {
                        $unifiedSoftPenalty += 450;
                    }
                }
            } else {
                if (!$blockedByRollingLimit && $phase === 'early' && $allowance?->rollingLimitCount === null) {
                    $facilityEarlyLimit = $policy->effectiveEarlyShiftRollingLimit();
                    if ($facilityEarlyLimit !== null && $rollingEvaluator->countInPeriod($staffKey, 'early', $referenceDate, $facilityEarlyLimit['period']) >= $facilityEarlyLimit['max']) {
                        $blockedByRollingLimit = true;
                    }
                }
                if (!$blockedByRollingLimit && $phase === 'late' && $allowance?->rollingLimitCount === null && $allowance?->maxPerMonth === null && $policy->defaultMaxLateShiftsLimit !== null && $policy->defaultLateShiftPeriod !== null) {
                    if ($rollingEvaluator->countInPeriod($staffKey, 'late', $referenceDate, $policy->defaultLateShiftPeriod) >= $policy->defaultMaxLateShiftsLimit) {
                        $blockedByRollingLimit = true;
                    }
                }
            }
            if ($blockedByRollingLimit) {
                $blockedByMonthlyCap = true;
                continue;
            }

            // Enforce statutory rest period against adjacent days
            if (!$this->satisfiesRestPeriod(
                dayOfWeek: $dayOfWeek,
                candidateStart: $candidateStart,
                candidateEnd: $candidateEnd,
                isMinor: $dailyMinorByStaff[$staffKey][$dayOfWeek],
                policy: $policy,
                staffDays: $workingDaysByStaff[$staffKey],
                prevWeekLastEnd: $prevWeekLastEnds[$staffKey] ?? null,
            )) {
                continue;
            }

            // Never push any active rule over its maxStaff cap
            if ($this->wouldViolateAnyMaxStaff(
                dayOfWeek: $dayOfWeek,
                dayDate: $referenceDate,
                staff: $staff,
                candidateStart: $candidateStart,
                candidateEnd: $candidateEnd,
                activeStaff: $activeStaff,
                dailyQualifiedByStaff: $dailyQualifiedByStaff,
                activeRules: $activeRules,
                workingDaysByStaff: $workingDaysByStaff,
            )) {
                continue;
            }

            // Rolling Friday late shift fairness check (cross-year via RollingShiftCountEvaluator)
            $recentFridayCount = $rollingEvaluator->countPriorFridayLateInPeriod(
                staffKey: $staffKey,
                referenceDate: $referenceDate,
                period: $policy->effectiveFridayLatePeriod(),
            );
            $violatesRollingFriday = $policy->limitRules === null
                && $phase === 'late'
                && $dayOfWeek === 5
                && $policy->maxFridayLateShiftsPerRollingWeeks > 0
                && $recentFridayCount >= $policy->maxFridayLateShiftsPerRollingWeeks;

            // Compute deterministic preference & fairness score
            $score = -$unifiedSoftPenalty;
            if ($allowance !== null && $allowance->prefersWeekday($dayOfWeek)) {
                $score += 1000;
            }
            if ($shiftType !== null && in_array($shiftType->id, $resolvedRules->preferredShiftTypeIds, true)) {
                $score += 220;
            }
            if (in_array($dayOfWeek, $resolvedRules->softBlockedWeekdays, true)) {
                $score -= 350;
            }
            if ($shiftType !== null) {
                foreach ($resolvedRules->softRollingLimits as $softLimit) {
                    if ($softLimit->shiftTypeId !== $shiftType->id) {
                        continue;
                    }
                    if ($rollingEvaluator->countInPeriod($staffKey, $phase, $referenceDate, $softLimit->period) >= $softLimit->maxCount) {
                        $score -= 400;
                    }
                }
            }
            if ($needQualified && $isQualified) {
                $score += 600;
            }
            if ($needKeyHolder && $staff->isKeyHolder) {
                $score += 600;
            }
            if ($allowance !== null && $currentPhaseCount < $allowance->minPerWeek) {
                $score += 300;
            }

            $effectiveTarget = $allowance !== null
                ? $allowance->targetPerWeek
                : ($phase === 'late' ? $policy->defaultTargetLateShiftsPerWeek : 0);
            if ($currentPhaseCount < $effectiveTarget) {
                $score += 180;
            }

            $score -= $currentPhaseCount * 140;
            $score -= $currentMonthlyCount * 20;
            $score -= $currentWeekdayMonthlyCount * 15;
            $totalBoundaryCount = $earlyCountByStaff[$staffKey] + $lateCountByStaff[$staffKey] + $lateGapCountByStaff[$staffKey];
            $score -= $totalBoundaryCount * 35;

            if ($phase === 'late' && $dayOfWeek === 5) {
                $score -= $recentFridayCount * 120;
                $score -= $rollingEvaluator->totalFridayLateCount($staffKey) * 25;
            }

            // Area headroom & balance scoring so no single area loses core/opening coverage
            if ($staff->areaId !== null) {
                $areaKey = $staff->areaId->toString();
                $headroom = $this->computeAreaBoundaryHeadroom(
                    phase: $phase,
                    areaId: $staff->areaId,
                    dayOfWeek: $dayOfWeek,
                    excludingStaffKey: $staffKey,
                    activeStaff: $activeStaff,
                    profilesByStaff: $profilesByStaff,
                    durationsByStaffDay: $durationsByStaffDay,
                    activeRules: $activeRules,
                    workingDaysByStaff: $workingDaysByStaff,
                    schedulable: $schedulable,
                    remainingWorkdays: $remainingWorkdays,
                );

                if ($headroom < 0) {
                    $score -= 5000;
                } else {
                    $score += min($headroom, 6) * 45;
                }

                $score -= ($assignedAreasToday[$areaKey] ?? 0) * 380;
            }

            // Slight bonus for longer shifts covering core hours without overriding explicit preferences
            if ($phase === 'late' && $candidateStart <= 540) {
                $score += 15;
            }
            if ($phase === 'early' && $candidateEnd >= 840) {
                $score += 15;
            }

            // Deterministic variation perturbation when variationSeed > 0 (never overrides hard filters,
            // area headroom, explicit preferences, qualification, or key-holder priority).
            if ($variationSeed > 0) {
                $score += $this->deterministicVariationScore(
                    $variationSeed,
                    sprintf('boundary|%d|%d|%s|%s|%s', $weekNumber, $dayOfWeek, $phase, $rule->id, $staffKey),
                    240,
                );
            }

            $entry = [
                'staff' => $staff,
                'block' => $this->blockFromMinutes($candidateStart, $candidateEnd),
                'score' => $score,
                'violatesRollingFriday' => $violatesRollingFriday,
            ];

            if ($violatesRollingFriday) {
                $rollingFallback[] = $entry;
            } else {
                $compliant[] = $entry;
            }
        }

        $pool = $compliant !== [] ? $compliant : $rollingFallback;
        if ($pool === []) {
            return null;
        }

        usort($pool, function (array $left, array $right) use ($variationSeed, $weekNumber, $dayOfWeek, $phase, $rule): int {
            if ($left['score'] !== $right['score']) {
                return $right['score'] <=> $left['score'];
            }

            if ($variationSeed > 0) {
                $leftHash = $this->deterministicVariationHash($variationSeed, sprintf('boundary-tie|%d|%d|%s|%s|%s', $weekNumber, $dayOfWeek, $phase, $rule->id, $left['staff']->id->toString()));
                $rightHash = $this->deterministicVariationHash($variationSeed, sprintf('boundary-tie|%d|%d|%s|%s|%s', $weekNumber, $dayOfWeek, $phase, $rule->id, $right['staff']->id->toString()));
                if ($leftHash !== $rightHash) {
                    return $leftHash <=> $rightHash;
                }
            }

            return [$left['staff']->sortOrder, $left['staff']->displayName, $left['staff']->id->toString()]
                <=> [$right['staff']->sortOrder, $right['staff']->displayName, $right['staff']->id->toString()];
        });

        return [
            'staff' => $pool[0]['staff'],
            'block' => $pool[0]['block'],
            'violatesRollingFriday' => $pool[0]['violatesRollingFriday'],
        ];
    }

    /**
     * Counts candidate start times within the employee's window that do not violate any active maxStaff cap.
     *
     * @param list<StaffMemberRecord>                   $activeStaff
     * @param array<string, array<int, bool>>           $dailyQualifiedByStaff
     * @param list<StaffingRuleRecord>                  $activeRules
     * @param array<string, array<int, DayEntryRecord>> $workingDaysByStaff
     */
    private function countFeasibleNonViolatingStarts(
        int $dayOfWeek,
        \DateTimeImmutable $dayDate,
        StaffMemberRecord $staff,
        EmployeeSchedulingProfileRecord $profile,
        int $grossMinutes,
        array $activeStaff,
        array $dailyQualifiedByStaff,
        array $activeRules,
        array $workingDaysByStaff,
    ): int {
        $earliest = $profile->earliestStartMinutes();
        $latestStart = $profile->latestEndMinutes() - $grossMinutes;
        if ($latestStart < $earliest) {
            return 0;
        }

        $count = 0;
        for ($t = $earliest; $t <= $latestStart; $t += self::START_TIME_STEP_MINUTES) {
            if (!$this->wouldViolateAnyMaxStaff(
                dayOfWeek: $dayOfWeek,
                dayDate: $dayDate,
                staff: $staff,
                candidateStart: $t,
                candidateEnd: $t + $grossMinutes,
                activeStaff: $activeStaff,
                dailyQualifiedByStaff: $dailyQualifiedByStaff,
                activeRules: $activeRules,
                workingDaysByStaff: $workingDaysByStaff,
            )) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * @param list<StaffMemberRecord>                                                         $activeStaff
     * @param array<string, array<int, bool>>                                                 $dailyQualifiedByStaff
     * @param list<StaffingRuleRecord>                                                        $activeRules
     * @param array<string, ShiftTypeRecord>                                                  $shiftTypesById
     * @param array<string, array<int, DayEntryRecord>>                                       $workingDaysByStaff
     * @param array<string, int>                                                              $earlyCountByStaff
     * @param array<string, int>                                                              $lateCountByStaff
     * @param array<string, int>                                                              $lateGapCountByStaff
     * @param array<'early'|'late'|'late_gap', array<string, array<string, int>>>             $monthlyPhaseCounts
     * @param array<'early'|'late'|'late_gap', array<string, array<int, array<string, int>>>> $monthlyWeekdayPhaseCounts
     * @param array<string, array{dayOfWeek: int, endMinutes: int}>                           $prevWeekLastEnds
     * @param list<array{rule: FairnessLimitRuleRecord, start: int, end: int}>                $resolvedUnifiedFairnessRules
     */
    private function chooseBestCoreShiftBlock(
        int $weekNumber,
        int $dayOfWeek,
        \DateTimeImmutable $referenceDate,
        string $monthKey,
        StaffMemberRecord $staff,
        EmployeeSchedulingProfileRecord $profile,
        ResolvedEmployeeRules $resolvedRules,
        int $grossMinutes,
        bool $isQualified,
        bool $isMinor,
        array $activeStaff,
        array $dailyQualifiedByStaff,
        array $activeRules,
        array $shiftTypesById,
        ?ShiftTypeRecord $earlyShiftType,
        ?ShiftTypeRecord $lateShiftType,
        ?ShiftTypeRecord $lateGapShiftType,
        FairnessPolicyRecord $policy,
        array $workingDaysByStaff,
        array $earlyCountByStaff,
        array $lateCountByStaff,
        array $lateGapCountByStaff,
        array $monthlyPhaseCounts,
        array $monthlyWeekdayPhaseCounts,
        RollingShiftCountEvaluator $rollingEvaluator,
        array $prevWeekLastEnds,
        array $resolvedUnifiedFairnessRules,
        int $variationSeed = 0,
    ): ?ShiftBlockRecord {
        $earliest = $profile->earliestStartMinutes();
        $latestStart = $profile->latestEndMinutes() - $grossMinutes;
        if ($latestStart < $earliest) {
            return null;
        }

        /** @var array<int, int> $candidateStartsMap */
        $candidateStartsMap = [];
        for ($t = $earliest; $t <= $latestStart; $t += self::START_TIME_STEP_MINUTES) {
            $candidateStartsMap[$t] = $t;
        }
        $candidateStartsMap[$latestStart] = $latestStart;

        $preferredStart = $profile->preferredStartMinutes();
        if ($preferredStart !== null && $preferredStart >= $earliest && $preferredStart <= $latestStart) {
            $candidateStartsMap[$preferredStart] = $preferredStart;
        }

        // Also include exact start times of active rules matching this staff so exact boundaries (e.g. 07:30) are always considered
        foreach ($activeRules as $rule) {
            if (!in_array($dayOfWeek, $rule->weekdays, true) || !$this->staffMatchesRuleScope($staff, $rule)) {
                continue;
            }
            $ruleStart = ($rule->startHour * 60) + $rule->startMinute;
            if ($ruleStart >= $earliest && $ruleStart <= $latestStart) {
                $candidateStartsMap[$ruleStart] = $ruleStart;
            }
            $ruleEndAlignedStart = (($rule->endHour * 60) + $rule->endMinute) - $grossMinutes;
            if ($ruleEndAlignedStart >= $earliest && $ruleEndAlignedStart <= $latestStart) {
                $candidateStartsMap[$ruleEndAlignedStart] = $ruleEndAlignedStart;
            }
        }

        ksort($candidateStartsMap);
        $candidateStarts = array_values($candidateStartsMap);

        $relevantRules = array_values(array_filter(
            $activeRules,
            fn (StaffingRuleRecord $rule): bool => in_array($dayOfWeek, $rule->weekdays, true)
                && $this->staffMatchesRuleScope($staff, $rule),
        ));

        $staffKey = $staff->id->toString();
        $bestStart = null;
        $bestScore = \PHP_INT_MIN;

        foreach ($candidateStarts as $start) {
            $end = $start + $grossMinutes;
            if ($end > self::MINUTES_PER_DAY) {
                continue;
            }

            if (!$this->satisfiesRestPeriod(
                dayOfWeek: $dayOfWeek,
                candidateStart: $start,
                candidateEnd: $end,
                isMinor: $isMinor,
                policy: $policy,
                staffDays: $workingDaysByStaff[$staffKey],
                prevWeekLastEnd: $prevWeekLastEnds[$staffKey] ?? null,
            )) {
                continue;
            }

            if ($this->violatesCoreShiftMustRules(
                dayOfWeek: $dayOfWeek,
                referenceDate: $referenceDate,
                monthKey: $monthKey,
                staffKey: $staffKey,
                candidateStart: $start,
                candidateEnd: $end,
                profile: $profile,
                resolvedRules: $resolvedRules,
                shiftTypesById: $shiftTypesById,
                earlyShiftType: $earlyShiftType,
                lateShiftType: $lateShiftType,
                lateGapShiftType: $lateGapShiftType,
                policy: $policy,
                earlyCountByStaff: $earlyCountByStaff,
                lateCountByStaff: $lateCountByStaff,
                lateGapCountByStaff: $lateGapCountByStaff,
                monthlyPhaseCounts: $monthlyPhaseCounts,
                monthlyWeekdayPhaseCounts: $monthlyWeekdayPhaseCounts,
                rollingEvaluator: $rollingEvaluator,
                resolvedUnifiedFairnessRules: $resolvedUnifiedFairnessRules,
            )) {
                continue;
            }

            $score = $this->scoreCoreCandidate(
                dayOfWeek: $dayOfWeek,
                dayDate: $referenceDate,
                candidateStart: $start,
                candidateEnd: $end,
                isQualified: $isQualified,
                isKeyHolder: $staff->isKeyHolder,
                preferredStart: $preferredStart,
                relevantRules: $relevantRules,
                activeStaff: $activeStaff,
                dailyQualifiedByStaff: $dailyQualifiedByStaff,
                workingDaysByStaff: $workingDaysByStaff,
            );

            // Small deterministic perturbation (max 90) when variationSeed > 0: strictly smaller than
            // even 1 minute of idealStaff (+120) or hard min/max/qualified/keyholder (+/-10000..100000),
            // so it only varies among equally optimal valid start times.
            if ($variationSeed > 0) {
                $score += $this->deterministicVariationScore(
                    $variationSeed,
                    sprintf('core-start|%d|%d|%s|%d', $weekNumber, $dayOfWeek, $staffKey, $start),
                    90,
                );
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestStart = $start;
            }
        }

        if ($bestStart === null) {
            return null;
        }

        return $this->blockFromMinutes($bestStart, $bestStart + $grossMinutes);
    }

    /**
     * @param list<StaffingRuleRecord>                  $relevantRules
     * @param list<StaffMemberRecord>                   $activeStaff
     * @param array<string, array<int, bool>>           $dailyQualifiedByStaff
     * @param array<string, array<int, DayEntryRecord>> $workingDaysByStaff
     */
    private function scoreCoreCandidate(
        int $dayOfWeek,
        \DateTimeImmutable $dayDate,
        int $candidateStart,
        int $candidateEnd,
        bool $isQualified,
        bool $isKeyHolder,
        ?int $preferredStart,
        array $relevantRules,
        array $activeStaff,
        array $dailyQualifiedByStaff,
        array $workingDaysByStaff,
    ): int {
        $score = 0;

        foreach ($relevantRules as $rule) {
            $ruleStart = ($rule->startHour * 60) + $rule->startMinute;
            $ruleEnd = ($rule->endHour * 60) + $rule->endMinute;

            $overlapStart = max($candidateStart, $ruleStart);
            $overlapEnd = min($candidateEnd, $ruleEnd);
            if ($overlapEnd <= $overlapStart) {
                continue;
            }

            $slices = $this->collectOverlapSlices(
                dayOfWeek: $dayOfWeek,
                dayDate: $dayDate,
                rule: $rule,
                overlapStart: $overlapStart,
                overlapEnd: $overlapEnd,
                activeStaff: $activeStaff,
                dailyQualifiedByStaff: $dailyQualifiedByStaff,
                workingDaysByStaff: $workingDaysByStaff,
            );

            foreach ($slices as $slice) {
                $minutes = $slice['end'] - $slice['start'];
                if ($minutes <= 0) {
                    continue;
                }

                // Hard maxStaff cap penalty (overwhelmingly avoid overfilling exact/capped windows)
                if ($rule->maxStaff !== null && $slice['staff'] >= $rule->maxStaff) {
                    $score -= $minutes * 100000;
                    continue;
                }

                // Priority 1: Hard minimum staffing violation reduction
                if ($slice['staff'] < $rule->minStaff) {
                    $score += $minutes * 10000;
                }
                if ($isQualified && $slice['qualified'] < $rule->minQualifiedAdults) {
                    $score += $minutes * 12000;
                }
                if ($isKeyHolder && $rule->requireKeyHolder && $slice['keyHolders'] < 1) {
                    $score += $minutes * 12000;
                }

                // Priority 2: Soft ideal coverage improvement
                if ($rule->idealStaff !== null && $slice['staff'] < $rule->idealStaff) {
                    $score += $minutes * 120;
                }
            }
        }

        // Priority 3: Soft preference for employee's preferred start or standard 07:30 opening
        $anchor = $preferredStart ?? self::DEFAULT_MAIN_OPENING_MINUTES;
        $distance = abs($candidateStart - $anchor);
        $score += max(0, 60 - intdiv($distance, 5));

        return $score;
    }

    /**
     * @param list<StaffMemberRecord>                   $activeStaff
     * @param array<string, array<int, bool>>           $dailyQualifiedByStaff
     * @param array<string, array<int, DayEntryRecord>> $workingDaysByStaff
     *
     * @return list<array{start: int, end: int, staff: int, qualified: int, keyHolders: int}>
     */
    private function collectOverlapSlices(
        int $dayOfWeek,
        \DateTimeImmutable $dayDate,
        StaffingRuleRecord $rule,
        int $overlapStart,
        int $overlapEnd,
        array $activeStaff,
        array $dailyQualifiedByStaff,
        array $workingDaysByStaff,
    ): array {
        $boundaries = [
            $overlapStart => $overlapStart,
            $overlapEnd => $overlapEnd,
        ];

        /** @var list<array{isQualified: bool, isKeyHolder: bool, intervals: list<array{start: int, end: int}>}> $presences */
        $presences = [];
        foreach ($activeStaff as $member) {
            $memberKey = $member->id->toString();
            $dayEntry = $workingDaysByStaff[$memberKey][$dayOfWeek] ?? null;
            if ($dayEntry === null) {
                continue;
            }
            $dayCoverage = $this->intervalSplitter->splitDay($member, $dayEntry, $dayDate);
            $scopedIntervals = $dayCoverage->intervalsForScope($rule->areaId);
            if ($scopedIntervals === []) {
                continue;
            }
            $intervals = $this->intervalSplitter->clipIntervals($scopedIntervals, $overlapStart, $overlapEnd);
            if ($intervals === []) {
                continue;
            }
            foreach ($intervals as $interval) {
                $boundaries[$interval['start']] = $interval['start'];
                $boundaries[$interval['end']] = $interval['end'];
            }
            $presences[] = [
                'isQualified' => $dailyQualifiedByStaff[$memberKey][$dayOfWeek],
                'isKeyHolder' => $member->isKeyHolder,
                'intervals' => $intervals,
            ];
        }

        ksort($boundaries);
        $points = array_values($boundaries);
        $slices = [];
        $count = count($points);

        for ($i = 0; $i < $count - 1; ++$i) {
            $s = $points[$i];
            $e = $points[$i + 1];
            if ($e <= $s) {
                continue;
            }

            $staffCount = 0;
            $qualifiedCount = 0;
            $keyHolderCount = 0;

            foreach ($presences as $presence) {
                if (!$this->coversSlice($presence['intervals'], $s, $e)) {
                    continue;
                }
                ++$staffCount;
                if ($presence['isQualified']) {
                    ++$qualifiedCount;
                }
                if ($presence['isKeyHolder']) {
                    ++$keyHolderCount;
                }
            }

            $slices[] = [
                'start' => $s,
                'end' => $e,
                'staff' => $staffCount,
                'qualified' => $qualifiedCount,
                'keyHolders' => $keyHolderCount,
            ];
        }

        return $slices;
    }

    /**
     * @param list<StaffMemberRecord>                   $activeStaff
     * @param array<string, array<int, bool>>           $dailyQualifiedByStaff
     * @param list<StaffingRuleRecord>                  $activeRules
     * @param array<string, array<int, DayEntryRecord>> $workingDaysByStaff
     */
    private function wouldViolateAnyMaxStaff(
        int $dayOfWeek,
        \DateTimeImmutable $dayDate,
        StaffMemberRecord $staff,
        int $candidateStart,
        int $candidateEnd,
        array $activeStaff,
        array $dailyQualifiedByStaff,
        array $activeRules,
        array $workingDaysByStaff,
    ): bool {
        foreach ($activeRules as $rule) {
            if ($rule->maxStaff === null || !in_array($dayOfWeek, $rule->weekdays, true)) {
                continue;
            }
            if (!$this->staffMatchesRuleScope($staff, $rule)) {
                continue;
            }

            $ruleStart = ($rule->startHour * 60) + $rule->startMinute;
            $ruleEnd = ($rule->endHour * 60) + $rule->endMinute;
            $overlapStart = max($candidateStart, $ruleStart);
            $overlapEnd = min($candidateEnd, $ruleEnd);
            if ($overlapEnd <= $overlapStart) {
                continue;
            }

            $slices = $this->collectOverlapSlices(
                dayOfWeek: $dayOfWeek,
                dayDate: $dayDate,
                rule: $rule,
                overlapStart: $overlapStart,
                overlapEnd: $overlapEnd,
                activeStaff: $activeStaff,
                dailyQualifiedByStaff: $dailyQualifiedByStaff,
                workingDaysByStaff: $workingDaysByStaff,
            );

            foreach ($slices as $slice) {
                if ($slice['staff'] >= $rule->maxStaff) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Computes remaining headroom for an employee's area at the opposite boundary of the day
     * (e.g., if assigning a Late shift starting at 09:00, check how many staff in that area can still cover 07:30).
     *
     * @param 'early'|'late'|'late_gap'                      $phase
     * @param list<StaffMemberRecord>                        $activeStaff
     * @param array<string, EmployeeSchedulingProfileRecord> $profilesByStaff
     * @param array<string, array<int, DailyShiftDuration>>  $durationsByStaffDay
     * @param list<StaffingRuleRecord>                       $activeRules
     * @param array<string, array<int, DayEntryRecord>>      $workingDaysByStaff
     * @param array<string, array<int, bool>>                $schedulable
     * @param array<string, int>                             $remainingWorkdays
     */
    private function computeAreaBoundaryHeadroom(
        string $phase,
        AreaId $areaId,
        int $dayOfWeek,
        string $excludingStaffKey,
        array $activeStaff,
        array $profilesByStaff,
        array $durationsByStaffDay,
        array $activeRules,
        array $workingDaysByStaff,
        array $schedulable,
        array $remainingWorkdays,
    ): int {
        $checkTime = $phase === 'early' ? 930 : 450; // 15:30 afternoon vs 07:30 morning
        $requiredMin = 0;

        foreach ($activeRules as $rule) {
            if ($rule->areaId === null || !$rule->areaId->equals($areaId) || !in_array($dayOfWeek, $rule->weekdays, true)) {
                continue;
            }
            $rStart = ($rule->startHour * 60) + $rule->startMinute;
            $rEnd = ($rule->endHour * 60) + $rule->endMinute;
            if ($checkTime >= $rStart && $checkTime < $rEnd) {
                $requiredMin = max($requiredMin, $rule->minStaff);
            }
        }

        if ($requiredMin === 0) {
            return 3;
        }

        $capable = 0;
        foreach ($activeStaff as $member) {
            $memberKey = $member->id->toString();
            if ($memberKey === $excludingStaffKey) {
                continue;
            }
            if ($member->areaId === null || !$member->areaId->equals($areaId)) {
                continue;
            }

            $existingEntry = $workingDaysByStaff[$memberKey][$dayOfWeek] ?? null;
            if ($existingEntry !== null && !$this->isFullAbsence($existingEntry) && !$this->employmentResolver->matchesExternalWorkDay($member, $existingEntry->dayNote) && $this->entryCoversMinute($existingEntry, $checkTime)) {
                ++$capable;
                continue;
            }

            if (!($schedulable[$memberKey][$dayOfWeek] ?? false) || ($remainingWorkdays[$memberKey] ?? 0) <= 0) {
                continue;
            }

            $memberProfile = $profilesByStaff[$memberKey];
            $memberGross = $durationsByStaffDay[$memberKey][$dayOfWeek]->grossMinutes;
            if ($memberGross <= 0) {
                continue;
            }

            if ($phase === 'early') {
                // Can cover afternoon 15:30..16:00?
                if ($memberProfile->latestEndMinutes() >= 960 && ($memberProfile->earliestStartMinutes() + $memberGross) <= $memberProfile->latestEndMinutes()) {
                    ++$capable;
                }
            } else {
                // Can cover morning 07:30?
                if ($memberProfile->earliestStartMinutes() <= $checkTime && ($checkTime + $memberGross) <= $memberProfile->latestEndMinutes()) {
                    ++$capable;
                }
            }
        }

        return $capable - $requiredMin;
    }

    /**
     * @param list<StaffMemberRecord>                   $activeStaff
     * @param array<string, array<int, bool>>           $dailyQualifiedByStaff
     * @param array<string, array<int, DayEntryRecord>> $workingDaysByStaff
     *
     * @return array{0: int, 1: int, 2: int} [minStaff, minQualified, minKeyHolders] across the rule window
     */
    private function measureRulePresence(
        int $dayOfWeek,
        \DateTimeImmutable $dayDate,
        StaffingRuleRecord $rule,
        int $ruleStart,
        int $ruleEnd,
        array $activeStaff,
        array $dailyQualifiedByStaff,
        array $workingDaysByStaff,
    ): array {
        $slices = $this->collectOverlapSlices(
            dayOfWeek: $dayOfWeek,
            dayDate: $dayDate,
            rule: $rule,
            overlapStart: $ruleStart,
            overlapEnd: $ruleEnd,
            activeStaff: $activeStaff,
            dailyQualifiedByStaff: $dailyQualifiedByStaff,
            workingDaysByStaff: $workingDaysByStaff,
        );

        if ($slices === []) {
            return [0, 0, 0];
        }

        $minStaff = \PHP_INT_MAX;
        $minQualified = \PHP_INT_MAX;
        $minKeyHolders = \PHP_INT_MAX;

        foreach ($slices as $slice) {
            $minStaff = min($minStaff, $slice['staff']);
            $minQualified = min($minQualified, $slice['qualified']);
            $minKeyHolders = min($minKeyHolders, $slice['keyHolders']);
        }

        return [$minStaff, $minQualified, $minKeyHolders];
    }

    /**
     * Explicit per-week weekend opt-in scheduler (Saturday = 6, Sunday = 7).
     * Never overwrites existing manual weekend shifts; respects rest periods across Fr->Sa->So,
     * contractual workday capacity, employee time windows, ArbZG/JArbSchG daily work time limits,
     * dayEvents conflicts, and Rule Studio Must constraints.
     *
     * @param array<int, string>                                                              $weekMonthKeys
     * @param list<StaffMemberRecord>                                                         $activeStaff
     * @param array<string, EmployeeSchedulingProfileRecord>                                  $profilesByStaff
     * @param array<string, ResolvedEmployeeRules>                                            $resolvedRulesByStaff
     * @param array<string, array<int, DailyShiftDuration>>                                   $durationsByStaffDay
     * @param array<string, array<int, bool>>                                                 $dailyQualifiedByStaff
     * @param array<string, array<int, bool>>                                                 $dailyMinorByStaff
     * @param list<StaffingRuleRecord>                                                        $activeRules
     * @param array<string, ShiftTypeRecord>                                                  $shiftTypesById
     * @param array<int, bool>                                                                $isHolidayDay
     * @param array<string, array<int, DayEntryRecord>>                                       $workingDaysByStaff
     * @param array<string, array<int, bool>>                                                 $schedulable
     * @param array<string, int>                                                              $remainingWorkdays
     * @param array<string, int>                                                              $earlyCountByStaff
     * @param array<string, int>                                                              $lateCountByStaff
     * @param array<string, int>                                                              $lateGapCountByStaff
     * @param array<'early'|'late'|'late_gap', array<string, array<string, int>>>             $monthlyPhaseCounts
     * @param array<'early'|'late'|'late_gap', array<string, array<int, array<string, int>>>> $monthlyWeekdayPhaseCounts
     * @param array<string, EmployeeWeekRecord>                                               $existingRowsByStaff
     * @param array<string, array<int, list<DayEventRecord>>>                                 $existingEventsByStaffDay
     * @param array<string, array{dayOfWeek: int, endMinutes: int}>                           $prevWeekLastEnds
     * @param list<array{rule: FairnessLimitRuleRecord, start: int, end: int}>                $resolvedUnifiedFairnessRules
     */
    private function assignWeekendOptInShifts(
        int $weekNumber,
        IsoWeek $targetIsoWeek,
        array $weekMonthKeys,
        array $activeStaff,
        array $profilesByStaff,
        array $resolvedRulesByStaff,
        array $durationsByStaffDay,
        array $dailyQualifiedByStaff,
        array $dailyMinorByStaff,
        array $activeRules,
        array $shiftTypesById,
        ?ShiftTypeRecord $earlyShiftType,
        ?ShiftTypeRecord $lateShiftType,
        ?ShiftTypeRecord $lateGapShiftType,
        BreakCalculationMode $breakMode,
        array $isHolidayDay,
        FairnessPolicyRecord $policy,
        array &$workingDaysByStaff,
        array &$schedulable,
        array &$remainingWorkdays,
        array $earlyCountByStaff,
        array $lateCountByStaff,
        array $lateGapCountByStaff,
        array $monthlyPhaseCounts,
        array $monthlyWeekdayPhaseCounts,
        RollingShiftCountEvaluator $rollingEvaluator,
        array $existingRowsByStaff,
        array $existingEventsByStaffDay,
        array $prevWeekLastEnds,
        array $resolvedUnifiedFairnessRules,
        int $variationSeed = 0,
    ): int {
        $assigned = 0;

        for ($dayOfWeek = 6; $dayOfWeek <= 7; ++$dayOfWeek) {
            if ($isHolidayDay[$dayOfWeek] ?? false) {
                continue;
            }

            $dayDate = $targetIsoWeek->weekday($dayOfWeek);
            $monthKey = $weekMonthKeys[$dayOfWeek];

            $orderedStaff = $activeStaff;
            if ($variationSeed > 0) {
                usort($orderedStaff, function (StaffMemberRecord $a, StaffMemberRecord $b) use ($variationSeed, $weekNumber, $dayOfWeek): int {
                    $aHash = $this->deterministicVariationHash($variationSeed, sprintf('weekend|%d|%d|%s', $weekNumber, $dayOfWeek, $a->id->toString()));
                    $bHash = $this->deterministicVariationHash($variationSeed, sprintf('weekend|%d|%d|%s', $weekNumber, $dayOfWeek, $b->id->toString()));

                    return [$aHash, $a->id->toString()] <=> [$bHash, $b->id->toString()];
                });
            }

            $weekendRules = array_values(array_filter(
                $activeRules,
                static fn (StaffingRuleRecord $rule): bool => in_array($dayOfWeek, $rule->weekdays, true),
            ));

            if ($weekendRules !== []) {
                foreach ($weekendRules as $rule) {
                    $ruleStart = ($rule->startHour * 60) + $rule->startMinute;
                    $ruleEnd = ($rule->endHour * 60) + $rule->endMinute;

                    while (true) {
                        [$presentStaff, $presentQualified, $presentKeyHolders] = $this->measureRulePresence(
                            dayOfWeek: $dayOfWeek,
                            dayDate: $dayDate,
                            rule: $rule,
                            ruleStart: $ruleStart,
                            ruleEnd: $ruleEnd,
                            activeStaff: $activeStaff,
                            dailyQualifiedByStaff: $dailyQualifiedByStaff,
                            workingDaysByStaff: $workingDaysByStaff,
                        );

                        $needStaff = $presentStaff < $rule->minStaff;
                        $needQualified = $presentQualified < $rule->minQualifiedAdults;
                        $needKeyHolder = $rule->requireKeyHolder && $presentKeyHolders < 1;

                        if (!$needStaff && !$needQualified && !$needKeyHolder) {
                            break;
                        }
                        if ($rule->maxStaff !== null && $presentStaff >= $rule->maxStaff) {
                            break;
                        }

                        $remainingSlotsBeforeMin = max(1, $rule->minStaff - $presentStaff);
                        $mustBeQualified = $needQualified && ($rule->minQualifiedAdults - $presentQualified) >= $remainingSlotsBeforeMin;
                        $mustBeKeyHolder = $needKeyHolder && $remainingSlotsBeforeMin <= 1;

                        $chosenStaff = null;
                        $chosenBlock = null;

                        foreach ($orderedStaff as $staff) {
                            $staffKey = $staff->id->toString();
                            if (!($schedulable[$staffKey][$dayOfWeek] ?? false)) {
                                continue;
                            }
                            if (($remainingWorkdays[$staffKey] ?? 0) <= 0) {
                                continue;
                            }
                            if (!$this->staffMatchesRuleScope($staff, $rule)) {
                                continue;
                            }
                            if ($mustBeQualified && !$dailyQualifiedByStaff[$staffKey][$dayOfWeek]) {
                                continue;
                            }
                            if ($mustBeKeyHolder && !$staff->isKeyHolder) {
                                continue;
                            }

                            $candidateStart = $ruleStart;
                            $candidateEnd = $ruleEnd;
                            if ($candidateEnd <= $candidateStart || $candidateEnd > self::MINUTES_PER_DAY) {
                                continue;
                            }

                            if ($this->hasNonCoverageConflictWithWindow($existingEventsByStaffDay[$staffKey][$dayOfWeek] ?? [], $candidateStart, $candidateEnd)) {
                                continue;
                            }

                            $profile = $profilesByStaff[$staffKey];
                            $resolvedRules = $resolvedRulesByStaff[$staffKey];
                            if ($this->hasMustBlockedWeekday($resolvedRules, $dayOfWeek)) {
                                continue;
                            }
                            if ($candidateStart < $profile->earliestStartMinutes() || $candidateEnd > $profile->latestEndMinutes()) {
                                continue;
                            }

                            $duration = $durationsByStaffDay[$staffKey][$dayOfWeek];
                            if ($duration->grossMinutes <= 0) {
                                continue;
                            }

                            $isMinor = $dailyMinorByStaff[$staffKey][$dayOfWeek];
                            if ($policy->enforceMaxDailyWorkTime) {
                                $candidateGross = $candidateEnd - $candidateStart;
                                $breakMinutes = $this->breakCalculator->lookupTableBreak(Minutes::fromInt($candidateGross), $isMinor, $breakMode)->value;
                                $candidateNet = $candidateGross - $breakMinutes;
                                if ($candidateNet > $this->durationCalculator->maxDailyNetMinutes($isMinor)) {
                                    continue;
                                }
                            }

                            if ($this->violatesCoreShiftMustRules(
                                dayOfWeek: $dayOfWeek,
                                referenceDate: $dayDate,
                                monthKey: $monthKey,
                                staffKey: $staffKey,
                                candidateStart: $candidateStart,
                                candidateEnd: $candidateEnd,
                                profile: $profile,
                                resolvedRules: $resolvedRules,
                                shiftTypesById: $shiftTypesById,
                                earlyShiftType: $earlyShiftType,
                                lateShiftType: $lateShiftType,
                                lateGapShiftType: $lateGapShiftType,
                                policy: $policy,
                                earlyCountByStaff: $earlyCountByStaff,
                                lateCountByStaff: $lateCountByStaff,
                                lateGapCountByStaff: $lateGapCountByStaff,
                                monthlyPhaseCounts: $monthlyPhaseCounts,
                                monthlyWeekdayPhaseCounts: $monthlyWeekdayPhaseCounts,
                                rollingEvaluator: $rollingEvaluator,
                                resolvedUnifiedFairnessRules: $resolvedUnifiedFairnessRules,
                            )) {
                                continue;
                            }

                            if (!$this->satisfiesRestPeriod(
                                dayOfWeek: $dayOfWeek,
                                candidateStart: $candidateStart,
                                candidateEnd: $candidateEnd,
                                isMinor: $isMinor,
                                policy: $policy,
                                staffDays: $workingDaysByStaff[$staffKey],
                                prevWeekLastEnd: $prevWeekLastEnds[$staffKey] ?? null,
                            )) {
                                continue;
                            }

                            if ($this->wouldViolateAnyMaxStaff(
                                dayOfWeek: $dayOfWeek,
                                dayDate: $dayDate,
                                staff: $staff,
                                candidateStart: $candidateStart,
                                candidateEnd: $candidateEnd,
                                activeStaff: $activeStaff,
                                dailyQualifiedByStaff: $dailyQualifiedByStaff,
                                activeRules: $activeRules,
                                workingDaysByStaff: $workingDaysByStaff,
                            )) {
                                continue;
                            }

                            $chosenStaff = $staff;
                            $chosenBlock = $this->blockFromMinutes($candidateStart, $candidateEnd);
                            break;
                        }

                        if ($chosenStaff === null) {
                            break;
                        }

                        $chosenKey = $chosenStaff->id->toString();
                        $existingDay = $existingRowsByStaff[$chosenKey]->days[$dayOfWeek] ?? null;
                        $workingDaysByStaff[$chosenKey][$dayOfWeek] = $this->buildPreservingDayEntry(
                            dayOfWeek: $dayOfWeek,
                            existingDay: $existingDay,
                            block1: $chosenBlock,
                            block2: null,
                            dayNote: $this->preserveNonAbsenceNote($existingDay),
                            fallbackDayEvents: $existingEventsByStaffDay[$chosenKey][$dayOfWeek] ?? [],
                            autoGenerated: true,
                        );
                        $schedulable[$chosenKey][$dayOfWeek] = false;
                        --$remainingWorkdays[$chosenKey];
                        ++$assigned;
                    }
                }

                continue;
            }

            // No explicit weekend staffing rules: assign remaining open workdays if staff have capacity.
            foreach ($orderedStaff as $staff) {
                $staffKey = $staff->id->toString();
                if (!($schedulable[$staffKey][$dayOfWeek] ?? false)) {
                    continue;
                }
                if (($remainingWorkdays[$staffKey] ?? 0) <= 0) {
                    continue;
                }

                $profile = $profilesByStaff[$staffKey];
                $resolvedRules = $resolvedRulesByStaff[$staffKey];
                if ($this->hasMustBlockedWeekday($resolvedRules, $dayOfWeek)) {
                    continue;
                }

                $grossMinutes = $durationsByStaffDay[$staffKey][$dayOfWeek]->grossMinutes;
                if ($grossMinutes <= 0) {
                    continue;
                }

                $candidateStart = $profile->preferredStartMinutes() ?? max($profile->earliestStartMinutes(), 480);
                $latestStart = $profile->latestEndMinutes() - $grossMinutes;
                if ($latestStart < $profile->earliestStartMinutes()) {
                    continue;
                }
                if ($candidateStart > $latestStart) {
                    $candidateStart = $latestStart;
                }
                $candidateEnd = $candidateStart + $grossMinutes;
                if ($candidateEnd > self::MINUTES_PER_DAY) {
                    continue;
                }

                if ($this->hasNonCoverageConflictWithWindow($existingEventsByStaffDay[$staffKey][$dayOfWeek] ?? [], $candidateStart, $candidateEnd)) {
                    continue;
                }

                if ($this->violatesCoreShiftMustRules(
                    dayOfWeek: $dayOfWeek,
                    referenceDate: $dayDate,
                    monthKey: $monthKey,
                    staffKey: $staffKey,
                    candidateStart: $candidateStart,
                    candidateEnd: $candidateEnd,
                    profile: $profile,
                    resolvedRules: $resolvedRules,
                    shiftTypesById: $shiftTypesById,
                    earlyShiftType: $earlyShiftType,
                    lateShiftType: $lateShiftType,
                    lateGapShiftType: $lateGapShiftType,
                    policy: $policy,
                    earlyCountByStaff: $earlyCountByStaff,
                    lateCountByStaff: $lateCountByStaff,
                    lateGapCountByStaff: $lateGapCountByStaff,
                    monthlyPhaseCounts: $monthlyPhaseCounts,
                    monthlyWeekdayPhaseCounts: $monthlyWeekdayPhaseCounts,
                    rollingEvaluator: $rollingEvaluator,
                    resolvedUnifiedFairnessRules: $resolvedUnifiedFairnessRules,
                )) {
                    continue;
                }

                if (!$this->satisfiesRestPeriod(
                    dayOfWeek: $dayOfWeek,
                    candidateStart: $candidateStart,
                    candidateEnd: $candidateEnd,
                    isMinor: $dailyMinorByStaff[$staffKey][$dayOfWeek],
                    policy: $policy,
                    staffDays: $workingDaysByStaff[$staffKey],
                    prevWeekLastEnd: $prevWeekLastEnds[$staffKey] ?? null,
                )) {
                    continue;
                }

                if ($this->wouldViolateAnyMaxStaff(
                    dayOfWeek: $dayOfWeek,
                    dayDate: $dayDate,
                    staff: $staff,
                    candidateStart: $candidateStart,
                    candidateEnd: $candidateEnd,
                    activeStaff: $activeStaff,
                    dailyQualifiedByStaff: $dailyQualifiedByStaff,
                    activeRules: $activeRules,
                    workingDaysByStaff: $workingDaysByStaff,
                )) {
                    continue;
                }

                $existingDay = $existingRowsByStaff[$staffKey]->days[$dayOfWeek] ?? null;
                $workingDaysByStaff[$staffKey][$dayOfWeek] = $this->buildPreservingDayEntry(
                    dayOfWeek: $dayOfWeek,
                    existingDay: $existingDay,
                    block1: $this->blockFromMinutes($candidateStart, $candidateEnd),
                    block2: null,
                    dayNote: $this->preserveNonAbsenceNote($existingDay),
                    fallbackDayEvents: $existingEventsByStaffDay[$staffKey][$dayOfWeek] ?? [],
                    autoGenerated: true,
                );
                $schedulable[$staffKey][$dayOfWeek] = false;
                --$remainingWorkdays[$staffKey];
                ++$assigned;
            }
        }

        return $assigned;
    }

    /**
     * @param array<int, DayEntryRecord>              $staffDays
     * @param ?array{dayOfWeek: int, endMinutes: int} $prevWeekLastEnd
     */
    private function satisfiesRestPeriod(
        int $dayOfWeek,
        int $candidateStart,
        int $candidateEnd,
        bool $isMinor,
        FairnessPolicyRecord $policy,
        array $staffDays,
        ?array $prevWeekLastEnd,
    ): bool {
        if (!$policy->enforceMinRestPeriod) {
            return true;
        }

        $minRest = $this->durationCalculator->minRestMinutes($isMinor);

        // Check previous day -> candidate day
        if ($dayOfWeek > 1) {
            $prevDay = $staffDays[$dayOfWeek - 1] ?? null;
            $prevEnd = $this->latestEndMinutes($prevDay);
            if ($prevEnd !== null) {
                $rest = (self::MINUTES_PER_DAY - $prevEnd) + $candidateStart;
                if ($rest < $minRest) {
                    return false;
                }
            }
        } elseif ($prevWeekLastEnd !== null) {
            // Previous week's Sunday (7) -> Monday (1) has 0 intermediate days; Saturday (6) -> 1; Friday (5) -> 2.
            $intermediateDays = max(0, 7 - $prevWeekLastEnd['dayOfWeek']);
            $rest = (self::MINUTES_PER_DAY - $prevWeekLastEnd['endMinutes'])
                + ($intermediateDays * self::MINUTES_PER_DAY)
                + $candidateStart;
            if ($rest < $minRest) {
                return false;
            }
        }

        // Check candidate day -> next day (including Fr->Sa and Sa->So even when includeWeekend=false!)
        if ($dayOfWeek < 7) {
            $nextDay = $staffDays[$dayOfWeek + 1] ?? null;
            $nextStart = $this->earliestStartMinutes($nextDay);
            if ($nextStart !== null) {
                $rest = (self::MINUTES_PER_DAY - $candidateEnd) + $nextStart;
                if ($rest < $minRest) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param list<StaffingRuleRecord> $activeRules
     *
     * @return array{0: list<StaffingRuleRecord>, 1: list<StaffingRuleRecord>, 2: list<StaffingRuleRecord>}
     */
    private function classifyBoundaryRules(
        array $activeRules,
        ?ShiftTypeRecord $earlyShiftType,
        ?ShiftTypeRecord $lateShiftType,
        ?ShiftTypeRecord $lateGapShiftType,
    ): array {
        $earlyRules = [];
        $lateRules = [];
        $lateGapRules = [];

        $earlyStart = $earlyShiftType !== null ? $this->shiftTypeStart($earlyShiftType) : null;
        $earlyEnd = $earlyShiftType !== null ? $this->shiftTypeEnd($earlyShiftType) : null;
        $lateStart = $lateShiftType !== null ? $this->shiftTypeStart($lateShiftType) : null;
        $lateEnd = $lateShiftType !== null ? $this->shiftTypeEnd($lateShiftType) : null;
        $lateGapStart = $lateGapShiftType !== null ? $this->shiftTypeStart($lateGapShiftType) : null;
        $lateGapEnd = $lateGapShiftType !== null ? $this->shiftTypeEnd($lateGapShiftType) : null;

        $latestRuleEnd = 0;
        foreach ($activeRules as $rule) {
            $latestRuleEnd = max($latestRuleEnd, ($rule->endHour * 60) + $rule->endMinute);
        }

        foreach ($activeRules as $rule) {
            $rStart = ($rule->startHour * 60) + $rule->startMinute;
            $rEnd = ($rule->endHour * 60) + $rule->endMinute;
            $rDuration = $rEnd - $rStart;

            $isLateByType = $lateShiftType !== null
                && ($rule->shiftTypeId === $lateShiftType->id || ($rStart === $lateStart && $rEnd === $lateEnd));
            $isLateByWindow = $rEnd >= 1020 && $rStart >= 960 && $rDuration <= 180 && $rEnd === $latestRuleEnd;

            if ($isLateByType || $isLateByWindow) {
                $lateRules[] = $rule;
                continue;
            }

            $isEarlyByType = $earlyShiftType !== null
                && ($rule->shiftTypeId === $earlyShiftType->id || ($rStart === $earlyStart && $rEnd === $earlyEnd));
            $isEarlyByWindow = $rStart < self::DEFAULT_MAIN_OPENING_MINUTES && $rEnd <= 480 && $rDuration <= 120;

            if ($isEarlyByType || $isEarlyByWindow) {
                $earlyRules[] = $rule;
                continue;
            }

            $isLateGapByType = $lateGapShiftType !== null
                && ($rule->shiftTypeId === $lateGapShiftType->id || ($rStart === $lateGapStart && $rEnd === $lateGapEnd));
            $isLateGapByWindow = $rStart >= 960 && $rEnd < $latestRuleEnd && $rDuration <= 90;

            if ($isLateGapByType || $isLateGapByWindow) {
                $lateGapRules[] = $rule;
            }
        }

        return [$earlyRules, $lateRules, $lateGapRules];
    }

    /**
     * @param list<string> $fallbackAliases
     */
    private function resolveShiftType(
        AutomationConfigRecord $config,
        string $configuredCode,
        array $fallbackAliases,
    ): ?ShiftTypeRecord {
        $candidates = [];
        $normalizedConfigured = $this->normalizeCode($configuredCode);
        if ($normalizedConfigured !== '') {
            $candidates[] = $normalizedConfigured;
        }
        foreach ($fallbackAliases as $alias) {
            $candidates[] = $this->normalizeCode($alias);
        }

        foreach ($candidates as $needle) {
            foreach ($config->shiftTypes as $shiftType) {
                if (
                    $this->normalizeCode($shiftType->code) === $needle
                    || $this->normalizeCode($shiftType->name) === $needle
                ) {
                    return $shiftType;
                }
            }
        }

        return null;
    }

    private function findShiftTypeByIdFromTypes(
        string $shiftTypeId,
        ?ShiftTypeRecord ...$types,
    ): ?ShiftTypeRecord {
        foreach ($types as $type) {
            if ($type !== null && $type->id === $shiftTypeId) {
                return $type;
            }
        }

        return null;
    }

    private function normalizeCode(string $value): string
    {
        $lower = strtolower(trim($value));

        return str_replace(['ä', 'ö', 'ü', 'ß', ' ', '-', '_'], ['ae', 'oe', 'ue', 'ss', '', '', ''], $lower);
    }

    /**
     * @param list<StaffingRuleRecord> $activeRules
     * @param list<ShiftTypeRecord>    $shiftTypes
     *
     * @return array{0: int, 1: int}
     */
    private function resolveFacilityBounds(array $activeRules, array $shiftTypes): array
    {
        $earliest = \PHP_INT_MAX;
        $latest = 0;

        foreach ($activeRules as $rule) {
            $earliest = min($earliest, ($rule->startHour * 60) + $rule->startMinute);
            $latest = max($latest, ($rule->endHour * 60) + $rule->endMinute);
        }

        foreach ($shiftTypes as $shiftType) {
            $earliest = min($earliest, $this->shiftTypeStart($shiftType));
            $latest = max($latest, $this->shiftTypeEnd($shiftType));
        }

        if ($earliest === \PHP_INT_MAX || $latest <= $earliest) {
            return [
                (EmployeeSchedulingProfileRecord::DEFAULT_EARLIEST_START_HOUR * 60) + EmployeeSchedulingProfileRecord::DEFAULT_EARLIEST_START_MINUTE,
                (EmployeeSchedulingProfileRecord::DEFAULT_LATEST_END_HOUR * 60) + EmployeeSchedulingProfileRecord::DEFAULT_LATEST_END_MINUTE,
            ];
        }

        return [$earliest, $latest];
    }

    /**
     * @param list<StaffingRuleRecord> $lateRules
     *
     * @return array{0: int, 1: int}
     */
    private function resolveLateWindow(array $lateRules, ?ShiftTypeRecord $lateShiftType): array
    {
        if ($lateRules !== []) {
            $start = \PHP_INT_MAX;
            $end = 0;
            foreach ($lateRules as $rule) {
                $start = min($start, ($rule->startHour * 60) + $rule->startMinute);
                $end = max($end, ($rule->endHour * 60) + $rule->endMinute);
            }

            return [$start, $end];
        }

        if ($lateShiftType !== null) {
            return [$this->shiftTypeStart($lateShiftType), $this->shiftTypeEnd($lateShiftType)];
        }

        return [990, 1050]; // 16:30 - 17:30
    }

    /**
     * @param list<StaffingRuleRecord> $rules
     *
     * @return ?array{0: int, 1: int}
     */
    private function resolvePhaseWindow(array $rules, ?ShiftTypeRecord $shiftType): ?array
    {
        if ($rules !== []) {
            $start = \PHP_INT_MAX;
            $end = 0;
            foreach ($rules as $rule) {
                $start = min($start, ($rule->startHour * 60) + $rule->startMinute);
                $end = max($end, ($rule->endHour * 60) + $rule->endMinute);
            }

            return [$start, $end];
        }

        if ($shiftType !== null) {
            return [$this->shiftTypeStart($shiftType), $this->shiftTypeEnd($shiftType)];
        }

        return null;
    }

    /**
     * Scans all other weeks in the workspace belonging to the same calendar month(s)
     * as the target week to compute monthly and weekday-monthly boundary shift counts.
     *
     * @param list<string>                   $touchedMonths
     * @param array<int, WeekScheduleRecord> $weeksByNumber
     * @param ?array{0: int, 1: int}         $earlyWindow
     * @param ?array{0: int, 1: int}         $lateGapWindow
     *
     * @return array{
     *     0: array<'early'|'late'|'late_gap', array<string, array<string, int>>>,
     *     1: array<'early'|'late'|'late_gap', array<string, array<int, array<string, int>>>>,
     * }
     */
    private function collectMonthlyPhaseCounts(
        int $planningYear,
        int $targetWeekNumber,
        int $toWeek,
        ApplyConflictMode $conflictMode,
        array $touchedMonths,
        array $weeksByNumber,
        int $lateWindowStart,
        int $lateWindowEnd,
        ?array $earlyWindow,
        ?array $lateGapWindow,
        bool $replaceAutoGenerated = false,
    ): array {
        /** @var array<'early'|'late'|'late_gap', array<string, array<string, int>>> $monthly */
        $monthly = ['early' => [], 'late' => [], 'late_gap' => []];
        /** @var array<'early'|'late'|'late_gap', array<string, array<int, array<string, int>>>> $monthlyWeekday */
        $monthlyWeekday = ['early' => [], 'late' => [], 'late_gap' => []];

        $touchedSet = array_fill_keys($touchedMonths, true);

        foreach ($weeksByNumber as $otherWeekNum => $otherWeek) {
            if ($otherWeekNum === $targetWeekNumber) {
                continue;
            }
            if ($conflictMode === ApplyConflictMode::PreserveAbsencesOnly && $otherWeekNum > $targetWeekNumber && $otherWeekNum <= $toWeek) {
                continue;
            }

            $otherIsoWeek = new IsoWeek($planningYear, $otherWeekNum);
            /** @var array<int, string> $matchingDayMonths */
            $matchingDayMonths = [];
            for ($d = 1; $d <= 5; ++$d) {
                $mKey = $otherIsoWeek->weekday($d)->format('Y-m');
                if (isset($touchedSet[$mKey])) {
                    $matchingDayMonths[$d] = $mKey;
                }
            }

            if ($matchingDayMonths === []) {
                continue;
            }

            foreach ($otherWeek->employeeRows as $row) {
                $staffKey = $row->staffId->toString();
                foreach ($matchingDayMonths as $d => $mKey) {
                    $dayEntry = $row->days[$d] ?? null;
                    if ($dayEntry === null || !$this->hasExistingShift($dayEntry)) {
                        continue;
                    }
                    if ($replaceAutoGenerated && $dayEntry->autoGenerated && !$dayEntry->planningState->isProtectedFromAutoSchedule() && $otherWeekNum > $targetWeekNumber && $otherWeekNum <= $toWeek) {
                        continue;
                    }

                    if ($this->entryCoversWindow($dayEntry, $lateWindowStart, $lateWindowEnd)) {
                        $monthly['late'][$mKey][$staffKey] = ($monthly['late'][$mKey][$staffKey] ?? 0) + 1;
                        $monthlyWeekday['late'][$mKey][$d][$staffKey] = ($monthlyWeekday['late'][$mKey][$d][$staffKey] ?? 0) + 1;
                    }
                    if ($earlyWindow !== null && $this->entryCoversWindow($dayEntry, $earlyWindow[0], $earlyWindow[1])) {
                        $monthly['early'][$mKey][$staffKey] = ($monthly['early'][$mKey][$staffKey] ?? 0) + 1;
                        $monthlyWeekday['early'][$mKey][$d][$staffKey] = ($monthlyWeekday['early'][$mKey][$d][$staffKey] ?? 0) + 1;
                    }
                    if ($lateGapWindow !== null && $this->entryCoversWindow($dayEntry, $lateGapWindow[0], $lateGapWindow[1])) {
                        $monthly['late_gap'][$mKey][$staffKey] = ($monthly['late_gap'][$mKey][$staffKey] ?? 0) + 1;
                        $monthlyWeekday['late_gap'][$mKey][$d][$staffKey] = ($monthlyWeekday['late_gap'][$mKey][$d][$staffKey] ?? 0) + 1;
                    }
                }
            }
        }

        return [$monthly, $monthlyWeekday];
    }

    /**
     * Extracts each employee's latest shift end in the previous week (preferring Sunday=7,
     * then Saturday=6, then Friday=5) so Monday rest checks respect manual weekend shifts.
     *
     * @return array<string, array{dayOfWeek: int, endMinutes: int}>
     */
    private function extractPreviousWeekEndInfo(?WeekScheduleRecord $week): array
    {
        if ($week === null) {
            return [];
        }

        $ends = [];
        foreach ($week->employeeRows as $row) {
            for ($day = 7; $day >= 5; --$day) {
                $dayEnd = $this->latestEndMinutes($row->days[$day] ?? null);
                if ($dayEnd !== null) {
                    $ends[$row->staffId->toString()] = [
                        'dayOfWeek' => $day,
                        'endMinutes' => $dayEnd,
                    ];
                    break;
                }
            }
        }

        return $ends;
    }

    /**
     * @param list<StaffMemberRecord> $staffMembers
     *
     * @return list<StaffMemberRecord>
     */
    private function sortedActiveStaff(array $staffMembers): array
    {
        $active = array_values(array_filter(
            $staffMembers,
            static fn (StaffMemberRecord $staff): bool => $staff->isActive && $staff->isScheduledInRoster,
        ));

        usort(
            $active,
            static fn (StaffMemberRecord $a, StaffMemberRecord $b): int => [$a->sortOrder, $a->displayName, $a->id->toString()]
                <=> [$b->sortOrder, $b->displayName, $b->id->toString()],
        );

        return $active;
    }

    /**
     * @param list<AreaId> $allowedAreaIds
     */
    private function isStaffInScope(StaffMemberRecord $staff, array $allowedAreaIds): bool
    {
        if ($allowedAreaIds === []) {
            return true;
        }

        if ($staff->areaId === null) {
            return false;
        }

        foreach ($allowedAreaIds as $allowedAreaId) {
            if ($allowedAreaId->equals($staff->areaId)) {
                return true;
            }
        }

        return false;
    }

    private function staffMatchesRuleScope(StaffMemberRecord $staff, StaffingRuleRecord $rule): bool
    {
        if ($rule->areaId === null) {
            return true;
        }

        return $staff->areaId !== null && $staff->areaId->equals($rule->areaId);
    }

    private function isProtectedAbsence(?DayEntryRecord $entry): bool
    {
        if ($entry === null || $entry->dayNote === null) {
            return false;
        }

        foreach ($this->absenceCatalog->splitTokens($entry->dayNote) as $token) {
            $normalized = $this->absenceCatalog->normalize($token);
            if (str_starts_with($normalized, 'mehrzeit ')) {
                return true;
            }
        }

        $category = $this->absenceCatalog->classify($entry->dayNote);
        if ($category === null) {
            return false;
        }

        return match ($category) {
            AbsenceCategory::FullPaid,
            AbsenceCategory::PartialQuarter,
            AbsenceCategory::PartialHalf,
            AbsenceCategory::PartialThreeQuarters,
            AbsenceCategory::NonWorkingDayTargetReduction,
            AbsenceCategory::UnpaidNoTargetReduction => true,
            AbsenceCategory::InfoOnly,
            AbsenceCategory::NoBreakOverride => false,
        };
    }

    private function isFullAbsence(DayEntryRecord $entry): bool
    {
        $category = $this->absenceCatalog->classify($entry->dayNote);
        if ($category === null) {
            return false;
        }

        return match ($category) {
            AbsenceCategory::FullPaid,
            AbsenceCategory::UnpaidNoTargetReduction,
            AbsenceCategory::NonWorkingDayTargetReduction => true,
            default => false,
        };
    }

    private function preserveNonAbsenceNote(?DayEntryRecord $existingDay): ?string
    {
        if ($existingDay === null || $existingDay->dayNote === null) {
            return null;
        }

        return $this->isProtectedAbsence($existingDay) ? null : $existingDay->dayNote;
    }

    private function hasExistingShift(?DayEntryRecord $entry): bool
    {
        return $entry !== null && ($entry->block1 !== null || $entry->block2 !== null);
    }

    private function entryCoversWindow(DayEntryRecord $entry, int $windowStart, int $windowEnd): bool
    {
        if ($this->isFullAbsence($entry)) {
            return false;
        }

        foreach ([$entry->block1, $entry->block2] as $block) {
            if ($block === null) {
                continue;
            }
            $bStart = ($block->startHour * 60) + $block->startMinute;
            $bEnd = ($block->endHour * 60) + $block->endMinute;
            if ($bStart <= $windowStart && $bEnd >= $windowEnd) {
                return true;
            }
        }

        return false;
    }

    private function entryCoversMinute(DayEntryRecord $entry, int $minute): bool
    {
        foreach ([$entry->block1, $entry->block2] as $block) {
            if ($block === null) {
                continue;
            }
            $bStart = ($block->startHour * 60) + $block->startMinute;
            $bEnd = ($block->endHour * 60) + $block->endMinute;
            if ($bStart <= $minute && $bEnd > $minute) {
                return true;
            }
        }

        return false;
    }

    private function earliestStartMinutes(?DayEntryRecord $entry): ?int
    {
        if ($entry === null || $this->isFullAbsence($entry)) {
            return null;
        }

        $earliest = null;
        foreach ([$entry->block1, $entry->block2] as $block) {
            if ($block === null) {
                continue;
            }
            $start = ($block->startHour * 60) + $block->startMinute;
            $earliest = $earliest === null ? $start : min($earliest, $start);
        }

        return $earliest;
    }

    private function latestEndMinutes(?DayEntryRecord $entry): ?int
    {
        if ($entry === null || $this->isFullAbsence($entry)) {
            return null;
        }

        $latest = null;
        foreach ([$entry->block1, $entry->block2] as $block) {
            if ($block === null) {
                continue;
            }
            $end = ($block->endHour * 60) + $block->endMinute;
            $latest = $latest === null ? $end : max($latest, $end);
        }

        return $latest;
    }

    /**
     * @param list<DayEventRecord> $dayEvents
     */
    private function hasNonCoverageConflictWithWindow(array $dayEvents, int $windowStart, int $windowEnd): bool
    {
        foreach ($dayEvents as $event) {
            if ($event->countsInGroupCoverage) {
                continue;
            }

            $eventStart = $event->startTotalMinutes() ?? 0;
            $eventEnd = $event->endTotalMinutes() ?? self::MINUTES_PER_DAY;
            if ($eventStart < $windowEnd && $eventEnd > $windowStart) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{start: int, end: int}> $intervals
     */
    private function coversSlice(array $intervals, int $sliceStart, int $sliceEnd): bool
    {
        foreach ($intervals as $interval) {
            if ($interval['start'] <= $sliceStart && $interval['end'] >= $sliceEnd) {
                return true;
            }
        }

        return false;
    }

    private function shiftTypeStart(ShiftTypeRecord $shiftType): int
    {
        return ($shiftType->startHour * 60) + $shiftType->startMinute;
    }

    private function shiftTypeEnd(ShiftTypeRecord $shiftType): int
    {
        return ($shiftType->endHour * 60) + $shiftType->endMinute;
    }

    private function blockFromMinutes(int $startMinutes, int $endMinutes): ShiftBlockRecord
    {
        return new ShiftBlockRecord(
            startHour: intdiv($startMinutes, 60),
            startMinute: $startMinutes % 60,
            endHour: intdiv($endMinutes, 60),
            endMinute: $endMinutes % 60,
        );
    }

    private function assertValidWeekRange(int $planningYear, int $fromWeek, int $toWeek): void
    {
        $maxWeeks = IsoWeek::weeksInYear($planningYear);
        if ($fromWeek < 1 || $toWeek < 1 || $fromWeek > $maxWeeks || $toWeek > $maxWeeks) {
            throw new \InvalidArgumentException(sprintf('Kalenderwochen muessen zwischen 1 und %d liegen.', $maxWeeks));
        }

        if ($fromWeek > $toWeek) {
            throw new \InvalidArgumentException('Start-Kalenderwoche darf nicht nach der End-Kalenderwoche liegen.');
        }
    }

    private function deterministicVariationHash(int $variationSeed, string $contextKey): int
    {
        return crc32(sprintf('%d|%s', $variationSeed, $contextKey)) & 0x7FFFFFFF;
    }

    private function deterministicVariationScore(int $variationSeed, string $contextKey, int $amplitude): int
    {
        if ($variationSeed <= 0 || $amplitude <= 0) {
            return 0;
        }

        return $this->deterministicVariationHash($variationSeed, $contextKey) % ($amplitude + 1);
    }

    /**
     * Expands rules with scopeMode === EachArea into one Area-scoped rule per active facility area.
     *
     * @param list<StaffingRuleRecord>  $rules
     * @param list<FacilityAreaSummary> $areas
     *
     * @return list<StaffingRuleRecord>
     */
    private function expandEachAreaRules(array $rules, array $areas): array
    {
        $sortedAreas = $areas;
        usort(
            $sortedAreas,
            static fn (FacilityAreaSummary $a, FacilityAreaSummary $b): int => [$a->sortOrder, mb_strtolower($a->name), $a->id->toString()]
                <=> [$b->sortOrder, mb_strtolower($b->name), $b->id->toString()],
        );

        $expanded = [];
        foreach ($rules as $rule) {
            if ($rule->scopeMode !== StaffingRuleScopeMode::EachArea) {
                $expanded[] = $rule;
                continue;
            }

            foreach ($sortedAreas as $area) {
                $expanded[] = new StaffingRuleRecord(
                    id: $rule->id,
                    name: $rule->name,
                    areaId: $area->id,
                    weekdays: $rule->weekdays,
                    shiftTypeId: $rule->shiftTypeId,
                    startHour: $rule->startHour,
                    startMinute: $rule->startMinute,
                    endHour: $rule->endHour,
                    endMinute: $rule->endMinute,
                    minStaff: $rule->minStaff,
                    idealStaff: $rule->idealStaff,
                    maxStaff: $rule->maxStaff,
                    minQualifiedAdults: $rule->minQualifiedAdults,
                    requireKeyHolder: $rule->requireKeyHolder,
                    isActive: $rule->isActive,
                    scopeMode: StaffingRuleScopeMode::Area,
                );
            }
        }

        return $expanded;
    }

    /**
     * Pre-resolves unified fairness shift-limit rules to concrete minute windows [start, end].
     *
     * @param list<ShiftTypeRecord>  $shiftTypes
     * @param ?array{0: int, 1: int} $earlyWindow
     * @param ?array{0: int, 1: int} $lateGapWindow
     *
     * @return list<array{rule: FairnessLimitRuleRecord, start: int, end: int}>
     */
    private function resolveUnifiedFairnessRules(
        FairnessPolicyRecord $policy,
        array $shiftTypes,
        int $lateWindowStart,
        int $lateWindowEnd,
        ?array $earlyWindow,
        ?array $lateGapWindow,
    ): array {
        if ($policy->limitRules === null) {
            return [];
        }

        $shiftTypesByCode = [];
        foreach ($shiftTypes as $shiftType) {
            $shiftTypesByCode[mb_strtolower(trim($shiftType->code))] = $shiftType;
        }

        $resolved = [];
        foreach ($policy->limitRules as $rule) {
            if ($rule->targetMode === FairnessLimitTargetMode::ManualRange) {
                $start = $rule->startMinutes();
                $end = $rule->endMinutes();
                if ($start !== null && $end !== null) {
                    $resolved[] = ['rule' => $rule, 'start' => $start, 'end' => $end];
                }
                continue;
            }

            $code = mb_strtolower(trim($rule->shiftTypeCode ?? ''));
            if ($code === '') {
                continue;
            }

            $matchedType = $shiftTypesByCode[$code] ?? null;
            if ($matchedType !== null) {
                $resolved[] = [
                    'rule' => $rule,
                    'start' => $this->shiftTypeStart($matchedType),
                    'end' => $this->shiftTypeEnd($matchedType),
                ];
                continue;
            }

            if ($code === mb_strtolower($policy->lateShiftTypeCode)) {
                $resolved[] = ['rule' => $rule, 'start' => $lateWindowStart, 'end' => $lateWindowEnd];
            } elseif ($earlyWindow !== null && $code === mb_strtolower($policy->earlyShiftTypeCode)) {
                $resolved[] = ['rule' => $rule, 'start' => $earlyWindow[0], 'end' => $earlyWindow[1]];
            } elseif ($lateGapWindow !== null && $code === mb_strtolower($policy->lateGapShiftTypeCode)) {
                $resolved[] = ['rule' => $rule, 'start' => $lateGapWindow[0], 'end' => $lateGapWindow[1]];
            }
        }

        return $resolved;
    }

    /**
     * Neutralizes sensitive sick-leave reasons or personal multi-token free text in rolling-roster skip notes
     * so infoNotes never leak DSGVO-sensitive diagnoses or private remarks.
     */
    private function neutralizeRollingAbsenceReason(?string $dayNote): string
    {
        $trimmed = trim((string) $dayNote);
        if ($trimmed === '') {
            return 'abwesend';
        }

        if ($this->absenceCatalog->isSensitiveAbsenceNote($trimmed) || $this->absenceCatalog->isSickLeaveNote($trimmed)) {
            return 'abwesend/gesperrt';
        }

        $tokens = $this->absenceCatalog->splitTokens($trimmed);
        if (count($tokens) !== 1) {
            return 'abwesend/gesperrt';
        }

        $normalized = $this->absenceCatalog->normalize($tokens[0]);
        $safeLabels = [
            'urlaub' => true,
            'u' => true,
            'azv' => true,
            'regenerationstag' => true,
            'rt' => true,
            'bildungsurlaub' => true,
            'bu' => true,
            'fortbildung' => true,
            'fobi' => true,
            'homeoffice' => true,
            'ho' => true,
            'frei' => true,
            'schule' => true,
            's' => true,
            'blockschule' => true,
            'bs' => true,
        ];

        return isset($safeLabels[$normalized]) ? $trimmed : 'abwesend/gesperrt';
    }

    /**
     * Emits concise, deduplicated, DSGVO-safe German shortfall diagnostics whenever a hard MUSS
     * staffing rule remains genuinely understaffed after solving (in both rules and rolling modes).
     *
     * @param array<int, string>                                                              $weekMonthKeys
     * @param list<StaffingRuleRecord>                                                        $activeRules
     * @param list<StaffingRuleRecord>                                                        $earlyRules
     * @param list<StaffingRuleRecord>                                                        $lateRules
     * @param list<StaffingRuleRecord>                                                        $lateGapRules
     * @param array<string, ShiftTypeRecord>                                                  $shiftTypesById
     * @param list<StaffMemberRecord>                                                         $activeStaff
     * @param list<AreaId>                                                                    $allowedAreaIds
     * @param array<string, EmployeeSchedulingProfileRecord>                                  $profilesByStaff
     * @param array<string, ResolvedEmployeeRules>                                            $resolvedRulesByStaff
     * @param array<string, ResolvedWeekContract>                                             $resolvedWeeksByStaff
     * @param array<string, array<int, DailyShiftDuration>>                                   $durationsByStaffDay
     * @param array<string, array<int, bool>>                                                 $dailyQualifiedByStaff
     * @param array<string, array<int, bool>>                                                 $dailyMinorByStaff
     * @param array<string, array<int, DayEntryRecord>>                                       $workingDaysByStaff
     * @param array<string, int>                                                              $earlyCountByStaff
     * @param array<string, int>                                                              $lateCountByStaff
     * @param array<string, int>                                                              $lateGapCountByStaff
     * @param array<'early'|'late'|'late_gap', array<string, array<string, int>>>             $monthlyPhaseCounts
     * @param array<'early'|'late'|'late_gap', array<string, array<int, array<string, int>>>> $monthlyWeekdayPhaseCounts
     * @param array<string, array{dayOfWeek: int, endMinutes: int}>                           $prevWeekLastEnds
     * @param array<string, array<int, list<DayEventRecord>>>                                 $existingEventsByStaffDay
     * @param list<array{rule: FairnessLimitRuleRecord, start: int, end: int}>                $resolvedUnifiedFairnessRules
     *
     * @return list<string>
     */
    private function collectHardShortfallInfoNotes(
        int $weekNumber,
        bool $isMultiWeek,
        bool $includeWeekend,
        IsoWeek $targetIsoWeek,
        array $weekMonthKeys,
        WeekCoverageReport $coverageReport,
        array $activeRules,
        array $earlyRules,
        array $lateRules,
        array $lateGapRules,
        ?ShiftTypeRecord $earlyShiftType,
        ?ShiftTypeRecord $lateShiftType,
        ?ShiftTypeRecord $lateGapShiftType,
        array $shiftTypesById,
        array $activeStaff,
        array $allowedAreaIds,
        array $profilesByStaff,
        array $resolvedRulesByStaff,
        array $resolvedWeeksByStaff,
        array $durationsByStaffDay,
        array $dailyQualifiedByStaff,
        array $dailyMinorByStaff,
        FairnessPolicyRecord $policy,
        array $workingDaysByStaff,
        array $earlyCountByStaff,
        array $lateCountByStaff,
        array $lateGapCountByStaff,
        array $monthlyPhaseCounts,
        array $monthlyWeekdayPhaseCounts,
        RollingShiftCountEvaluator $rollingEvaluator,
        array $prevWeekLastEnds,
        array $existingEventsByStaffDay,
        array $resolvedUnifiedFairnessRules,
    ): array {
        /** @var array<string, StaffingRuleRecord> $rulesByKey */
        $rulesByKey = [];
        foreach ($activeRules as $rule) {
            $rulesByKey[$this->ruleFindingKey($rule->id, $rule->areaId?->toString())] = $rule;
        }

        /** @var array<string, 'early'|'late'|'late_gap'> $phaseByRuleKey */
        $phaseByRuleKey = [];
        foreach ($earlyRules as $rule) {
            $phaseByRuleKey[$this->ruleFindingKey($rule->id, $rule->areaId?->toString())] = 'early';
        }
        foreach ($lateRules as $rule) {
            $phaseByRuleKey[$this->ruleFindingKey($rule->id, $rule->areaId?->toString())] = 'late';
        }
        foreach ($lateGapRules as $rule) {
            $phaseByRuleKey[$this->ruleFindingKey($rule->id, $rule->areaId?->toString())] = 'late_gap';
        }

        $notes = [];
        /** @var array<string, true> $emittedKeys */
        $emittedKeys = [];
        $weekPrefix = $isMultiWeek ? sprintf('KW %d ', $weekNumber) : '';

        foreach ($coverageReport->findings as $finding) {
            if ($finding->status !== CoverageStatus::Violation) {
                continue;
            }
            if ($finding->dayOfWeek >= 6 && !$includeWeekend) {
                continue;
            }

            $isHeadcountShortfall = $finding->minObservedStaff < $finding->minStaff;
            $isQualifiedShortfall = $finding->minObservedQualifiedAdults < $finding->minQualifiedAdults;
            $isKeyHolderShortfall = $finding->requireKeyHolder && !$finding->keyHolderCovered;
            if (!$isHeadcountShortfall && !$isQualifiedShortfall && !$isKeyHolderShortfall) {
                continue;
            }

            $ruleKey = $this->ruleFindingKey($finding->ruleId, $finding->areaId);
            $dedupKey = sprintf('%d|%s', $finding->dayOfWeek, $ruleKey);
            if (isset($emittedKeys[$dedupKey])) {
                continue;
            }
            $emittedKeys[$dedupKey] = true;

            $rule = $rulesByKey[$ruleKey] ?? null;
            $counts = [
                'absent_locked' => 0,
                'already_scheduled' => 0,
                'rest_11h' => 0,
                'rest_12h' => 0,
                'must_rule_limit' => 0,
                'area_qualification' => 0,
            ];

            if ($rule !== null) {
                $phase = $phaseByRuleKey[$ruleKey] ?? null;
                $shiftType = match ($phase) {
                    'early' => $earlyShiftType,
                    'late' => $lateShiftType,
                    'late_gap' => $lateGapShiftType,
                    default => $rule->shiftTypeId !== null ? ($shiftTypesById[$rule->shiftTypeId] ?? null) : null,
                };
                $referenceDate = $targetIsoWeek->weekday($finding->dayOfWeek);
                $monthKey = $weekMonthKeys[$finding->dayOfWeek];

                foreach ($activeStaff as $staff) {
                    $category = $this->classifyStaffShortfallReason(
                        staff: $staff,
                        finding: $finding,
                        rule: $rule,
                        phase: $phase,
                        shiftType: $shiftType,
                        referenceDate: $referenceDate,
                        monthKey: $monthKey,
                        activeStaff: $activeStaff,
                        allowedAreaIds: $allowedAreaIds,
                        profilesByStaff: $profilesByStaff,
                        resolvedRulesByStaff: $resolvedRulesByStaff,
                        resolvedWeeksByStaff: $resolvedWeeksByStaff,
                        durationsByStaffDay: $durationsByStaffDay,
                        dailyQualifiedByStaff: $dailyQualifiedByStaff,
                        dailyMinorByStaff: $dailyMinorByStaff,
                        activeRules: $activeRules,
                        policy: $policy,
                        workingDaysByStaff: $workingDaysByStaff,
                        earlyCountByStaff: $earlyCountByStaff,
                        lateCountByStaff: $lateCountByStaff,
                        lateGapCountByStaff: $lateGapCountByStaff,
                        monthlyPhaseCounts: $monthlyPhaseCounts,
                        monthlyWeekdayPhaseCounts: $monthlyWeekdayPhaseCounts,
                        rollingEvaluator: $rollingEvaluator,
                        prevWeekLastEnds: $prevWeekLastEnds,
                        existingEventsByStaffDay: $existingEventsByStaffDay,
                        resolvedUnifiedFairnessRules: $resolvedUnifiedFairnessRules,
                    );
                    if ($category !== null) {
                        ++$counts[$category];
                    }
                }
            }

            $causeParts = [];
            if ($counts['absent_locked'] > 0) {
                $causeParts[] = sprintf('%d abwesend/gesperrt', $counts['absent_locked']);
            }
            if ($counts['already_scheduled'] > 0) {
                $causeParts[] = sprintf('%d bereits eingeteilt', $counts['already_scheduled']);
            }
            if ($counts['rest_11h'] > 0) {
                $causeParts[] = sprintf('%d Ruhezeit < 11 h', $counts['rest_11h']);
            }
            if ($counts['rest_12h'] > 0) {
                $causeParts[] = sprintf('%d Ruhezeit < 12 h', $counts['rest_12h']);
            }
            if ($counts['must_rule_limit'] > 0) {
                $causeParts[] = sprintf('%d Muss-Regel/Limit', $counts['must_rule_limit']);
            }
            if ($counts['area_qualification'] > 0) {
                $causeParts[] = sprintf('%d Bereich/Qualifikation', $counts['area_qualification']);
            }

            $dayLabel = self::WEEKDAY_LABELS[$finding->dayOfWeek] ?? sprintf('Tag %d', $finding->dayOfWeek);
            $ruleLabel = ($finding->areaName !== null && $finding->areaName !== '')
                ? sprintf('%s - %s', $finding->ruleName, $finding->areaName)
                : $finding->ruleName;

            if ($isHeadcountShortfall) {
                $deficitLabel = sprintf('%d/%d besetzt', $finding->minObservedStaff, $finding->minStaff);
            } elseif ($isQualifiedShortfall) {
                $deficitLabel = sprintf('%d/%d Fachkraefte', $finding->minObservedQualifiedAdults, $finding->minQualifiedAdults);
            } else {
                $deficitLabel = 'kein Schluesseltraeger';
            }

            $reasonSuffix = $causeParts !== [] ? sprintf(' (%s)', implode(', ', $causeParts)) : '';
            $notes[] = sprintf(
                '%s%s %s (%s): Muss-Besetzung nicht vollstaendig erfuellbar - keine weiteren konfliktfreien Mitarbeitenden verfuegbar%s.',
                $weekPrefix,
                $dayLabel,
                $ruleLabel,
                $deficitLabel,
                $reasonSuffix,
            );
        }

        return $notes;
    }

    /**
     * Classifies why a single active employee could not fill an understaffed hard MUSS staffing rule
     * into a strictly neutral, DSGVO-safe category (or returns null when the employee already covers it).
     *
     * @param 'early'|'late'|'late_gap'|null                                                  $phase
     * @param list<StaffMemberRecord>                                                         $activeStaff
     * @param list<AreaId>                                                                    $allowedAreaIds
     * @param array<string, EmployeeSchedulingProfileRecord>                                  $profilesByStaff
     * @param array<string, ResolvedEmployeeRules>                                            $resolvedRulesByStaff
     * @param array<string, ResolvedWeekContract>                                             $resolvedWeeksByStaff
     * @param array<string, array<int, DailyShiftDuration>>                                   $durationsByStaffDay
     * @param array<string, array<int, bool>>                                                 $dailyQualifiedByStaff
     * @param array<string, array<int, bool>>                                                 $dailyMinorByStaff
     * @param list<StaffingRuleRecord>                                                        $activeRules
     * @param array<string, array<int, DayEntryRecord>>                                       $workingDaysByStaff
     * @param array<string, int>                                                              $earlyCountByStaff
     * @param array<string, int>                                                              $lateCountByStaff
     * @param array<string, int>                                                              $lateGapCountByStaff
     * @param array<'early'|'late'|'late_gap', array<string, array<string, int>>>             $monthlyPhaseCounts
     * @param array<'early'|'late'|'late_gap', array<string, array<int, array<string, int>>>> $monthlyWeekdayPhaseCounts
     * @param array<string, array{dayOfWeek: int, endMinutes: int}>                           $prevWeekLastEnds
     * @param array<string, array<int, list<DayEventRecord>>>                                 $existingEventsByStaffDay
     * @param list<array{rule: FairnessLimitRuleRecord, start: int, end: int}>                $resolvedUnifiedFairnessRules
     *
     * @return 'absent_locked'|'already_scheduled'|'rest_11h'|'rest_12h'|'must_rule_limit'|'area_qualification'|null
     */
    private function classifyStaffShortfallReason(
        StaffMemberRecord $staff,
        DayRuleCoverageFinding $finding,
        StaffingRuleRecord $rule,
        ?string $phase,
        ?ShiftTypeRecord $shiftType,
        \DateTimeImmutable $referenceDate,
        string $monthKey,
        array $activeStaff,
        array $allowedAreaIds,
        array $profilesByStaff,
        array $resolvedRulesByStaff,
        array $resolvedWeeksByStaff,
        array $durationsByStaffDay,
        array $dailyQualifiedByStaff,
        array $dailyMinorByStaff,
        array $activeRules,
        FairnessPolicyRecord $policy,
        array $workingDaysByStaff,
        array $earlyCountByStaff,
        array $lateCountByStaff,
        array $lateGapCountByStaff,
        array $monthlyPhaseCounts,
        array $monthlyWeekdayPhaseCounts,
        RollingShiftCountEvaluator $rollingEvaluator,
        array $prevWeekLastEnds,
        array $existingEventsByStaffDay,
        array $resolvedUnifiedFairnessRules,
    ): ?string {
        $dayOfWeek = $finding->dayOfWeek;
        $staffKey = $staff->id->toString();
        $ruleStart = ($rule->startHour * 60) + $rule->startMinute;
        $ruleEnd = ($rule->endHour * 60) + $rule->endMinute;
        $finalEntry = $workingDaysByStaff[$staffKey][$dayOfWeek] ?? null;

        // Already covering the entire rule window in the required scope
        if ($finalEntry !== null) {
            $dayCoverage = $this->intervalSplitter->splitDay($staff, $finalEntry, $referenceDate);
            $scoped = $dayCoverage->intervalsForScope($rule->areaId);
            $clipped = $this->intervalSplitter->clipIntervals($scoped, $ruleStart, $ruleEnd);
            if ($this->coversSlice($clipped, $ruleStart, $ruleEnd)) {
                return null;
            }
        }

        // 1. Area scope or planner scope mismatch
        if (!$this->staffMatchesRuleScope($staff, $rule) || !$this->isStaffInScope($staff, $allowedAreaIds)) {
            return 'area_qualification';
        }

        // 2. Inactive, outgoing secondment, protected absence, full-flextime, or auto-schedule disabled
        if (!$resolvedWeeksByStaff[$staffKey]->dailyActive[$dayOfWeek]) {
            return 'absent_locked';
        }
        if ($finalEntry !== null && ($this->isProtectedAbsence($finalEntry) || $this->employmentResolver->matchesExternalWorkDay($staff, $finalEntry->dayNote))) {
            return 'absent_locked';
        }
        $profile = $profilesByStaff[$staffKey];
        if ($staff->flextimeConfig->isFullFlextime() || !$profile->autoScheduleEnabled) {
            return 'absent_locked';
        }

        // 3. Locked pre-existing shift (manual/pinned) or non-coverage day-event conflict
        $isProtectedExistingShift = $finalEntry !== null
            && ($this->hasExistingShift($finalEntry) || $finalEntry->isFlextimeDay)
            && (!$finalEntry->autoGenerated || $finalEntry->planningState->isProtectedFromAutoSchedule());
        if ($isProtectedExistingShift) {
            return 'already_scheduled';
        }
        if ($this->hasNonCoverageConflictWithWindow($existingEventsByStaffDay[$staffKey][$dayOfWeek] ?? [], $ruleStart, $ruleEnd)) {
            return 'already_scheduled';
        }

        // 4. Qualification or key-holder requirement
        $needQualified = $finding->minObservedQualifiedAdults < $finding->minQualifiedAdults;
        $needKeyHolder = $finding->requireKeyHolder && !$finding->keyHolderCovered;
        if ($finding->minObservedStaff < $finding->minStaff) {
            $remainingSlotsBeforeMin = max(1, $finding->minStaff - $finding->minObservedStaff);
            $mustBeQualified = $needQualified && ($finding->minQualifiedAdults - $finding->minObservedQualifiedAdults) >= $remainingSlotsBeforeMin;
            $mustBeKeyHolder = $needKeyHolder && $remainingSlotsBeforeMin <= 1;
        } else {
            $mustBeQualified = $needQualified;
            $mustBeKeyHolder = $needKeyHolder;
        }
        if (($mustBeQualified && !$dailyQualifiedByStaff[$staffKey][$dayOfWeek]) || ($mustBeKeyHolder && !$staff->isKeyHolder)) {
            return 'area_qualification';
        }

        // 5. Must rules, weekday blocks, shift allowances, time windows, rolling limits, and rest periods
        $dayContract = $resolvedWeeksByStaff[$staffKey]->dailyContracts[$dayOfWeek];
        if ($dayOfWeek <= 5 && $dayContract->distributionMode === DailyDistributionMode::CustomFixed && ($dayContract->fixedWeekdayHours[$dayOfWeek] ?? 0.0) <= 0.0) {
            return 'must_rule_limit';
        }
        if ($dayOfWeek <= 5 && !$profile->allowsWeekday($dayOfWeek)) {
            return 'must_rule_limit';
        }

        $duration = $durationsByStaffDay[$staffKey][$dayOfWeek];
        if ($duration->grossMinutes <= 0) {
            return 'must_rule_limit';
        }

        $isMinor = $dailyMinorByStaff[$staffKey][$dayOfWeek];

        if ($phase !== null) {
            if ($phase === 'early') {
                $candidateStart = $ruleStart;
                $candidateEnd = $candidateStart + $duration->grossMinutes;
                if ($candidateEnd < $ruleEnd || $candidateStart < 0 || $candidateEnd > self::MINUTES_PER_DAY) {
                    return 'must_rule_limit';
                }
            } else {
                $candidateEnd = $ruleEnd;
                $candidateStart = $candidateEnd - $duration->grossMinutes;
                if ($candidateStart > $ruleStart || $candidateStart < 0 || $candidateEnd > self::MINUTES_PER_DAY) {
                    return 'must_rule_limit';
                }
            }

            $allowance = $shiftType !== null ? $profile->findShiftAllowance($shiftType->id) : null;
            $currentPhaseCount = match ($phase) {
                'late' => $lateCountByStaff[$staffKey],
                'early' => $earlyCountByStaff[$staffKey],
                'late_gap' => $lateGapCountByStaff[$staffKey],
            };

            if ($allowance !== null) {
                if (!$allowance->allowsWeekday($dayOfWeek) || $currentPhaseCount >= $allowance->maxPerWeek) {
                    return 'must_rule_limit';
                }
            } else {
                if ($policy->limitRules === null && $phase === 'late' && $currentPhaseCount >= $policy->defaultMaxLateShiftsPerWeek) {
                    return 'must_rule_limit';
                }
                if ($candidateStart < $profile->earliestStartMinutes() || $candidateEnd > $profile->latestEndMinutes()) {
                    return 'must_rule_limit';
                }
            }

            $effectiveMaxPerMonth = ($allowance !== null && $allowance->maxPerMonth !== null)
                ? $allowance->maxPerMonth
                : ($policy->limitRules === null && $phase === 'late' ? $policy->defaultMaxLateShiftsPerMonth : null);
            $effectiveMaxWeekdayInMonth = ($allowance !== null && $allowance->maxForWeekdayInMonth($dayOfWeek) !== null)
                ? $allowance->maxForWeekdayInMonth($dayOfWeek)
                : ($policy->limitRules === null && $phase === 'late' ? $policy->defaultMaxLateShiftsForWeekdayInMonth($dayOfWeek) : null);

            if ($effectiveMaxPerMonth !== null && ($monthlyPhaseCounts[$phase][$monthKey][$staffKey] ?? 0) >= $effectiveMaxPerMonth) {
                return 'must_rule_limit';
            }
            if ($effectiveMaxWeekdayInMonth !== null && ($monthlyWeekdayPhaseCounts[$phase][$monthKey][$dayOfWeek][$staffKey] ?? 0) >= $effectiveMaxWeekdayInMonth) {
                return 'must_rule_limit';
            }

            $resolvedRules = $resolvedRulesByStaff[$staffKey];
            if ($shiftType !== null) {
                foreach ($resolvedRules->hardRollingLimits as $hardLimit) {
                    if ($hardLimit->shiftTypeId !== $shiftType->id) {
                        continue;
                    }
                    if ($rollingEvaluator->countInPeriod($staffKey, $phase, $referenceDate, $hardLimit->period) >= $hardLimit->maxCount) {
                        return 'must_rule_limit';
                    }
                }
            }

            if ($policy->limitRules !== null) {
                foreach ($resolvedUnifiedFairnessRules as $unified) {
                    $uRule = $unified['rule'];
                    if (!$uRule->matchesWeekday($dayOfWeek)) {
                        continue;
                    }
                    if ($candidateStart > $unified['start'] || $candidateEnd < $unified['end']) {
                        continue;
                    }
                    $uCount = $rollingEvaluator->countMatchingWindow(
                        staffKey: $staffKey,
                        referenceDate: $referenceDate,
                        period: $uRule->period,
                        windowStart: $unified['start'],
                        windowEnd: $unified['end'],
                        weekdays: $uRule->weekdays,
                    );
                    if ($uRule->maxMust !== null && $uCount >= $uRule->maxMust) {
                        return 'must_rule_limit';
                    }
                }
            } else {
                if ($phase === 'early' && $allowance?->rollingLimitCount === null) {
                    $facilityEarlyLimit = $policy->effectiveEarlyShiftRollingLimit();
                    if ($facilityEarlyLimit !== null && $rollingEvaluator->countInPeriod($staffKey, 'early', $referenceDate, $facilityEarlyLimit['period']) >= $facilityEarlyLimit['max']) {
                        return 'must_rule_limit';
                    }
                }
                if ($phase === 'late' && $allowance?->rollingLimitCount === null && $allowance?->maxPerMonth === null && $policy->defaultMaxLateShiftsLimit !== null && $policy->defaultLateShiftPeriod !== null) {
                    if ($rollingEvaluator->countInPeriod($staffKey, 'late', $referenceDate, $policy->defaultLateShiftPeriod) >= $policy->defaultMaxLateShiftsLimit) {
                        return 'must_rule_limit';
                    }
                }
            }

            if (!$this->satisfiesRestPeriod(
                dayOfWeek: $dayOfWeek,
                candidateStart: $candidateStart,
                candidateEnd: $candidateEnd,
                isMinor: $isMinor,
                policy: $policy,
                staffDays: $workingDaysByStaff[$staffKey],
                prevWeekLastEnd: $prevWeekLastEnds[$staffKey] ?? null,
            )) {
                return $isMinor ? 'rest_12h' : 'rest_11h';
            }

            if ($finalEntry === null && $this->wouldViolateAnyMaxStaff(
                dayOfWeek: $dayOfWeek,
                dayDate: $referenceDate,
                staff: $staff,
                candidateStart: $candidateStart,
                candidateEnd: $candidateEnd,
                activeStaff: $activeStaff,
                dailyQualifiedByStaff: $dailyQualifiedByStaff,
                activeRules: $activeRules,
                workingDaysByStaff: $workingDaysByStaff,
            )) {
                return 'must_rule_limit';
            }
        } elseif ($dayOfWeek >= 6) {
            if (!$this->satisfiesRestPeriod(
                dayOfWeek: $dayOfWeek,
                candidateStart: $ruleStart,
                candidateEnd: $ruleEnd,
                isMinor: $isMinor,
                policy: $policy,
                staffDays: $workingDaysByStaff[$staffKey],
                prevWeekLastEnd: $prevWeekLastEnds[$staffKey] ?? null,
            )) {
                return $isMinor ? 'rest_12h' : 'rest_11h';
            }
        } else {
            if ($shiftType !== null) {
                $allowance = $profile->findShiftAllowance($shiftType->id);
                if ($allowance !== null && (!$allowance->allowsWeekday($dayOfWeek) || $allowance->maxPerWeek === 0)) {
                    return 'must_rule_limit';
                }
            }

            $earliest = $profile->earliestStartMinutes();
            $latestStart = $profile->latestEndMinutes() - $duration->grossMinutes;
            if ($latestStart < $earliest || $profile->latestEndMinutes() <= $ruleStart || $earliest >= $ruleEnd) {
                return 'must_rule_limit';
            }

            $hasRestCompliantOverlap = false;
            $candidateStarts = [$earliest, $latestStart];
            for ($t = $earliest; $t <= $latestStart; $t += self::START_TIME_STEP_MINUTES) {
                $candidateStarts[] = $t;
            }
            if ($ruleStart >= $earliest && $ruleStart <= $latestStart) {
                $candidateStarts[] = $ruleStart;
            }
            $ruleEndAligned = $ruleEnd - $duration->grossMinutes;
            if ($ruleEndAligned >= $earliest && $ruleEndAligned <= $latestStart) {
                $candidateStarts[] = $ruleEndAligned;
            }
            foreach (array_unique($candidateStarts) as $t) {
                $end = $t + $duration->grossMinutes;
                if ($end <= $ruleStart || $t >= $ruleEnd || $end > self::MINUTES_PER_DAY) {
                    continue;
                }
                if ($this->satisfiesRestPeriod(
                    dayOfWeek: $dayOfWeek,
                    candidateStart: $t,
                    candidateEnd: $end,
                    isMinor: $isMinor,
                    policy: $policy,
                    staffDays: $workingDaysByStaff[$staffKey],
                    prevWeekLastEnd: $prevWeekLastEnds[$staffKey] ?? null,
                )) {
                    $hasRestCompliantOverlap = true;
                    break;
                }
            }
            if (!$hasRestCompliantOverlap) {
                return $isMinor ? 'rest_12h' : 'rest_11h';
            }
        }

        // 6. Auto-assigned to a different shift/flextime day on this weekday
        if ($finalEntry !== null && ($this->hasExistingShift($finalEntry) || $finalEntry->isFlextimeDay)) {
            return 'already_scheduled';
        }

        // 7. Weekly workday quota exhausted or other scheduling limit
        return 'must_rule_limit';
    }

    private function ruleFindingKey(string $ruleId, ?string $areaId): string
    {
        return sprintf('%s|%s', $ruleId, $areaId ?? '');
    }

    /**
     * Prevents Phase 2 core scheduling from accidentally assigning an employee to a shift window
     * that violates explicit shift-type Must exclusions, hard rolling limits, or unified maxMust caps.
     *
     * @param array<string, ShiftTypeRecord>                                                  $shiftTypesById
     * @param array<string, int>                                                              $earlyCountByStaff
     * @param array<string, int>                                                              $lateCountByStaff
     * @param array<string, int>                                                              $lateGapCountByStaff
     * @param array<'early'|'late'|'late_gap', array<string, array<string, int>>>             $monthlyPhaseCounts
     * @param array<'early'|'late'|'late_gap', array<string, array<int, array<string, int>>>> $monthlyWeekdayPhaseCounts
     * @param list<array{rule: FairnessLimitRuleRecord, start: int, end: int}>                $resolvedUnifiedFairnessRules
     */
    private function violatesCoreShiftMustRules(
        int $dayOfWeek,
        \DateTimeImmutable $referenceDate,
        string $monthKey,
        string $staffKey,
        int $candidateStart,
        int $candidateEnd,
        EmployeeSchedulingProfileRecord $profile,
        ResolvedEmployeeRules $resolvedRules,
        array $shiftTypesById,
        ?ShiftTypeRecord $earlyShiftType,
        ?ShiftTypeRecord $lateShiftType,
        ?ShiftTypeRecord $lateGapShiftType,
        FairnessPolicyRecord $policy,
        array $earlyCountByStaff,
        array $lateCountByStaff,
        array $lateGapCountByStaff,
        array $monthlyPhaseCounts,
        array $monthlyWeekdayPhaseCounts,
        RollingShiftCountEvaluator $rollingEvaluator,
        array $resolvedUnifiedFairnessRules,
    ): bool {
        foreach ($profile->shiftAllowances as $allowance) {
            $shiftType = $shiftTypesById[$allowance->shiftTypeId] ?? null;
            if ($shiftType === null) {
                continue;
            }
            if ($candidateStart > $this->shiftTypeStart($shiftType) || $candidateEnd < $this->shiftTypeEnd($shiftType)) {
                continue;
            }
            if (!$allowance->allowsWeekday($dayOfWeek) || $allowance->maxPerWeek === 0) {
                return true;
            }

            $phaseKey = $this->resolvePhaseKeyForShiftType($shiftType->id, $earlyShiftType, $lateShiftType, $lateGapShiftType);
            if ($phaseKey === null) {
                continue;
            }

            $currentPhaseCount = match ($phaseKey) {
                'early' => $earlyCountByStaff[$staffKey] ?? 0,
                'late' => $lateCountByStaff[$staffKey] ?? 0,
                'late_gap' => $lateGapCountByStaff[$staffKey] ?? 0,
            };
            if ($currentPhaseCount >= $allowance->maxPerWeek) {
                return true;
            }
            if ($allowance->maxPerMonth !== null && ($monthlyPhaseCounts[$phaseKey][$monthKey][$staffKey] ?? 0) >= $allowance->maxPerMonth) {
                return true;
            }
            $maxWeekdayMonth = $allowance->maxForWeekdayInMonth($dayOfWeek);
            if ($maxWeekdayMonth !== null && ($monthlyWeekdayPhaseCounts[$phaseKey][$monthKey][$dayOfWeek][$staffKey] ?? 0) >= $maxWeekdayMonth) {
                return true;
            }
        }

        foreach ($resolvedRules->hardRollingLimits as $hardLimit) {
            $shiftType = $shiftTypesById[$hardLimit->shiftTypeId] ?? null;
            if ($shiftType === null) {
                continue;
            }
            if ($candidateStart > $this->shiftTypeStart($shiftType) || $candidateEnd < $this->shiftTypeEnd($shiftType)) {
                continue;
            }

            $phaseKey = $this->resolvePhaseKeyForShiftType($shiftType->id, $earlyShiftType, $lateShiftType, $lateGapShiftType);
            if ($phaseKey !== null && $rollingEvaluator->countInPeriod($staffKey, $phaseKey, $referenceDate, $hardLimit->period) >= $hardLimit->maxCount) {
                return true;
            }
        }

        if ($policy->limitRules !== null) {
            foreach ($resolvedUnifiedFairnessRules as $unified) {
                $uRule = $unified['rule'];
                if ($uRule->maxMust === null || !$uRule->matchesWeekday($dayOfWeek)) {
                    continue;
                }
                if ($candidateStart > $unified['start'] || $candidateEnd < $unified['end']) {
                    continue;
                }
                $uCount = $rollingEvaluator->countMatchingWindow(
                    staffKey: $staffKey,
                    referenceDate: $referenceDate,
                    period: $uRule->period,
                    windowStart: $unified['start'],
                    windowEnd: $unified['end'],
                    weekdays: $uRule->weekdays,
                );
                if ($uCount >= $uRule->maxMust) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return 'early'|'late'|'late_gap'|null
     */
    private function resolvePhaseKeyForShiftType(
        string $shiftTypeId,
        ?ShiftTypeRecord $earlyShiftType,
        ?ShiftTypeRecord $lateShiftType,
        ?ShiftTypeRecord $lateGapShiftType,
    ): ?string {
        if ($earlyShiftType !== null && $shiftTypeId === $earlyShiftType->id) {
            return 'early';
        }
        if ($lateShiftType !== null && $shiftTypeId === $lateShiftType->id) {
            return 'late';
        }
        if ($lateGapShiftType !== null && $shiftTypeId === $lateGapShiftType->id) {
            return 'late_gap';
        }

        return null;
    }

    /**
     * @param list<DayEventRecord> $fallbackDayEvents
     */
    private function buildPreservingDayEntry(
        int $dayOfWeek,
        ?DayEntryRecord $existingDay,
        ?ShiftBlockRecord $block1,
        ?ShiftBlockRecord $block2,
        ?string $dayNote,
        array $fallbackDayEvents = [],
        bool $autoGenerated = true,
        bool $isFlextimeDay = false,
        string $flextimeLabel = '',
        ?PlanningCellState $planningState = null,
    ): DayEntryRecord {
        $events = ($existingDay !== null && $existingDay->dayEvents !== [])
            ? $existingDay->dayEvents
            : $fallbackDayEvents;

        return new DayEntryRecord(
            dayOfWeek: $dayOfWeek,
            block1: $block1,
            block2: $block2,
            dayNote: $dayNote,
            manualBreakCorrectionMinutes: 0,
            manualOvertimeCorrectionDecimal: $existingDay->manualOvertimeCorrectionDecimal ?? 0.0,
            manualOvertimeCorrectionMinutes: $existingDay->manualOvertimeCorrectionMinutes ?? 0,
            weeklyHoursOverride: $existingDay?->weeklyHoursOverride,
            timesheetRemarkOverride: $existingDay?->timesheetRemarkOverride,
            actualBlock1: $existingDay?->actualBlock1,
            actualBlock2: $existingDay?->actualBlock2,
            actualBreakCorrectionMinutes: $existingDay?->actualBreakCorrectionMinutes,
            actualCorrectionReason: $existingDay?->actualCorrectionReason,
            actualRecordedByDisplayName: $existingDay?->actualRecordedByDisplayName,
            dayEvents: $events,
            additionalBlocks: [],
            actualAdditionalBlocks: $existingDay->actualAdditionalBlocks ?? [],
            employeeTimesheetNote: $existingDay?->employeeTimesheetNote,
            autoGenerated: $autoGenerated,
            isFlextimeDay: $isFlextimeDay,
            flextimeLabel: $flextimeLabel,
            planningState: $planningState,
        );
    }

    private function hasPreservedNonShiftMetadata(DayEntryRecord $entry): bool
    {
        return $entry->dayEvents !== []
            || $entry->actualBlock1 !== null
            || $entry->actualBlock2 !== null
            || $entry->actualAdditionalBlocks !== []
            || $entry->employeeTimesheetNote !== null
            || $entry->timesheetRemarkOverride !== null
            || $entry->manualOvertimeCorrectionDecimal !== 0.0
            || $entry->manualOvertimeCorrectionMinutes !== 0
            || $entry->weeklyHoursOverride !== null;
    }

    private function hasMustBlockedWeekday(ResolvedEmployeeRules $resolvedRules, int $dayOfWeek): bool
    {
        foreach ($resolvedRules->appliedTemplates as $template) {
            if ($template->priority === RulePriority::Must && in_array($dayOfWeek, $template->blockedWeekdays, true)) {
                return true;
            }
        }

        return false;
    }
}
