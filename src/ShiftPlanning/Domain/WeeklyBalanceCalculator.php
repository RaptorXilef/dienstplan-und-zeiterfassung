<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\ScheduleCodeCatalog;

final readonly class WeeklyBalanceCalculator
{
    private AbsenceCodeCatalog $catalog;
    private DailyWorkTimeCalculator $dailyCalculator;

    public function __construct(
        ?AbsenceCodeCatalog $catalog = null,
        ?DailyWorkTimeCalculator $dailyCalculator = null,
        ?ScheduleCodeCatalog $customCatalog = null,
    ) {
        $resolvedCatalog = $customCatalog !== null
            ? new AbsenceCodeCatalog($customCatalog)
            : ($catalog ?? new AbsenceCodeCatalog());
        $this->catalog = $resolvedCatalog;
        $this->dailyCalculator = $dailyCalculator ?? new DailyWorkTimeCalculator($resolvedCatalog);
    }

    public function calculate(
        WeeklyCalculationInput $input,
        ?ScheduleCodeCatalog $customCatalog = null,
    ): WeeklyBalanceResult {
        $activeCatalog = $customCatalog !== null
            ? new AbsenceCodeCatalog($customCatalog)
            : $this->catalog;
        $activeDailyCalculator = $customCatalog !== null
            ? new DailyWorkTimeCalculator($activeCatalog)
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

        $effectiveWorkdays = max(0, $input->baseWorkdays - $targetReductionDays);

        /** @var list<Minutes> $dailyTargets */
        $dailyTargets = [];
        /** @var list<DailyWorkTimeResult> $dailyResults */
        $dailyResults = [];

        $weeklyHoursSum = 0.0;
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

            if ($day->isInactiveDay || $isWeekendDay) {
                // Weekend days (Sat/Sun) never inflate a Mo-Fr employee's contract target (Soll = 0);
                // any net worked hours on Sat/Sun add directly to Ist and build up overtime.
                $dailyTarget = Minutes::zero();
            } else {
                $dayWeeklyHours = $day->overrideWeeklyTargetHours ?? $day->phaseWeeklyHours ?? $input->contractWeeklyHours;
                $weeklyHoursSum += $dayWeeklyHours;

                if ($day->customDailyTarget !== null) {
                    $dailyTarget = $day->customDailyTarget;
                } else {
                    $dailyTarget = $effectiveWorkdays > 0
                        ? Minutes::fromDecimalHours($dayWeeklyHours / $effectiveWorkdays)
                        : Minutes::zero();
                }
            }

            $dailyTargets[] = $dailyTarget;

            $dayResult = $activeDailyCalculator->calculate(
                entry: $day,
                dailyTarget: $dailyTarget,
                isYouth: $day->isYouthOverride ?? $input->isYouth,
                breakMode: $input->breakMode,
            );

            $dailyResults[] = $dayResult;
            $weeklyActual = $weeklyActual->add($dayResult->netTime);

            if ($day->isInactiveDay || $isWeekendDay) {
                continue;
            }

            $accountType = $activeCatalog->rollingAccountType($day->note);
            if ($accountType !== null && $dayResult->absenceCategory !== null) {
                $customDeduction = $activeCatalog->rollingAccountDeductionOverride(
                    $day->note,
                    $dailyTarget,
                    $dayResult->workedTime,
                );
                $deduction = $customDeduction ?? $this->calculateAccountDeduction(
                    $dayResult->absenceCategory,
                    $dailyTarget,
                    $dayResult->workedTime,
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

        $weeklyTarget = (!$anyActiveDay || $isEmptyWeek)
            ? Minutes::zero()
            : Minutes::fromDecimalHours($weeklyHoursSum / WeeklyCalculationInput::WORKDAYS_PER_WEEK);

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
