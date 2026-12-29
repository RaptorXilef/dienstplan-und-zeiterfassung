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

        $closedBreaks = [];
        $rawBreakSeconds = 0;
        foreach ($breaks as $breakInterval) {
            if ($breakInterval->isOpen()) {
                continue;
            }
            $closedBreaks[] = $breakInterval;
            $rawBreakSeconds += $breakInterval->durationSeconds();
        }

        $rawStampedBreakInt = $overrideStampedBreakMinutes ?? intdiv($rawBreakSeconds, 60);
        $rawStampedBreakInt = max(0, $rawStampedBreakInt);

        $statutoryBreak = $this->calculateStatutoryBreak(
            $closedSegments,
            $closedBreaks,
            $grossMinutesInt,
            $rawStampedBreakInt,
            $isMinor,
            $breakMode,
        );
        $statutoryBreakInt = $statutoryBreak->toInt();
        $requiredStatutoryBreakInt = $this->calculateStatutoryBreak(
            $closedSegments,
            $closedBreaks,
            $grossMinutesInt,
            $rawStampedBreakInt,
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
     * @param list<TimeInterval> $closedBreaks
     */
    private function calculateStatutoryBreak(
        array $closedSegments,
        array $closedBreaks,
        int $grossMinutesInt,
        int $rawStampedBreakInt,
        bool $isMinor,
        BreakCalculationMode $breakMode,
    ): Minutes {
        $count = count($closedSegments);
        if ($count === 0 || $grossMinutesInt <= 0) {
            return Minutes::zero();
        }

        if ($count === 1) {
            $workingMinutes = max(0, $grossMinutesInt - $rawStampedBreakInt);

            return $this->breakCalculator->lookupTableBreak(Minutes::fromInt($workingMinutes), $isMinor, $breakMode);
        }

        return $this->calculateTimestampBasedStatutoryBreak($closedSegments, $closedBreaks, $rawStampedBreakInt, $isMinor, $breakMode);
    }

    /**
     * Computes statutory breaks for all multi-block shifts (daytime and overnight) directly from
     * exact timestamps so chronological order across midnight, net working time (excluding taken breaks),
     * continuous stretches across uncredited (< 870s) gaps, and the 870-second (14m 30s) gap threshold
     * are always preserved without minute truncation.
     *
     * @param list<TimeInterval> $closedSegments
     * @param list<TimeInterval> $closedBreaks
     */
    private function calculateTimestampBasedStatutoryBreak(
        array $closedSegments,
        array $closedBreaks,
        int $rawStampedBreakInt,
        bool $isMinor,
        BreakCalculationMode $breakMode,
    ): Minutes {
        $sorted = $closedSegments;
        usort(
            $sorted,
            static fn (TimeInterval $a, TimeInterval $b): int => $a->startAt->getTimestamp() <=> $b->startAt->getTimestamp(),
        );

        $maxBreak = $isMinor
            ? BreakCalculator::YOUTH_MAX_BREAK_MINUTES
            : BreakCalculator::ADULT_MAX_BREAK_MINUTES;

        /** @var list<int> $segmentWorkSeconds */
        $segmentWorkSeconds = [];
        $totalWorkSeconds = 0;
        $remainingOverrideBreakSeconds = $closedBreaks === [] ? ($rawStampedBreakInt * 60) : 0;

        foreach ($sorted as $segment) {
            $segDurationSeconds = $segment->durationSeconds();
            if ($closedBreaks !== []) {
                $segStart = $segment->startAt->getTimestamp();
                $segEnd = $segment->endAt !== null ? $segment->endAt->getTimestamp() : $segStart;
                $overlapBreakSeconds = 0;
                foreach ($closedBreaks as $breakInterval) {
                    if ($breakInterval->endAt === null) {
                        continue;
                    }
                    $ovStart = max($segStart, $breakInterval->startAt->getTimestamp());
                    $ovEnd = min($segEnd, $breakInterval->endAt->getTimestamp());
                    if ($ovEnd > $ovStart) {
                        $overlapBreakSeconds += $ovEnd - $ovStart;
                    }
                }
                $workSeconds = max(0, $segDurationSeconds - $overlapBreakSeconds);
            } elseif ($remainingOverrideBreakSeconds > 0) {
                $deduct = min($segDurationSeconds, $remainingOverrideBreakSeconds);
                $workSeconds = $segDurationSeconds - $deduct;
                $remainingOverrideBreakSeconds -= $deduct;
            } else {
                $workSeconds = $segDurationSeconds;
            }

            $segmentWorkSeconds[] = $workSeconds;
            $totalWorkSeconds += $workSeconds;
        }

        $intrinsicBlockBreak = Minutes::zero();
        $creditedGapMinutes = Minutes::zero();
        $segmentCount = count($sorted);
        $currentStretchSeconds = $segmentWorkSeconds[0];

        for ($i = 1; $i < $segmentCount; ++$i) {
            $prevEnd = $sorted[$i - 1]->endAt;
            $gapSeconds = $prevEnd !== null
                ? max(0, $sorted[$i]->startAt->getTimestamp() - $prevEnd->getTimestamp())
                : 0;
            if ($this->breakCalculator->isGapCredited($gapSeconds)) {
                $intrinsicBlockBreak = $intrinsicBlockBreak->add(
                    $this->breakCalculator->lookupTableBreak(Minutes::fromInt(intdiv($currentStretchSeconds, 60)), $isMinor, $breakMode),
                );
                $currentStretchSeconds = $segmentWorkSeconds[$i];
                $creditedGapMinutes = $creditedGapMinutes->add(Minutes::fromInt(intdiv($gapSeconds, 60)));
            } else {
                $currentStretchSeconds += $segmentWorkSeconds[$i];
            }
        }
        $intrinsicBlockBreak = $intrinsicBlockBreak->add(
            $this->breakCalculator->lookupTableBreak(Minutes::fromInt(intdiv($currentStretchSeconds, 60)), $isMinor, $breakMode),
        );

        $dayTableBreak = $this->breakCalculator->lookupTableBreak(Minutes::fromInt(intdiv($totalWorkSeconds, 60)), $isMinor, $breakMode);
        $gapReducedDayBreak = Minutes::zero()->max($dayTableBreak->subtract($creditedGapMinutes));

        return $intrinsicBlockBreak->max($gapReducedDayBreak)->min(new Minutes($maxBreak));
    }
}
