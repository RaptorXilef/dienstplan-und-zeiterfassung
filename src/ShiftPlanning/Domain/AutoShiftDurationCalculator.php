<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;

/**
 * Pure domain calculator translating a target net shift duration into the minimal
 * statutory gross shift duration (including ArbZG / JArbSchG breaks) and completing
 * paired start/end shift times cleanly within 00:00-23:59.
 */
final readonly class AutoShiftDurationCalculator
{
    private const int MAX_MINUTE_OF_DAY = 1439; // 23:59

    public function __construct(
        private BreakCalculator $breakCalculator = new BreakCalculator(),
    ) {
    }

    /**
     * Resolves the minimal gross duration (in minutes) whose net working time after
     * statutory break deduction reaches at least $targetNetMinutes.
     */
    public function resolveGrossMinutesForTargetNet(
        int $targetNetMinutes,
        bool $isMinor,
        BreakCalculationMode $breakMode,
    ): int {
        if ($targetNetMinutes <= 0) {
            return 0;
        }

        $maxBreak = $isMinor
            ? BreakCalculator::YOUTH_MAX_BREAK_MINUTES
            : BreakCalculator::ADULT_MAX_BREAK_MINUTES;

        for ($gross = $targetNetMinutes; $gross <= $targetNetMinutes + $maxBreak; ++$gross) {
            $break = $this->breakCalculator->lookupTableBreak(
                new Minutes($gross),
                $isMinor,
                $breakMode,
            )->value;

            if (($gross - $break) >= $targetNetMinutes) {
                return $gross;
            }
        }

        return $targetNetMinutes + $maxBreak;
    }

    /**
     * Returns both minimal gross duration and statutory break minutes for a target net duration.
     *
     * @return array{grossMinutes: int, breakMinutes: int}
     */
    public function calculateGrossAndBreak(
        int $targetNetMinutes,
        bool $isMinor,
        BreakCalculationMode $breakMode,
    ): array {
        if ($targetNetMinutes <= 0) {
            return ['grossMinutes' => 0, 'breakMinutes' => 0];
        }

        $grossMinutes = $this->resolveGrossMinutesForTargetNet($targetNetMinutes, $isMinor, $breakMode);
        $breakMinutes = $this->breakCalculator->lookupTableBreak(
            new Minutes($grossMinutes),
            $isMinor,
            $breakMode,
        )->value;

        return [
            'grossMinutes' => $grossMinutes,
            'breakMinutes' => $breakMinutes,
        ];
    }

    /**
     * Completes a shift range from a given start time using target net minutes + statutory break.
     * Returns null when target net is <= 0 or the computed end time exceeds 23:59.
     */
    public function completeFromStart(
        TimeOfDay $start,
        int $targetNetMinutes,
        bool $isMinor,
        BreakCalculationMode $breakMode,
    ): ?TimeRange {
        if ($targetNetMinutes <= 0) {
            return null;
        }

        $grossMinutes = $this->resolveGrossMinutesForTargetNet($targetNetMinutes, $isMinor, $breakMode);
        $endTotal = $start->toMinutesSinceMidnight() + $grossMinutes;
        if ($endTotal > self::MAX_MINUTE_OF_DAY) {
            return null;
        }

        return new TimeRange(
            start: $start,
            end: new TimeOfDay(intdiv($endTotal, 60), $endTotal % 60),
        );
    }

    /**
     * Completes a shift range backwards from a given end time using target net minutes + statutory break.
     * Returns null when target net is <= 0 or the computed start time would fall before 00:00.
     */
    public function completeFromEnd(
        TimeOfDay $end,
        int $targetNetMinutes,
        bool $isMinor,
        BreakCalculationMode $breakMode,
    ): ?TimeRange {
        if ($targetNetMinutes <= 0) {
            return null;
        }

        $grossMinutes = $this->resolveGrossMinutesForTargetNet($targetNetMinutes, $isMinor, $breakMode);
        $startTotal = $end->toMinutesSinceMidnight() - $grossMinutes;
        if ($startTotal < 0) {
            return null;
        }

        return new TimeRange(
            start: new TimeOfDay(intdiv($startTotal, 60), $startTotal % 60),
            end: $end,
        );
    }
}
