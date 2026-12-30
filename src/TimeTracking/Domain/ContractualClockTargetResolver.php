<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\Contracts\Workspace\DailyDistributionMode;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\ResolvedContract;
use App\Contracts\Workspace\ResolvedWeekContract;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\Minutes;
use App\ShiftPlanning\Domain\AbsenceCategory;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\WeeklyCalculationInput;

/**
 * Resolves the contractual daily reference target (and weekly progress summary) for the live clock
 * and kiosk punch screen when no fixed shift is scheduled, while maintaining exact parity with
 * WeeklyBalanceCalculator and DailyWorkTimeCalculator.
 */
final readonly class ContractualClockTargetResolver
{
    public const string NOTE_CONTRACT_FALLBACK = 'Richtwert aus Wochenvertrag (kein Dienstplan)';
    public const string NOTE_EXTRA_DAY_OVERTIME = 'Zusatztag - Wochensoll erreicht (volle Mehrzeit)';
    public const string NOTE_FACILITY_FREE_DAY = 'Feiertag / Frei - zusaetzliche Zeit zaehlt als Mehrzeit';
    public const string NOTE_CUSTOM_FIXED_FREE_DAY = 'Freier Wochentag (Vertrag) - zusaetzliche Zeit zaehlt als Mehrzeit';
    public const string NOTE_SECONDED_OUT = 'Abgeordnet - zusaetzliche Zeit zaehlt als Mehrzeit';

    /**
     * @param array<int, DayEntryRecord> $publishedDayEntries    Keyed by ISO weekday 1..7
     * @param array<int, string>         $facilityDayNotices     Keyed by ISO weekday 1..7
     * @param array<int, int>            $trackedNetMinutesByDay Keyed by ISO weekday 1..7 (checked-out records only)
     * @param array<int, int>            $plannedNetMinutesByDay Keyed by ISO weekday 1..7 (published work shifts only)
     */
    public function resolve(
        StaffMemberRecord $staff,
        ResolvedWeekContract $resolvedWeek,
        int $activeDayOfWeek,
        string $isoWeekLabel,
        bool $hasPlannedShiftToday,
        bool $isFlextimeDay,
        AbsenceCodeCatalog $catalog,
        array $publishedDayEntries = [],
        array $facilityDayNotices = [],
        array $trackedNetMinutesByDay = [],
        array $plannedNetMinutesByDay = [],
        int $currentDayCreditedNetMinutes = 0,
        bool $hasCurrentDayPunch = false,
        ?int $weeklyWorkDaysOverride = null,
        bool $isSecondedOutToday = false,
        int $plannedShiftTargetNetMinutes = 0,
    ): ContractualClockTargetResult {
        if ($activeDayOfWeek < 1 || $activeDayOfWeek > 7) {
            throw new \InvalidArgumentException(sprintf('Active day of week must be between 1 and 7, got %d.', $activeDayOfWeek));
        }

        // Step B: Weekly target & effective workdays with exact WeeklyBalanceCalculator parity
        $targetReductionDays = 0;
        for ($d = 1; $d <= WeeklyCalculationInput::WORKDAYS_PER_WEEK; ++$d) {
            if (!($resolvedWeek->dailyActive[$d] ?? false)) {
                continue;
            }
            $entry = $publishedDayEntries[$d] ?? null;
            if ($catalog->reducesWeeklyWorkDays($entry?->dayNote)) {
                ++$targetReductionDays;
            }
        }

        $baseWorkdays = $weeklyWorkDaysOverride ?? $resolvedWeek->baseWeeklyWorkDays;
        $effectiveWeeklyWorkdays = max(0, min($baseWorkdays, WeeklyCalculationInput::WORKDAYS_PER_WEEK - $targetReductionDays));

        /** @var array<int, int> $dayTargets */
        $dayTargets = [];
        $customTargetMinutesSum = 0;
        $evenActiveWeekdayCount = 0;
        $evenWeeklyHoursSum = 0.0;
        $evenDailyTargetsSum = 0;
        $evenMaxPhaseHours = 0.0;

        for ($d = 1; $d <= 7; ++$d) {
            $isActive = $resolvedWeek->dailyActive[$d] ?? false;
            $contract = $resolvedWeek->dailyContracts[$d] ?? $resolvedWeek->primaryContract();
            $entry = $publishedDayEntries[$d] ?? null;
            $isWeekend = $d > WeeklyCalculationInput::WORKDAYS_PER_WEEK;
            $customMinutes = ($contract->distributionMode === DailyDistributionMode::CustomFixed && $entry?->weeklyHoursOverride === null)
                ? ($resolvedWeek->dailyTargetNetMinutes[$d] ?? 0)
                : null;
            $isCustomWeekendTarget = $isWeekend && $customMinutes !== null && $customMinutes > 0;

            if (!$isActive || ($isWeekend && !$isCustomWeekendTarget)) {
                $dayTarget = 0;
            } elseif ($customMinutes !== null) {
                $dayTarget = $customMinutes;
                $customTargetMinutesSum += $dayTarget;
            } else {
                $dayWeeklyHours = ($entry !== null && $entry->weeklyHoursOverride !== null)
                    ? $entry->weeklyHoursOverride
                    : $contract->weeklyHours;
                $dayBaseWorkdays = $weeklyWorkDaysOverride ?? $contract->weeklyWorkDays;
                $dayEffectiveWorkdays = max(0, min($dayBaseWorkdays, WeeklyCalculationInput::WORKDAYS_PER_WEEK - $targetReductionDays));
                $dayTarget = $dayEffectiveWorkdays > 0
                    ? Minutes::fromDecimalHours($dayWeeklyHours / $dayEffectiveWorkdays)->value
                    : 0;
                ++$evenActiveWeekdayCount;
                $evenWeeklyHoursSum += $dayWeeklyHours;
                $evenDailyTargetsSum += $dayTarget;
                $evenMaxPhaseHours = max($evenMaxPhaseHours, $dayWeeklyHours);
            }

            $dayTargets[$d] = $dayTarget;
        }

        $evenTargetMinutes = match (true) {
            $evenActiveWeekdayCount === WeeklyCalculationInput::WORKDAYS_PER_WEEK => Minutes::fromDecimalHours(
                $evenWeeklyHoursSum / WeeklyCalculationInput::WORKDAYS_PER_WEEK,
            )->value,
            $evenActiveWeekdayCount > 0 => min(
                $evenDailyTargetsSum,
                Minutes::fromDecimalHours($evenMaxPhaseHours)->value,
            ),
            default => 0,
        };
        $weeklyTargetMinutes = $customTargetMinutesSum + $evenTargetMinutes;

        // Analyze other days (d !== activeDayOfWeek) for extra-day / pool / weekly target checks,
        // and accumulate actual/credited progress for WeeklyClockProgressView.
        $otherCountedWorkdays = 0;
        $otherDaysCommittedNetMinutes = 0;
        /** @var list<?int> $otherDayPoolDurations */
        $otherDayPoolDurations = [];

        $otherDaysCreditedNetMinutes = 0;
        $workedDaysCount = 0;

        for ($d = 1; $d <= 7; ++$d) {
            if (!($resolvedWeek->dailyActive[$d] ?? false)) {
                continue;
            }

            $entry = $publishedDayEntries[$d] ?? null;
            $note = $entry?->dayNote;
            $facilityInfo = $facilityDayNotices[$d] ?? null;
            $isFacilityFree = $catalog->isFacilityFreeDay($facilityInfo);
            $absenceCategory = $catalog->classify($note);
            $dayTarget = $dayTargets[$d];
            $isExternalWorkDay = $staff->nonFacilityDayRule !== null && $staff->nonFacilityDayRule->matchesDayNote($note);
            $externalDuration = ($staff->nonFacilityDayRule !== null && $staff->nonFacilityDayRule->externalWorkHours !== null)
                ? Minutes::fromDecimalHours($staff->nonFacilityDayRule->externalWorkHours)->value
                : $dayTarget;
            $partialPaidMinutes = ($absenceCategory !== null && $absenceCategory->isPartialPaid())
                ? Minutes::fromInt($dayTarget)->multiply($catalog->paidAbsenceFraction($note) ?? $absenceCategory->paidFactor())->value
                : 0;

            if ($d === $activeDayOfWeek) {
                $todayBaseCredit = 0;
                $todayCountsAsFullCreditedDay = false;

                if ($isFacilityFree) {
                    $todayBaseCredit = $dayTarget;
                    $todayCountsAsFullCreditedDay = $d <= WeeklyCalculationInput::WORKDAYS_PER_WEEK && $dayTarget > 0;
                } elseif ($absenceCategory === AbsenceCategory::FullPaid) {
                    if (!$hasCurrentDayPunch || $catalog->addsWorkedTimeOnPaidNeutralDay($note)) {
                        $todayBaseCredit = $dayTarget;
                    }
                    $todayCountsAsFullCreditedDay = $dayTarget > 0;
                } elseif ($partialPaidMinutes > 0) {
                    $todayBaseCredit = $partialPaidMinutes;
                } elseif ($isExternalWorkDay && !$hasCurrentDayPunch) {
                    $todayBaseCredit = $externalDuration;
                    $todayCountsAsFullCreditedDay = $externalDuration > 0;
                } elseif (
                    !$hasCurrentDayPunch
                    && $absenceCategory === AbsenceCategory::InfoOnly
                    && $catalog->isWorkLikeInfoNote($note)
                    && $dayTarget > 0
                ) {
                    $todayBaseCredit = $dayTarget;
                    $todayCountsAsFullCreditedDay = true;
                }

                $otherDaysCreditedNetMinutes += $todayBaseCredit;
                if ($hasCurrentDayPunch || $todayCountsAsFullCreditedDay) {
                    ++$workedDaysCount;
                }

                continue;
            }

            $hasTracked = isset($trackedNetMinutesByDay[$d]);
            $trackedNet = max(0, $trackedNetMinutesByDay[$d] ?? 0);
            $hasPlanned = isset($plannedNetMinutesByDay[$d]) && $plannedNetMinutesByDay[$d] > 0;
            $plannedNet = max(0, $plannedNetMinutesByDay[$d] ?? 0);

            // 1. Committed workdays & minutes across the whole week (excluding today)
            if ($hasTracked) {
                ++$otherCountedWorkdays;
                $committedNet = $trackedNet;
                if ($isFacilityFree) {
                    $committedNet += $dayTarget;
                } elseif ($partialPaidMinutes > 0) {
                    $committedNet += $partialPaidMinutes;
                }
                $otherDaysCommittedNetMinutes += $committedNet;
                $otherDayPoolDurations[] = $trackedNet;
            } elseif ($hasPlanned) {
                ++$otherCountedWorkdays;
                if ($isFacilityFree) {
                    $committedNet = $dayTarget;
                } elseif ($absenceCategory === AbsenceCategory::FullPaid) {
                    $committedNet = $catalog->addsWorkedTimeOnPaidNeutralDay($note)
                        ? ($dayTarget + $plannedNet)
                        : $dayTarget;
                } elseif ($partialPaidMinutes > 0) {
                    $committedNet = $partialPaidMinutes + $plannedNet;
                } else {
                    $committedNet = $plannedNet;
                }
                $otherDaysCommittedNetMinutes += $committedNet;
                $otherDayPoolDurations[] = $plannedNet;
            } elseif ($d <= WeeklyCalculationInput::WORKDAYS_PER_WEEK && $isFacilityFree) {
                ++$otherCountedWorkdays;
                $otherDaysCommittedNetMinutes += $dayTarget;
                $otherDayPoolDurations[] = null;
            } elseif ($isExternalWorkDay && !$isFacilityFree && $absenceCategory !== AbsenceCategory::FullPaid) {
                ++$otherCountedWorkdays;
                $otherDaysCommittedNetMinutes += $externalDuration;
                $otherDayPoolDurations[] = $externalDuration;
            } elseif (
                $dayTarget > 0
                && (
                    $catalog->isTrueFullDayAbsence($note)
                    || $absenceCategory === AbsenceCategory::FullPaid
                    || ($absenceCategory === AbsenceCategory::InfoOnly && $catalog->isWorkLikeInfoNote($note))
                )
            ) {
                ++$otherCountedWorkdays;
                $otherDaysCommittedNetMinutes += $dayTarget;
                $otherDayPoolDurations[] = null;
            } elseif ($partialPaidMinutes > 0) {
                $otherDaysCommittedNetMinutes += $partialPaidMinutes;
            }

            // 2. Weekly progress summary (actual/credited only - NEVER future unpunched shifts)
            if ($hasTracked) {
                $credited = $trackedNet;
                if ($isFacilityFree) {
                    $credited += $dayTarget;
                } elseif ($partialPaidMinutes > 0) {
                    $credited += $partialPaidMinutes;
                }
                $otherDaysCreditedNetMinutes += $credited;
                ++$workedDaysCount;
            } elseif ($d < $activeDayOfWeek) {
                if ($d <= WeeklyCalculationInput::WORKDAYS_PER_WEEK && $isFacilityFree) {
                    $otherDaysCreditedNetMinutes += $dayTarget;
                    if ($dayTarget > 0) {
                        ++$workedDaysCount;
                    }
                } elseif ($isExternalWorkDay && $absenceCategory !== AbsenceCategory::FullPaid) {
                    $otherDaysCreditedNetMinutes += $externalDuration;
                    if ($externalDuration > 0) {
                        ++$workedDaysCount;
                    }
                } elseif (
                    $dayTarget > 0
                    && (
                        $absenceCategory === AbsenceCategory::FullPaid
                        || ($absenceCategory === AbsenceCategory::InfoOnly && $catalog->isWorkLikeInfoNote($note))
                    )
                ) {
                    $otherDaysCreditedNetMinutes += $dayTarget;
                    ++$workedDaysCount;
                } elseif ($partialPaidMinutes > 0) {
                    $otherDaysCreditedNetMinutes += $partialPaidMinutes;
                }
            }
        }

        // Step A & C: Resolve today's target source & daily target minutes
        [$targetSource, $dailyTargetNetMinutes, $targetSourceNote] = $this->resolveTodayTarget(
            resolvedWeek: $resolvedWeek,
            activeDayOfWeek: $activeDayOfWeek,
            hasPlannedShiftToday: $hasPlannedShiftToday,
            plannedShiftTargetNetMinutes: $plannedShiftTargetNetMinutes,
            isFlextimeDay: $isFlextimeDay,
            isSecondedOutToday: $isSecondedOutToday,
            catalog: $catalog,
            todayEntry: $publishedDayEntries[$activeDayOfWeek] ?? null,
            todayFacilityNotice: $facilityDayNotices[$activeDayOfWeek] ?? null,
            dayTargets: $dayTargets,
            effectiveWeeklyWorkdays: $effectiveWeeklyWorkdays,
            weeklyTargetMinutes: $weeklyTargetMinutes,
            otherCountedWorkdays: $otherCountedWorkdays,
            otherDaysCommittedNetMinutes: $otherDaysCommittedNetMinutes,
            otherDayPoolDurations: $otherDayPoolDurations,
            weeklyWorkDaysOverride: $weeklyWorkDaysOverride,
            targetReductionDays: $targetReductionDays,
        );

        $safeCurrentCredited = max(0, $currentDayCreditedNetMinutes);
        $workedMinutesThisWeek = $otherDaysCreditedNetMinutes + $safeCurrentCredited;

        $weeklyProgress = new WeeklyClockProgressView(
            isoWeekLabel: $isoWeekLabel,
            workedMinutesThisWeek: $workedMinutesThisWeek,
            weeklyTargetMinutes: $weeklyTargetMinutes,
            weeklyBalanceMinutes: $workedMinutesThisWeek - $weeklyTargetMinutes,
            workedDaysCount: $workedDaysCount,
            contractWorkdays: $effectiveWeeklyWorkdays,
            targetSource: $targetSource,
            otherDaysCreditedNetMinutes: $otherDaysCreditedNetMinutes,
        );

        return new ContractualClockTargetResult(
            targetSource: $targetSource,
            dailyTargetNetMinutes: $dailyTargetNetMinutes,
            targetSourceNote: $targetSourceNote,
            weeklyProgress: $weeklyProgress,
        );
    }

    /**
     * @param array<int, int> $dayTargets
     * @param list<?int>      $otherDayPoolDurations
     *
     * @return array{0: ClockTargetSource, 1: int, 2: ?string}
     */
    private function resolveTodayTarget(
        ResolvedWeekContract $resolvedWeek,
        int $activeDayOfWeek,
        bool $hasPlannedShiftToday,
        int $plannedShiftTargetNetMinutes,
        bool $isFlextimeDay,
        bool $isSecondedOutToday,
        AbsenceCodeCatalog $catalog,
        ?DayEntryRecord $todayEntry,
        ?string $todayFacilityNotice,
        array $dayTargets,
        int $effectiveWeeklyWorkdays,
        int $weeklyTargetMinutes,
        int $otherCountedWorkdays,
        int $otherDaysCommittedNetMinutes,
        array $otherDayPoolDurations,
        ?int $weeklyWorkDaysOverride,
        int $targetReductionDays,
    ): array {
        // Priority 1: Planned shift today
        if ($hasPlannedShiftToday) {
            return [ClockTargetSource::PlannedShift, max(0, $plannedShiftTargetNetMinutes), null];
        }

        // Priority 2: Flextime day today
        if ($isFlextimeDay) {
            return [ClockTargetSource::Flextime, max(0, $dayTargets[$activeDayOfWeek] ?? 0), null];
        }

        // Priority 3: Non-employed / inactive / outgoing-seconded day
        if (!($resolvedWeek->dailyActive[$activeDayOfWeek] ?? false)) {
            $reason = $resolvedWeek->dailyInactiveReason[$activeDayOfWeek] ?? 'Inaktiv';

            return [
                ClockTargetSource::FreeDay,
                0,
                sprintf('%s - zusaetzliche Zeit zaehlt als Mehrzeit', $reason),
            ];
        }

        if ($isSecondedOutToday) {
            return [ClockTargetSource::FreeDay, 0, self::NOTE_SECONDED_OUT];
        }

        // Priority 4: Facility-free day (holiday/closing) or full-day absence / Frei / Ueberstunden
        if ($catalog->isFacilityFreeDay($todayFacilityNotice)) {
            return [ClockTargetSource::FreeDay, 0, self::NOTE_FACILITY_FREE_DAY];
        }

        $todayNote = $todayEntry?->dayNote;
        $todayCategory = $catalog->classify($todayNote);
        if (
            $catalog->isTrueFullDayAbsence($todayNote)
            || $todayCategory === AbsenceCategory::NonWorkingDayTargetReduction
            || $todayCategory === AbsenceCategory::UnpaidNoTargetReduction
        ) {
            $label = $catalog->expandLabel($todayNote);
            $noteText = $label !== ''
                ? sprintf('%s - zusaetzliche Zeit zaehlt als Mehrzeit', $label)
                : self::NOTE_FACILITY_FREE_DAY;

            return [ClockTargetSource::FreeDay, 0, $noteText];
        }

        // Priority 5: Active unscheduled workday -> Contractual fallback by DailyDistributionMode
        $dayContract = $resolvedWeek->dailyContracts[$activeDayOfWeek] ?? $resolvedWeek->primaryContract();
        $mode = $dayContract->distributionMode;

        if ($mode === DailyDistributionMode::CustomFixed && $todayEntry?->weeklyHoursOverride === null) {
            $fixedTarget = $resolvedWeek->dailyTargetNetMinutes[$activeDayOfWeek] ?? 0;
            if ($fixedTarget <= 0) {
                return [ClockTargetSource::FreeDay, 0, self::NOTE_CUSTOM_FIXED_FREE_DAY];
            }

            if ($weeklyTargetMinutes > 0 && $otherDaysCommittedNetMinutes >= $weeklyTargetMinutes) {
                return [ClockTargetSource::ExtraDayOvertime, 0, self::NOTE_EXTRA_DAY_OVERTIME];
            }

            return [ClockTargetSource::ContractFallback, $fixedTarget, self::NOTE_CONTRACT_FALLBACK];
        }

        if ($mode === DailyDistributionMode::CustomFlexiblePool && $dayContract->flexibleDailyHourPool !== []) {
            return $this->resolveFlexiblePoolTarget(
                dayContract: $dayContract,
                effectiveWeeklyWorkdays: $effectiveWeeklyWorkdays,
                weeklyTargetMinutes: $weeklyTargetMinutes,
                otherCountedWorkdays: $otherCountedWorkdays,
                otherDaysCommittedNetMinutes: $otherDaysCommittedNetMinutes,
                otherDayPoolDurations: $otherDayPoolDurations,
            );
        }

        // Even (and defensive fallback when CustomFlexiblePool has an empty pool)
        $isExtraDay = ($effectiveWeeklyWorkdays > 0 && $otherCountedWorkdays >= $effectiveWeeklyWorkdays)
            || ($weeklyTargetMinutes > 0 && $otherDaysCommittedNetMinutes >= $weeklyTargetMinutes);
        if ($isExtraDay) {
            return [ClockTargetSource::ExtraDayOvertime, 0, self::NOTE_EXTRA_DAY_OVERTIME];
        }

        $dayWeeklyHours = ($todayEntry !== null && $todayEntry->weeklyHoursOverride !== null)
            ? $todayEntry->weeklyHoursOverride
            : $dayContract->weeklyHours;
        $dayBaseWorkdays = $weeklyWorkDaysOverride ?? $dayContract->weeklyWorkDays;
        $dayEffectiveWorkdays = max(0, min($dayBaseWorkdays, WeeklyCalculationInput::WORKDAYS_PER_WEEK - $targetReductionDays));
        $standardDailyTarget = $dayEffectiveWorkdays > 0
            ? Minutes::fromDecimalHours($dayWeeklyHours / $dayEffectiveWorkdays)->value
            : 0;

        if ($standardDailyTarget <= 0) {
            return [ClockTargetSource::FreeDay, 0, self::NOTE_CUSTOM_FIXED_FREE_DAY];
        }

        return [ClockTargetSource::ContractFallback, $standardDailyTarget, self::NOTE_CONTRACT_FALLBACK];
    }

    /**
     * @param list<?int> $otherDayPoolDurations
     *
     * @return array{0: ClockTargetSource, 1: int, 2: ?string}
     */
    private function resolveFlexiblePoolTarget(
        ResolvedContract $dayContract,
        int $effectiveWeeklyWorkdays,
        int $weeklyTargetMinutes,
        int $otherCountedWorkdays,
        int $otherDaysCommittedNetMinutes,
        array $otherDayPoolDurations,
    ): array {
        /** @var list<int> $remainingPool */
        $remainingPool = [];
        foreach ($dayContract->flexibleDailyHourPool as $hours) {
            $minutes = Minutes::fromDecimalHours($hours)->value;
            if ($minutes > 0) {
                $remainingPool[] = $minutes;
            }
        }
        rsort($remainingPool);

        if ($remainingPool === []) {
            $isExtraDay = ($effectiveWeeklyWorkdays > 0 && $otherCountedWorkdays >= $effectiveWeeklyWorkdays)
                || ($weeklyTargetMinutes > 0 && $otherDaysCommittedNetMinutes >= $weeklyTargetMinutes);
            if ($isExtraDay) {
                return [ClockTargetSource::ExtraDayOvertime, 0, self::NOTE_EXTRA_DAY_OVERTIME];
            }

            $fallbackTarget = $effectiveWeeklyWorkdays > 0
                ? Minutes::fromDecimalHours($dayContract->weeklyHours / $effectiveWeeklyWorkdays)->value
                : 0;

            return $fallbackTarget > 0
                ? [ClockTargetSource::ContractFallback, $fallbackTarget, self::NOTE_CONTRACT_FALLBACK]
                : [ClockTargetSource::FreeDay, 0, self::NOTE_CUSTOM_FIXED_FREE_DAY];
        }

        foreach ($otherDayPoolDurations as $knownDuration) {
            if ($remainingPool === []) {
                break;
            }

            if ($knownDuration === null) {
                // Unspecified duration (holiday / full-day absence): consume largest open pool slot
                array_shift($remainingPool);
                continue;
            }

            $bestIndex = 0;
            $bestDiff = abs($remainingPool[0] - $knownDuration);
            foreach ($remainingPool as $idx => $slot) {
                $diff = abs($slot - $knownDuration);
                if ($diff < $bestDiff) {
                    $bestDiff = $diff;
                    $bestIndex = $idx;
                }
            }
            array_splice($remainingPool, $bestIndex, 1);
        }

        $isExtraDay = $remainingPool === []
            || ($effectiveWeeklyWorkdays > 0 && $otherCountedWorkdays >= $effectiveWeeklyWorkdays)
            || ($weeklyTargetMinutes > 0 && $otherDaysCommittedNetMinutes >= $weeklyTargetMinutes);

        if ($isExtraDay) {
            return [ClockTargetSource::ExtraDayOvertime, 0, self::NOTE_EXTRA_DAY_OVERTIME];
        }

        return [ClockTargetSource::ContractFallback, $remainingPool[0], self::NOTE_CONTRACT_FALLBACK];
    }
}
