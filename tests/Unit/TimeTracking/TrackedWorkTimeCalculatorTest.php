<?php

declare(strict_types=1);

namespace App\Tests\Unit\TimeTracking;

use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use PHPUnit\Framework\TestCase;

final class TrackedWorkTimeCalculatorTest extends TestCase
{
    public function testStampedBreakGreaterOrEqualStatutoryUsesStampedBreak(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('UTC');

        // 08:00 - 16:30 = 510 min gross; ArbZG statutory break = 30 min; stamped break = 45 min
        $result = $calculator->calculate(
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-06-15 08:00:00', $tz),
                    new \DateTimeImmutable('2026-06-15 16:30:00', $tz),
                ),
            ],
            breaks: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-06-15 12:00:00', $tz),
                    new \DateTimeImmutable('2026-06-15 12:45:00', $tz),
                ),
            ],
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );

        self::assertSame(510, $result->grossMinutes->toInt());
        self::assertSame(45, $result->stampedBreakMinutes->toInt());
        self::assertSame(30, $result->statutoryBreakMinutes->toInt());
        self::assertSame(45, $result->effectiveBreakMinutes->toInt());
        self::assertSame(0, $result->statutoryBreakTopUpMinutes->toInt());
        self::assertFalse($result->hasStatutoryBreakTopUp());
        self::assertSame(465, $result->netMinutes->toInt());
    }

    public function testStampedBreakBelowAdultArbzgMinimumTopsUpToStatutoryBreak(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('UTC');

        // 08:00 - 16:30 = 510 min gross; ArbZG statutory break = 30 min; stamped break = 15 min
        $result = $calculator->calculate(
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-06-15 08:00:00', $tz),
                    new \DateTimeImmutable('2026-06-15 16:30:00', $tz),
                ),
            ],
            breaks: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-06-15 12:00:00', $tz),
                    new \DateTimeImmutable('2026-06-15 12:15:00', $tz),
                ),
            ],
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );

        self::assertSame(510, $result->grossMinutes->toInt());
        self::assertSame(15, $result->stampedBreakMinutes->toInt());
        self::assertSame(30, $result->statutoryBreakMinutes->toInt());
        self::assertSame(30, $result->effectiveBreakMinutes->toInt());
        self::assertSame(15, $result->statutoryBreakTopUpMinutes->toInt());
        self::assertTrue($result->hasStatutoryBreakTopUp());
        self::assertSame(480, $result->netMinutes->toInt());
    }

    public function testMinorThresholdFollowsJarbschG(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('UTC');

        // Minor working 08:00 - 13:00 (300 min = 5h): JArbSchG requires 30 min break (> 4.5h)
        // Adult working 08:00 - 13:00 (300 min = 5h): ArbZG requires 0 min break (<= 6h)
        $segments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-06-15 08:00:00', $tz),
                new \DateTimeImmutable('2026-06-15 13:00:00', $tz),
            ),
        ];

        $minorResult = $calculator->calculate($segments, [], isMinor: true, breakMode: BreakCalculationMode::MinuteExact);
        $adultResult = $calculator->calculate($segments, [], isMinor: false, breakMode: BreakCalculationMode::MinuteExact);

        self::assertSame(30, $minorResult->statutoryBreakMinutes->toInt());
        self::assertSame(30, $minorResult->effectiveBreakMinutes->toInt());
        self::assertSame(30, $minorResult->statutoryBreakTopUpMinutes->toInt());
        self::assertSame(270, $minorResult->netMinutes->toInt());

        self::assertSame(0, $adultResult->statutoryBreakMinutes->toInt());
        self::assertSame(0, $adultResult->effectiveBreakMinutes->toInt());
        self::assertSame(0, $adultResult->statutoryBreakTopUpMinutes->toInt());
        self::assertSame(300, $adultResult->netMinutes->toInt());
    }

    public function testMinorOverSixHoursRequiresSixtyMinutesBreak(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('UTC');

        // Minor working 08:00 - 15:00 (420 min = 7h) with 30 min stamped break -> JArbSchG requires 60 min
        $result = $calculator->calculate(
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-06-15 08:00:00', $tz),
                    new \DateTimeImmutable('2026-06-15 15:00:00', $tz),
                ),
            ],
            breaks: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-06-15 11:30:00', $tz),
                    new \DateTimeImmutable('2026-06-15 12:00:00', $tz),
                ),
            ],
            isMinor: true,
            breakMode: BreakCalculationMode::FullDeduction,
        );

        self::assertSame(420, $result->grossMinutes->toInt());
        self::assertSame(30, $result->stampedBreakMinutes->toInt());
        self::assertSame(60, $result->statutoryBreakMinutes->toInt());
        self::assertSame(60, $result->effectiveBreakMinutes->toInt());
        self::assertSame(30, $result->statutoryBreakTopUpMinutes->toInt());
        self::assertSame(360, $result->netMinutes->toInt());
    }
}
