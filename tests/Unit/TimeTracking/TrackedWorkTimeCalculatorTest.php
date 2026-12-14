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

    public function testBreakGracePeriodCreditsOverageWithinToleranceWhilePreservingRawStampedBreak(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('UTC');

        // 08:00 - 16:30 (510 min gross), statutory 30 min, raw stamped 38 min, grace 10 min -> billed break = 30 min, applied grace = 8 min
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
                    new \DateTimeImmutable('2026-06-15 12:38:00', $tz),
                ),
            ],
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            breakGracePeriodMinutes: 10,
        );

        self::assertSame(38, $result->rawStampedBreakMinutes->toInt());
        self::assertSame(8, $result->appliedBreakGraceMinutes->toInt());
        self::assertTrue($result->hasAppliedBreakGrace());
        self::assertSame(30, $result->effectiveBreakMinutes->toInt());
        self::assertSame(480, $result->netMinutes->toInt());
    }

    public function testBreakGracePeriodCapsCreditAtConfiguredLimit(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('UTC');

        // 08:00 - 16:30 (510 min gross), statutory 30 min, raw stamped 45 min, grace 10 min -> billed break = 35 min, applied grace = 10 min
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
            breakGracePeriodMinutes: 10,
        );

        self::assertSame(45, $result->rawStampedBreakMinutes->toInt());
        self::assertSame(10, $result->appliedBreakGraceMinutes->toInt());
        self::assertSame(35, $result->effectiveBreakMinutes->toInt());
        self::assertSame(475, $result->netMinutes->toInt());
    }

    public function testSpontaneousOvertimeWithoutBreakCountsFullWorkedTimeAndTriggersStatutoryWarning(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('UTC');

        // Planned 08:00-14:00 (360 min), worked 08:00-14:30 (390 min) with 0 break, spontaneous flag true + reason
        $result = $calculator->calculate(
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-06-15 08:00:00', $tz),
                    new \DateTimeImmutable('2026-06-15 14:30:00', $tz),
                ),
            ],
            breaks: [],
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            spontaneousOvertimeWithoutBreak: true,
            spontaneousOvertimeReason: 'Spontane Gruppenvertretung',
            plannedGrossMinutes: 360,
        );

        self::assertSame(390, $result->grossMinutes->toInt());
        self::assertSame(0, $result->effectiveBreakMinutes->toInt());
        self::assertSame(390, $result->netMinutes->toInt());
        self::assertTrue($result->statutoryBreakWarningTriggered);
        self::assertNotNull($result->statutoryBreakWarningMessage);
        self::assertStringContainsString('ArbZG/JArbSchG', $result->statutoryBreakWarningMessage);
        self::assertSame(30, $result->spontaneousOvertimeMinutes);
    }

    public function testSameOvertimeScenarioWithoutSpontaneousFlagDeductsStatutoryBreak(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('UTC');

        $result = $calculator->calculate(
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-06-15 08:00:00', $tz),
                    new \DateTimeImmutable('2026-06-15 14:30:00', $tz),
                ),
            ],
            breaks: [],
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            spontaneousOvertimeWithoutBreak: false,
            spontaneousOvertimeReason: null,
            plannedGrossMinutes: 360,
        );

        self::assertSame(390, $result->grossMinutes->toInt());
        self::assertSame(30, $result->effectiveBreakMinutes->toInt());
        self::assertSame(360, $result->netMinutes->toInt());
        self::assertFalse($result->statutoryBreakWarningTriggered);
        self::assertNull($result->statutoryBreakWarningMessage);
        self::assertSame(0, $result->spontaneousOvertimeMinutes);
    }
}
