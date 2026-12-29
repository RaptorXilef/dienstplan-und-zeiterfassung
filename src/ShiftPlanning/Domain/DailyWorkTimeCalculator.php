<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\ScheduleCodeCatalog;

final readonly class DailyWorkTimeCalculator
{
    private AbsenceCodeCatalog $catalog;
    private BreakCalculator $breakCalculator;

    public function __construct(
        ?AbsenceCodeCatalog $catalog = null,
        ?BreakCalculator $breakCalculator = null,
        ?ScheduleCodeCatalog $customCatalog = null,
    ) {
        $resolvedCatalog = $customCatalog !== null
            ? new AbsenceCodeCatalog($customCatalog)
            : ($catalog ?? new AbsenceCodeCatalog());
        $this->catalog = $resolvedCatalog;
        $this->breakCalculator = $breakCalculator ?? new BreakCalculator($resolvedCatalog);
    }

    public function calculate(
        DailyShiftEntry $entry,
        Minutes $dailyTarget,
        bool $isYouth,
        BreakCalculationMode $breakMode,
        ?ScheduleCodeCatalog $customCatalog = null,
    ): DailyWorkTimeResult {
        $activeCatalog = $customCatalog !== null
            ? new AbsenceCodeCatalog($customCatalog)
            : $this->catalog;
        $activeBreakCalculator = $customCatalog !== null
            ? new BreakCalculator($activeCatalog)
            : $this->breakCalculator;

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
        $effectiveAdditionalBlocks = $entry->effectiveAdditionalBlocks();
        $effectiveBreakCorrection = $entry->effectiveBreakCorrection();

        if ($entry->isTrackedWorkTime && $entry->trackedGrossMinutesOverride !== null) {
            $workedTime = Minutes::fromInt(max(0, $entry->trackedGrossMinutesOverride));
        } else {
            $workedTime = Minutes::zero();
            foreach ($entry->allEffectiveBlocks() as $block) {
                if ($block->isValid()) {
                    $workedTime = $workedTime->add($block->duration());
                }
            }
        }

        $isFacilityFree = $activeCatalog->isFacilityFreeDay($entry->facilityDayInfo);
        $absenceCategory = $activeCatalog->classify($entry->note);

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

        $grossTime = $this->resolveGrossTime(
            $activeCatalog,
            $isFacilityFree,
            $absenceCategory,
            $entry->note,
            $dailyTarget,
            $workedTime,
            $entry->isTrackedWorkTime,
        );

        if ($entry->isTrackedWorkTime && $entry->trackedBreakMinutesOverride !== null) {
            $automaticBreakTime = Minutes::zero();
            $totalBreakTime = Minutes::zero()->max(
                Minutes::fromInt(max(0, $entry->trackedBreakMinutesOverride))->add($effectiveBreakCorrection),
            );
        } else {
            $breakResult = $activeBreakCalculator->calculate(
                firstBlock: $effectiveFirstBlock,
                secondBlock: $effectiveSecondBlock,
                isYouth: $isYouth,
                mode: $breakMode,
                note: $entry->note,
                facilityDayInfo: $entry->facilityDayInfo,
                manualCorrection: $effectiveBreakCorrection,
                additionalBlocks: $effectiveAdditionalBlocks,
            );
            $automaticBreakTime = $breakResult->automaticBreak;
            $totalBreakTime = $breakResult->totalBreak;
        }

        $netTime = $grossTime
            ->subtract($totalBreakTime)
            ->add($manualCorrection);

        return new DailyWorkTimeResult(
            workedTime: $workedTime,
            grossTime: $grossTime,
            automaticBreakTime: $automaticBreakTime,
            breakTime: $totalBreakTime,
            manualCorrectionTime: $manualCorrection,
            netTime: $netTime,
            absenceCategory: $absenceCategory,
        );
    }

    private function resolveGrossTime(
        AbsenceCodeCatalog $catalog,
        bool $isFacilityFree,
        ?AbsenceCategory $absenceCategory,
        ?string $note,
        Minutes $dailyTarget,
        Minutes $workedTime,
        bool $isTrackedWorkTime = false,
    ): Minutes {
        // Prioritaet 1: Einrichtungsweiter freier Tag / Feiertag
        if ($isFacilityFree) {
            if ($isTrackedWorkTime && $workedTime->isPositive()) {
                return $dailyTarget->add($workedTime);
            }

            return $dailyTarget;
        }

        // Prioritaet 2: Voll bezahlte Abwesenheit / arbeitsaehnliche Volltags-Codes (HO, Fobi, BS)
        if ($absenceCategory === AbsenceCategory::FullPaid) {
            if ($isTrackedWorkTime && $workedTime->isPositive()) {
                return $workedTime;
            }

            if ($catalog->addsWorkedTimeOnPaidNeutralDay($note) && $workedTime->isPositive()) {
                return $dailyTarget->add($workedTime);
            }

            return $dailyTarget;
        }

        // Prioritaet 3-5: Anteilige bezahlte Abwesenheit (25 %, 50 %, 75 % oder eigener Anteil) + gearbeitete Zeit
        if ($absenceCategory !== null && $absenceCategory->isPartialPaid()) {
            $paidFactor = $catalog->paidAbsenceFraction($note) ?? $absenceCategory->paidFactor();

            return $dailyTarget
                ->multiply($paidFactor)
                ->add($workedTime);
        }

        // Prioritaet 6: 0-Stunden-Codes (mit oder ohne Soll-Reduktion)
        if (
            $absenceCategory === AbsenceCategory::UnpaidNoTargetReduction
            || $absenceCategory === AbsenceCategory::NonWorkingDayTargetReduction
        ) {
            if ($isTrackedWorkTime && $workedTime->isPositive()) {
                return $workedTime;
            }

            return Minutes::zero();
        }

        // Prioritaet 7: Unbestempelte arbeitsaehnliche Info-Codes (MPA, IT) ohne Blockzeiten -> voller Vertragstag
        if (
            !$isTrackedWorkTime
            && !$workedTime->isPositive()
            && $absenceCategory === AbsenceCategory::InfoOnly
            && $catalog->isWorkLikeInfoNote($note)
        ) {
            return $dailyTarget;
        }

        // Prioritaet 8: Regulaere Arbeitszeit (Block 1 + Block 2 + Zusatzbloecke)
        return $workedTime;
    }
}
