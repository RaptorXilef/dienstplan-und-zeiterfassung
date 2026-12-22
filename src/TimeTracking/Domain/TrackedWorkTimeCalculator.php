<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\SharedKernel\Domain\Minutes;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\BreakCalculator;

final readonly class TrackedWorkTimeCalculator
{
    public const string STATUTORY_BREAK_WARNING_MESSAGE = 'Hinweis nach ArbZG/JArbSchG: Ab mehr als 6 Stunden (Jugendliche: 4,5 Stunden) Arbeitszeit ist gesetzlich eine Pause vorgeschrieben. Die spontane Mehrzeit wurde mit Begruendung dokumentiert.';
    public const string STATUTORY_BREAK_MISSING_WARNING_MESSAGE = 'Hinweis nach ArbZG/JArbSchG: Ab mehr als 6 Stunden (Jugendliche: 4,5 Stunden) Arbeitszeit ist gesetzlich eine Pause vorgeschrieben (ab 9 Std.: 45 Min.; Jugendliche ab 6 Std.: 60 Min.). Es erfolgt kein automatischer Pausenabzug - bitte achten Sie zukuenftig auf die gesetzliche Ruhepause.';

    public function __construct(
        private BreakCalculator $breakCalculator = new BreakCalculator(),
    ) {
    }

    /**
     * Calculates billed work time, break grace tolerance, and ArbZG/JArbSchG break compliance warnings.
     *
     * Stamped/tracked work time never deducts an unrecorded statutory break automatically:
     * effectiveBreakMinutes always equals the actually taken (and grace-adjusted) stamped break.
     * Whenever total/continuous work time exceeds statutory ArbZG/JArbSchG thresholds without sufficient
     * stamped break (after crediting legally valid work-block gaps), statutoryBreakWarningTriggered is set to true.
     *
     * Break grace formula:
     * When a statutory minimum break applies (> 0 min) and the raw stamped break exceeds it,
     * the overage (rawStampedBreak - requiredStatutoryBreak) is credited by up to breakGracePeriodMinutes,
     * so billedStampedBreak = rawStampedBreak - min(overage, breakGracePeriodMinutes).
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
        $requiredStatutoryBreakInt = $this->calculateStatutoryBreak(
            $closedSegments,
            $grossMinutesInt,
            $isMinor,
            BreakCalculationMode::FullDeduction,
        )->toInt();

        $trimmedReason = $spontaneousOvertimeReason !== null ? trim($spontaneousOvertimeReason) : '';
        $hasReason = $trimmedReason !== '';
        $exceedsPlanned = $plannedGrossMinutes === null || $grossMinutesInt > $plannedGrossMinutes;

        $spontaneousNoBreakAllowed = $spontaneousOvertimeWithoutBreak
            && $rawStampedBreakInt === 0
            && $requiredStatutoryBreakInt > 0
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
            if ($requiredStatutoryBreakInt > 0 && $rawStampedBreakInt > $requiredStatutoryBreakInt && $graceLimit > 0) {
                $overage = $rawStampedBreakInt - $requiredStatutoryBreakInt;
                $appliedGraceInt = min($overage, $graceLimit);
                $billedStampedBreakInt = $rawStampedBreakInt - $appliedGraceInt;
            }

            $effectiveBreakInt = $billedStampedBreakInt;
            $topUpInt = 0;
            $netMinutesInt = max(0, $grossMinutesInt - $effectiveBreakInt);

            if ($requiredStatutoryBreakInt > 0 && $rawStampedBreakInt < $requiredStatutoryBreakInt) {
                $statutoryBreakWarningTriggered = true;
                $statutoryBreakWarningMessage = self::STATUTORY_BREAK_MISSING_WARNING_MESSAGE;
            }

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

        return $this->calculateTimestampBasedStatutoryBreak($closedSegments, $isMinor, $breakMode);
    }

    /**
     * Fallback for multi-block shifts crossing midnight (e.g. 20:00-23:00 + 23:30-04:30)
     * so legally valid gaps between blocks are credited identically to daytime split shifts.
     *
     * @param list<TimeInterval> $closedSegments
     */
    private function calculateTimestampBasedStatutoryBreak(
        array $closedSegments,
        bool $isMinor,
        BreakCalculationMode $breakMode,
    ): Minutes {
        $sorted = $closedSegments;
        usort(
            $sorted,
            static fn (TimeInterval $a, TimeInterval $b): int => $a->startAt->getTimestamp() <=> $b->startAt->getTimestamp(),
        );

        $blockThreshold = $isMinor
            ? BreakCalculator::YOUTH_BLOCK_THRESHOLD_MINUTES
            : BreakCalculator::ADULT_BLOCK_THRESHOLD_MINUTES;
        $maxBreak = $isMinor
            ? BreakCalculator::YOUTH_MAX_BREAK_MINUTES
            : BreakCalculator::ADULT_MAX_BREAK_MINUTES;

        if (count($sorted) === 2) {
            $firstDuration = Minutes::fromInt($sorted[0]->durationMinutes());
            $secondDuration = Minutes::fromInt($sorted[1]->durationMinutes());

            if ($firstDuration->value >= $blockThreshold || $secondDuration->value >= $blockThreshold) {
                $firstBreak = $this->breakCalculator->lookupTableBreak($firstDuration, $isMinor, $breakMode);
                $secondBreak = $this->breakCalculator->lookupTableBreak($secondDuration, $isMinor, $breakMode);

                return $firstBreak->add($secondBreak)->min(new Minutes($maxBreak));
            }

            $totalWorked = $firstDuration->add($secondDuration);
            $tableBreak = $this->breakCalculator->lookupTableBreak($totalWorked, $isMinor, $breakMode);

            $firstEnd = $sorted[0]->endAt;
            if ($firstEnd !== null) {
                $gapSeconds = max(0, $sorted[1]->startAt->getTimestamp() - $firstEnd->getTimestamp());
                if ($this->breakCalculator->isGapCredited($gapSeconds)) {
                    $gapMinutes = Minutes::fromInt(intdiv($gapSeconds, 60));

                    return Minutes::zero()->max($tableBreak->subtract($gapMinutes));
                }
            }

            return $tableBreak;
        }

        $totalWorked = Minutes::zero();
        $intrinsicBlockBreak = Minutes::zero();
        foreach ($sorted as $segment) {
            $duration = Minutes::fromInt($segment->durationMinutes());
            $totalWorked = $totalWorked->add($duration);
            $intrinsicBlockBreak = $intrinsicBlockBreak->add(
                $this->breakCalculator->lookupTableBreak($duration, $isMinor, $breakMode),
            );
        }
        $intrinsicBlockBreak = $intrinsicBlockBreak->min(new Minutes($maxBreak));

        $creditedGapMinutes = Minutes::zero();
        $segmentCount = count($sorted);
        for ($i = 1; $i < $segmentCount; ++$i) {
            $prevEnd = $sorted[$i - 1]->endAt;
            if ($prevEnd === null) {
                continue;
            }
            $gapSeconds = max(0, $sorted[$i]->startAt->getTimestamp() - $prevEnd->getTimestamp());
            if ($this->breakCalculator->isGapCredited($gapSeconds)) {
                $creditedGapMinutes = $creditedGapMinutes->add(Minutes::fromInt(intdiv($gapSeconds, 60)));
            }
        }

        $dayTableBreak = $this->breakCalculator->lookupTableBreak($totalWorked, $isMinor, $breakMode);
        $gapReducedDayBreak = Minutes::zero()->max($dayTableBreak->subtract($creditedGapMinutes));

        return $intrinsicBlockBreak->max($gapReducedDayBreak)->min(new Minutes($maxBreak));
    }
}
