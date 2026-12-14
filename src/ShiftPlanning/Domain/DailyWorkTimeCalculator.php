<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;

final readonly class DailyWorkTimeCalculator
{
    public function __construct(
        private AbsenceCodeCatalog $catalog = new AbsenceCodeCatalog(),
        private BreakCalculator $breakCalculator = new BreakCalculator(),
    ) {
    }

    public function calculate(
        DailyShiftEntry $entry,
        Minutes $dailyTarget,
        bool $isYouth,
        BreakCalculationMode $breakMode,
    ): DailyWorkTimeResult {
        if ($entry->isInactiveDay) {
            return new DailyWorkTimeResult(
                workedTime: Minutes::zero(),
                grossTime: Minutes::zero(),
                automaticBreakTime: Minutes::zero(),
                breakTime: Minutes::zero(),
                manualCorrectionTime: Minutes::zero(),
                netTime: Minutes::zero(),
                absenceCategory: null,
            );
        }

        $effectiveFirstBlock = $entry->effectiveFirstBlock();
        $effectiveSecondBlock = $entry->effectiveSecondBlock();
        $effectiveBreakCorrection = $entry->effectiveBreakCorrection();

        $firstDuration = ($effectiveFirstBlock !== null && $effectiveFirstBlock->isValid())
            ? $effectiveFirstBlock->duration()
            : Minutes::zero();

        $secondDuration = ($effectiveSecondBlock !== null && $effectiveSecondBlock->isValid())
            ? $effectiveSecondBlock->duration()
            : Minutes::zero();

        $workedTime = $firstDuration->add($secondDuration);

        $isFacilityFree = $this->catalog->isFacilityFreeDay($entry->facilityDayInfo);
        $absenceCategory = $this->catalog->classify($entry->note);

        $decimalCorrection = Minutes::fromDecimalHours($entry->manualOvertimeCorrectionDecimalHours);
        $manualCorrection = $decimalCorrection->add($entry->manualOvertimeCorrectionTime);

        if (
            $entry->isExternalWorkDay
            && !$workedTime->isPositive()
            && !$isFacilityFree
            && $absenceCategory !== AbsenceCategory::FullPaid
        ) {
            $grossTime = $entry->externalWorkDayDuration ?? $dailyTarget;
            $automaticBreak = Minutes::zero();
            $totalBreak = Minutes::zero()->max($effectiveBreakCorrection);
            $netTime = $grossTime->subtract($totalBreak)->add($manualCorrection);

            return new DailyWorkTimeResult(
                workedTime: $workedTime,
                grossTime: $grossTime,
                automaticBreakTime: $automaticBreak,
                breakTime: $totalBreak,
                manualCorrectionTime: $manualCorrection,
                netTime: $netTime,
                absenceCategory: $absenceCategory,
            );
        }

        $grossTime = $this->resolveGrossTime($isFacilityFree, $absenceCategory, $dailyTarget, $workedTime);

        $breakResult = $this->breakCalculator->calculate(
            firstBlock: $effectiveFirstBlock,
            secondBlock: $effectiveSecondBlock,
            isYouth: $isYouth,
            mode: $breakMode,
            note: $entry->note,
            facilityDayInfo: $entry->facilityDayInfo,
            manualCorrection: $effectiveBreakCorrection,
        );

        $netTime = $grossTime
            ->subtract($breakResult->totalBreak)
            ->add($manualCorrection);

        return new DailyWorkTimeResult(
            workedTime: $workedTime,
            grossTime: $grossTime,
            automaticBreakTime: $breakResult->automaticBreak,
            breakTime: $breakResult->totalBreak,
            manualCorrectionTime: $manualCorrection,
            netTime: $netTime,
            absenceCategory: $absenceCategory,
        );
    }

    private function resolveGrossTime(
        bool $isFacilityFree,
        ?AbsenceCategory $absenceCategory,
        Minutes $dailyTarget,
        Minutes $workedTime,
    ): Minutes {
        // Prioritaet 1: Einrichtungsweiter freier Tag / Feiertag
        if ($isFacilityFree) {
            return $dailyTarget;
        }

        // Prioritaet 2: Voll bezahlte Abwesenheit (Listen!C:C)
        if ($absenceCategory === AbsenceCategory::FullPaid) {
            return $dailyTarget;
        }

        // Prioritaet 3-5: Anteilige bezahlte Abwesenheit (25 %, 50 %, 75 %) + gearbeitete Zeit
        if ($absenceCategory !== null && $absenceCategory->isPartialPaid()) {
            return $dailyTarget
                ->multiply($absenceCategory->paidFactor())
                ->add($workedTime);
        }

        // Prioritaet 6: 0-Stunden-Codes (mit oder ohne Soll-Reduktion)
        if (
            $absenceCategory === AbsenceCategory::UnpaidNoTargetReduction
            || $absenceCategory === AbsenceCategory::NonWorkingDayTargetReduction
        ) {
            return Minutes::zero();
        }

        // Prioritaet 7: Regulaere Arbeitszeit (Block 1 + Block 2)
        return $workedTime;
    }
}
