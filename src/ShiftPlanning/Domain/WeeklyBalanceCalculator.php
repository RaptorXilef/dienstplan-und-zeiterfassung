<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\ScheduleCodeCatalog;

final readonly class WeeklyBalanceCalculator
{
    private AbsenceCodeCatalog $catalog;
    private DailyWorkTimeCalculator $dailyCalculator;
    private BreakCalculator $breakCalculator;

    public function __construct(
        ?AbsenceCodeCatalog $catalog = null,
        ?DailyWorkTimeCalculator $dailyCalculator = null,
        ?ScheduleCodeCatalog $customCatalog = null,
    ) {
        $resolvedCatalog = $customCatalog !== null
            ? new AbsenceCodeCatalog($customCatalog)
            : ($catalog ?? new AbsenceCodeCatalog());
        $this->catalog = $resolvedCatalog;
        $this->breakCalculator = new BreakCalculator($resolvedCatalog);
        $this->dailyCalculator = $dailyCalculator ?? new DailyWorkTimeCalculator($resolvedCatalog, $this->breakCalculator);
    }

    public function calculate(
        WeeklyCalculationInput $input,
        ?ScheduleCodeCatalog $customCatalog = null,
    ): WeeklyBalanceResult {
        $activeCatalog = $customCatalog !== null
            ? new AbsenceCodeCatalog($customCatalog)
            : $this->catalog;
        $activeBreakCalculator = $customCatalog !== null
            ? new BreakCalculator($activeCatalog)
            : $this->breakCalculator;
        $activeDailyCalculator = $customCatalog !== null
            ? new DailyWorkTimeCalculator($activeCatalog, $activeBreakCalculator)
            : $this->dailyCalculator;

        $isEmptyWeek = true;
        $anyActiveDay = false;
        $targetReductionDays = 0;

        foreach ($input->days as $index => $day) {
            if ($day->isInactiveDay) {
                continue;
            }

            $anyActiveDay = true;
            if ($day->hasAnyEntry($activeCatalog)) {
                $isEmptyWeek = false;
            }

            // Target-reduction notes (e.g. "Frei") only affect Mo-Fr contract workdays, never Sat/Sun.
            if ($index < WeeklyCalculationInput::WORKDAYS_PER_WEEK && $activeCatalog->reducesWeeklyWorkDays($day->note)) {
                ++$targetReductionDays;
            }
        }

        $effectiveWorkdays = max(0, min($input->baseWorkdays, WeeklyCalculationInput::WORKDAYS_PER_WEEK - $targetReductionDays));

        /** @var list<Minutes> $dailyTargets */
        $dailyTargets = [];
        /** @var list<DailyWorkTimeResult> $dailyResults */
        $dailyResults = [];

        $customTargetMinutesSum = 0;
        $evenActiveWeekdayCount = 0;
        $evenWeeklyHoursSum = 0.0;
        $evenDailyTargetsSum = 0;
        $evenMaxPhaseHours = 0.0;
        $weeklyActual = Minutes::zero();

        $vacationUsed = 0.0;
        $azvUsed = 0.0;
        $regenerationUsed = 0.0;

        $buCount = 0;
        $kCount = 0;
        $kkCount = 0;
        $kaCount = 0;
        $koCount = 0;

        foreach ($input->days as $index => $day) {
            $isWeekendDay = $index >= WeeklyCalculationInput::WORKDAYS_PER_WEEK;
            $isCustomWeekendTarget = $isWeekendDay
                && $day->customDailyTarget !== null
                && $day->customDailyTarget->isPositive();

            if ($day->isInactiveDay || ($isWeekendDay && !$isCustomWeekendTarget)) {
                // Weekend days (Sat/Sun) never inflate a Mo-Fr employee's contract target (Soll = 0)
                // unless explicitly configured in a CustomFixed weekday profile.
                $dailyTarget = Minutes::zero();
            } elseif ($day->customDailyTarget !== null) {
                $dailyTarget = $day->customDailyTarget;
                $customTargetMinutesSum += $dailyTarget->value;
            } else {
                $dayWeeklyHours = $day->overrideWeeklyTargetHours ?? $day->phaseWeeklyHours ?? $input->contractWeeklyHours;
                $dayBaseWorkdays = $day->phaseWeeklyWorkDays ?? $input->baseWorkdays;
                $dayEffectiveWorkdays = max(0, min($dayBaseWorkdays, WeeklyCalculationInput::WORKDAYS_PER_WEEK - $targetReductionDays));
                $dailyTarget = $dayEffectiveWorkdays > 0
                    ? Minutes::fromDecimalHours($dayWeeklyHours / $dayEffectiveWorkdays)
                    : Minutes::zero();
                ++$evenActiveWeekdayCount;
                $evenWeeklyHoursSum += $dayWeeklyHours;
                $evenDailyTargetsSum += $dailyTarget->value;
                $evenMaxPhaseHours = max($evenMaxPhaseHours, $dayWeeklyHours);
            }

            $dailyTargets[] = $dailyTarget;

            $dayIsYouth = $day->isYouthOverride ?? $input->isYouth;
            $dayResult = $activeDailyCalculator->calculate(
                entry: $day,
                dailyTarget: $dailyTarget,
                isYouth: $dayIsYouth,
                breakMode: $input->breakMode,
            );

            $dailyResults[] = $dayResult;
            $weeklyActual = $weeklyActual->add($dayResult->netTime);

            $isNonTargetWeekend = $isWeekendDay && !$isCustomWeekendTarget;
            if ($day->isInactiveDay || $isNonTargetWeekend || $activeCatalog->isFacilityFreeDay($day->facilityDayInfo)) {
                continue;
            }

            $accountType = $activeCatalog->rollingAccountType($day->note);
            if ($accountType !== null && $dayResult->absenceCategory !== null) {
                $effectiveWorkedForDeduction = $this->resolveNetWorkedForFullPaidDeduction(
                    entry: $day,
                    dayResult: $dayResult,
                    isYouth: $dayIsYouth,
                    breakMode: $input->breakMode,
                    breakCalculator: $activeBreakCalculator,
                );
                $customDeduction = $activeCatalog->rollingAccountDeductionOverride(
                    $day->note,
                    $dailyTarget,
                    $effectiveWorkedForDeduction,
                );
                $deduction = $customDeduction ?? $this->calculateAccountDeduction(
                    $dayResult->absenceCategory,
                    $dailyTarget,
                    $effectiveWorkedForDeduction,
                );

                match ($accountType) {
                    RollingAccountType::Vacation => $vacationUsed += $deduction,
                    RollingAccountType::Azv => $azvUsed += $deduction,
                    RollingAccountType::Regeneration => $regenerationUsed += $deduction,
                };
            }

            $counterType = $activeCatalog->annualCounterType($day->note);
            if ($counterType !== null) {
                $increment = $activeCatalog->annualCounterIncrement($day->note);
                if ($increment > 0) {
                    match ($counterType) {
                        AnnualCounterType::Bildungsurlaub => $buCount += $increment,
                        AnnualCounterType::Krank => $kCount += $increment,
                        AnnualCounterType::Kindkrank => $kkCount += $increment,
                        AnnualCounterType::KrankMitAttest => $kaCount += $increment,
                        AnnualCounterType::Karenztag => $koCount += $increment,
                    };
                }
            }
        }

        if (!$anyActiveDay || $isEmptyWeek) {
            $weeklyTarget = Minutes::zero();
        } else {
            $evenTargetMinutes = 0;
            if ($evenActiveWeekdayCount === WeeklyCalculationInput::WORKDAYS_PER_WEEK) {
                $evenTargetMinutes = Minutes::fromDecimalHours(
                    $evenWeeklyHoursSum / WeeklyCalculationInput::WORKDAYS_PER_WEEK,
                )->value;
            } elseif ($evenActiveWeekdayCount > 0) {
                $evenTargetMinutes = min(
                    $evenDailyTargetsSum,
                    Minutes::fromDecimalHours($evenMaxPhaseHours)->value,
                );
            }

            $weeklyTarget = Minutes::fromInt($customTargetMinutesSum + $evenTargetMinutes);
        }

        $overtimeCredit = Minutes::fromInt($input->overtimeCreditMinutes);
        $weeklyDelta = $weeklyActual->subtract($weeklyTarget)->add($overtimeCredit);
        $newOvertimeBalance = $input->previousOvertimeBalance->add($weeklyDelta);

        $newAccounts = $input->previousAccounts->deduct(
            vacationUsed: $vacationUsed,
            azvUsed: $azvUsed,
            regenerationUsed: $regenerationUsed,
        );

        $weeklyCounters = new AnnualCounters(
            bildungsurlaub: $buCount,
            krank: $kCount,
            kindkrank: $kkCount,
            krankMitAttest: $kaCount,
            karenztag: $koCount,
        );

        $newAnnualCounters = $input->previousCounters->add($weeklyCounters);

        return new WeeklyBalanceResult(
            isEmptyWeek: $isEmptyWeek,
            effectiveWorkdays: $effectiveWorkdays,
            dailyTargets: $dailyTargets,
            weeklyTarget: $weeklyTarget,
            weeklyActual: $weeklyActual,
            weeklyDelta: $weeklyDelta,
            newOvertimeBalance: $newOvertimeBalance,
            dailyResults: $dailyResults,
            accounts: $newAccounts,
            annualCounters: $newAnnualCounters,
            weeklyCounters: $weeklyCounters,
            overtimeCredit: $overtimeCredit,
        );
    }

    private function resolveNetWorkedForFullPaidDeduction(
        DailyShiftEntry $entry,
        DailyWorkTimeResult $dayResult,
        bool $isYouth,
        BreakCalculationMode $breakMode,
        BreakCalculator $breakCalculator,
    ): Minutes {
        if ($dayResult->absenceCategory !== AbsenceCategory::FullPaid || !$dayResult->workedTime->isPositive()) {
            return $dayResult->workedTime;
        }

        if ($entry->isTrackedWorkTime && $entry->trackedBreakMinutesOverride !== null) {
            return Minutes::zero()->max(
                $dayResult->workedTime->subtract(Minutes::fromInt(max(0, $entry->trackedBreakMinutesOverride))),
            );
        }

        $tableBreak = $breakCalculator->lookupTableBreak($dayResult->workedTime, $isYouth, $breakMode);

        return Minutes::zero()->max($dayResult->workedTime->subtract($tableBreak));
    }

    private function calculateAccountDeduction(
        AbsenceCategory $category,
        Minutes $dailyTarget,
        Minutes $workedTime,
    ): float {
        if ($category->isPartialPaid()) {
            return $category->paidFactor();
        }

        if ($category !== AbsenceCategory::FullPaid) {
            return 0.0;
        }

        // Sonderregel AJ9/AK9/AL9: Teil-Arbeit an einem vollen Urlaubs-/AZV-/RT-Tag
        if ($workedTime->isPositive()) {
            if (!$dailyTarget->isPositive()) {
                return 0.0;
            }

            return max(0.0, ($dailyTarget->value - $workedTime->value) / $dailyTarget->value);
        }

        return 1.0;
    }
}
