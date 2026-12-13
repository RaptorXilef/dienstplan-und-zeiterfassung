<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\SharedKernel\Domain\Minutes;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\BreakCalculator;

final readonly class TrackedWorkTimeCalculator
{
    public function __construct(
        private BreakCalculator $breakCalculator = new BreakCalculator(),
    ) {
    }

    /**
     * @param list<TimeInterval> $segments
     * @param list<TimeInterval> $breaks
     */
    public function calculate(
        array $segments,
        array $breaks,
        bool $isMinor,
        BreakCalculationMode $breakMode,
        ?int $overrideStampedBreakMinutes = null,
    ): TrackedWorkTimeResult {
        $closedSegments = [];
        $grossMinutesInt = 0;

        foreach ($segments as $segment) {
            if ($segment->isOpen()) {
                continue;
            }
            $closedSegments[] = $segment;
            $grossMinutesInt += $segment->durationMinutes();
        }

        $stampedBreakInt = $overrideStampedBreakMinutes;
        if ($stampedBreakInt === null) {
            $stampedBreakInt = 0;
            foreach ($breaks as $breakInterval) {
                if ($breakInterval->isOpen()) {
                    continue;
                }
                $stampedBreakInt += $breakInterval->durationMinutes();
            }
        }
        $stampedBreakInt = max(0, $stampedBreakInt);

        $statutoryBreak = $this->calculateStatutoryBreak($closedSegments, $grossMinutesInt, $isMinor, $breakMode);
        $statutoryBreakInt = $statutoryBreak->toInt();

        $effectiveBreakInt = max($stampedBreakInt, $statutoryBreakInt);
        $topUpInt = max(0, $statutoryBreakInt - $stampedBreakInt);
        $netMinutesInt = max(0, $grossMinutesInt - $effectiveBreakInt);

        return new TrackedWorkTimeResult(
            grossMinutes: Minutes::fromInt($grossMinutesInt),
            stampedBreakMinutes: Minutes::fromInt($stampedBreakInt),
            statutoryBreakMinutes: Minutes::fromInt($statutoryBreakInt),
            effectiveBreakMinutes: Minutes::fromInt($effectiveBreakInt),
            statutoryBreakTopUpMinutes: Minutes::fromInt($topUpInt),
            netMinutes: Minutes::fromInt($netMinutesInt),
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

        if ($count === 2) {
            $firstRange = $closedSegments[0]->toTimeRange();
            $secondRange = $closedSegments[1]->toTimeRange();

            if ($firstRange !== null && $secondRange !== null) {
                return $this->breakCalculator->calculate($firstRange, $secondRange, $isMinor, $breakMode)->automaticBreak;
            }
        }

        return $this->breakCalculator->lookupTableBreak(Minutes::fromInt($grossMinutesInt), $isMinor, $breakMode);
    }
}
