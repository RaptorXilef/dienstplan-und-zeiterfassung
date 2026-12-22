<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\SharedKernel\Domain\Minutes;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\BreakCalculator;

final readonly class TrackedWorkTimeCalculator
{
    public const string STATUTORY_BREAK_WARNING_MESSAGE = 'Hinweis nach ArbZG/JArbSchG: Ab mehr als 6 Stunden (Jugendliche: 4,5 Stunden) Arbeitszeit ist gesetzlich eine Pause vorgeschrieben. Die spontane Mehrzeit wurde mit Begruendung dokumentiert.';

    public function __construct(
        private BreakCalculator $breakCalculator = new BreakCalculator(),
    ) {
    }

    /**
     * Calculates billed work time, break grace tolerance, and optional spontaneous overtime without break.
     *
     * Break grace formula:
     * When a statutory minimum break applies (> 0 min) and the raw stamped break exceeds it,
     * the overage (rawStampedBreak - statutoryBreak) is credited by up to breakGracePeriodMinutes,
     * so billedStampedBreak = rawStampedBreak - min(overage, breakGracePeriodMinutes).
     * Billed break never drops below statutoryBreak unless the documented spontaneous no-break exception applies.
     *
     * @param list<TimeInterval> $segments
     * @param list<TimeInterval> $breaks
     */
    public function calculate(
        array $segments,
        array $breaks,
        bool $isMinor,
        BreakCalculationMode $breakMode,
        ?int $overrideStampedBreakMinutes = null,
        int $breakGracePeriodMinutes = 0,
        bool $spontaneousOvertimeWithoutBreak = false,
        ?string $spontaneousOvertimeReason = null,
        ?int $plannedGrossMinutes = null,
    ): TrackedWorkTimeResult {
        $closedSegments = [];
        $grossSeconds = 0;

        foreach ($segments as $segment) {
            if ($segment->isOpen()) {
                continue;
            }
            $closedSegments[] = $segment;
            $grossSeconds += $segment->durationSeconds();
        }
        $grossMinutesInt = intdiv($grossSeconds, 60);

        $rawStampedBreakInt = $overrideStampedBreakMinutes;
        if ($rawStampedBreakInt === null) {
            $rawBreakSeconds = 0;
            foreach ($breaks as $breakInterval) {
                if ($breakInterval->isOpen()) {
                    continue;
                }
                $rawBreakSeconds += $breakInterval->durationSeconds();
            }
            $rawStampedBreakInt = intdiv($rawBreakSeconds, 60);
        }
        $rawStampedBreakInt = max(0, $rawStampedBreakInt);

        $statutoryBreak = $this->calculateStatutoryBreak($closedSegments, $grossMinutesInt, $isMinor, $breakMode);
        $statutoryBreakInt = $statutoryBreak->toInt();

        $trimmedReason = $spontaneousOvertimeReason !== null ? trim($spontaneousOvertimeReason) : '';
        $hasReason = $trimmedReason !== '';
        $exceedsPlanned = $plannedGrossMinutes === null || $grossMinutesInt > $plannedGrossMinutes;

        $spontaneousNoBreakAllowed = $spontaneousOvertimeWithoutBreak
            && $rawStampedBreakInt === 0
            && $statutoryBreakInt > 0
            && $exceedsPlanned
            && $hasReason;

        $appliedGraceInt = 0;
        $billedStampedBreakInt = $rawStampedBreakInt;
        $statutoryBreakWarningTriggered = false;
        $statutoryBreakWarningMessage = null;
        $spontaneousOvertimeMinutes = 0;

        if ($spontaneousNoBreakAllowed) {
            $effectiveBreakInt = 0;
            $topUpInt = 0;
            $netMinutesInt = $grossMinutesInt;
            $statutoryBreakWarningTriggered = true;
            $statutoryBreakWarningMessage = self::STATUTORY_BREAK_WARNING_MESSAGE;

            $baselineMinutes = $plannedGrossMinutes ?? (
                $isMinor
                    ? BillingTimeChoiceEvaluator::MINOR_STATUTORY_BREAK_THRESHOLD_MINUTES
                    : BillingTimeChoiceEvaluator::ADULT_STATUTORY_BREAK_THRESHOLD_MINUTES
            );
            $spontaneousOvertimeMinutes = max(0, $grossMinutesInt - $baselineMinutes);
        } else {
            $graceLimit = max(0, $breakGracePeriodMinutes);
            if ($statutoryBreakInt > 0 && $rawStampedBreakInt > $statutoryBreakInt && $graceLimit > 0) {
                $overage = $rawStampedBreakInt - $statutoryBreakInt;
                $appliedGraceInt = min($overage, $graceLimit);
                $billedStampedBreakInt = $rawStampedBreakInt - $appliedGraceInt;
            }

            $effectiveBreakInt = max($billedStampedBreakInt, $statutoryBreakInt);
            $topUpInt = max(0, $statutoryBreakInt - $billedStampedBreakInt);
            $netMinutesInt = max(0, $grossMinutesInt - $effectiveBreakInt);

            if ($hasReason && $plannedGrossMinutes !== null && $grossMinutesInt > $plannedGrossMinutes) {
                $spontaneousOvertimeMinutes = $grossMinutesInt - $plannedGrossMinutes;
            }
        }

        return new TrackedWorkTimeResult(
            grossMinutes: Minutes::fromInt($grossMinutesInt),
            stampedBreakMinutes: Minutes::fromInt($billedStampedBreakInt),
            statutoryBreakMinutes: Minutes::fromInt($statutoryBreakInt),
            effectiveBreakMinutes: Minutes::fromInt($effectiveBreakInt),
            statutoryBreakTopUpMinutes: Minutes::fromInt($topUpInt),
            netMinutes: Minutes::fromInt($netMinutesInt),
            rawStampedBreakMinutes: Minutes::fromInt($rawStampedBreakInt),
            appliedBreakGraceMinutes: Minutes::fromInt($appliedGraceInt),
            statutoryBreakWarningTriggered: $statutoryBreakWarningTriggered,
            statutoryBreakWarningMessage: $statutoryBreakWarningMessage,
            spontaneousOvertimeMinutes: $spontaneousOvertimeMinutes,
        );
    }

    /**
     * @param list<TimeInterval> $closedSegments
     */
    private function calculateStatutoryBreak(
        array $closedSegments,
        int $grossMinutesInt,
        bool $isMinor,
        BreakCalculationMode $breakMode,
    ): Minutes {
        $count = count($closedSegments);
        if ($count === 0 || $grossMinutesInt <= 0) {
            return Minutes::zero();
        }

        if ($count === 1) {
            $range = $closedSegments[0]->toTimeRange();

            return $range !== null
                ? $this->breakCalculator->calculate($range, null, $isMinor, $breakMode)->automaticBreak
                : $this->breakCalculator->lookupTableBreak(Minutes::fromInt($grossMinutesInt), $isMinor, $breakMode);
        }

        $firstRange = $closedSegments[0]->toTimeRange();
        $secondRange = $closedSegments[1]->toTimeRange();

        if ($firstRange !== null && $secondRange !== null) {
            $extraRanges = [];
            $allValid = true;
            for ($i = 2; $i < $count; ++$i) {
                $extraRange = $closedSegments[$i]->toTimeRange();
                if ($extraRange === null) {
                    $allValid = false;
                    break;
                }
                $extraRanges[] = $extraRange;
            }

            if ($allValid) {
                return $this->breakCalculator->calculate(
                    firstBlock: $firstRange,
                    secondBlock: $secondRange,
                    isYouth: $isMinor,
                    mode: $breakMode,
                    additionalBlocks: $extraRanges,
                )->automaticBreak;
            }
        }

        return $this->breakCalculator->lookupTableBreak(Minutes::fromInt($grossMinutesInt), $isMinor, $breakMode);
    }
}
