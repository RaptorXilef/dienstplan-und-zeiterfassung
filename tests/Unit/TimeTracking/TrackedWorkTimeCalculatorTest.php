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

    public function testStampedBreakBelowAdultArbzgMinimumDoesNotAutoDeductAndTriggersWarning(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('UTC');

        // 08:00 - 16:30 = 510 min gross; ArbZG statutory break = 30 min; stamped break = 15 min -> no auto deduction, warning active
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
        self::assertSame(15, $result->effectiveBreakMinutes->toInt());
        self::assertSame(0, $result->statutoryBreakTopUpMinutes->toInt());
        self::assertFalse($result->hasStatutoryBreakTopUp());
        self::assertSame(495, $result->netMinutes->toInt());
        self::assertTrue($result->statutoryBreakWarningTriggered);
        self::assertNotNull($result->statutoryBreakWarningMessage);
        self::assertStringContainsString('ArbZG/JArbSchG', $result->statutoryBreakWarningMessage);
    }

    public function testSevenAndHalfHoursWithoutStampedBreakCreditsFullTimeAndTriggersArbzgWarning(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('UTC');

        // 07:30 - 15:00 = 450 min (07:30) gross with 0 stamped break -> 0 break deducted, 450 min net, ArbZG warning active
        $result = $calculator->calculate(
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-10 07:30:00', $tz),
                    new \DateTimeImmutable('2026-12-10 15:00:00', $tz),
                ),
            ],
            breaks: [],
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );

        self::assertSame(450, $result->grossMinutes->toInt());
        self::assertSame(0, $result->stampedBreakMinutes->toInt());
        self::assertSame(30, $result->statutoryBreakMinutes->toInt());
        self::assertSame(0, $result->effectiveBreakMinutes->toInt());
        self::assertSame(0, $result->statutoryBreakTopUpMinutes->toInt());
        self::assertSame(450, $result->netMinutes->toInt());
        self::assertTrue($result->statutoryBreakWarningTriggered);
        self::assertNotNull($result->statutoryBreakWarningMessage);
        self::assertStringContainsString('ArbZG/JArbSchG', $result->statutoryBreakWarningMessage);
    }

    public function testMinorThresholdFollowsJarbschG(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('UTC');

        // Minor working 08:00 - 13:00 (300 min = 5h): JArbSchG requires 30 min break (> 4.5h) -> warning active, no auto deduction
        // Adult working 08:00 - 13:00 (300 min = 5h): ArbZG requires 0 min break (<= 6h) -> no warning
        $segments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-06-15 08:00:00', $tz),
                new \DateTimeImmutable('2026-06-15 13:00:00', $tz),
            ),
        ];

        $minorResult = $calculator->calculate($segments, [], isMinor: true, breakMode: BreakCalculationMode::MinuteExact);
        $adultResult = $calculator->calculate($segments, [], isMinor: false, breakMode: BreakCalculationMode::MinuteExact);

        self::assertSame(30, $minorResult->statutoryBreakMinutes->toInt());
        self::assertSame(0, $minorResult->effectiveBreakMinutes->toInt());
        self::assertSame(0, $minorResult->statutoryBreakTopUpMinutes->toInt());
        self::assertSame(300, $minorResult->netMinutes->toInt());
        self::assertTrue($minorResult->statutoryBreakWarningTriggered);

        self::assertSame(0, $adultResult->statutoryBreakMinutes->toInt());
        self::assertSame(0, $adultResult->effectiveBreakMinutes->toInt());
        self::assertSame(0, $adultResult->statutoryBreakTopUpMinutes->toInt());
        self::assertSame(300, $adultResult->netMinutes->toInt());
        self::assertFalse($adultResult->statutoryBreakWarningTriggered);
    }

    public function testMinorOverSixHoursRequiresSixtyMinutesBreak(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('UTC');

        // Minor working 08:00 - 15:00 (420 min = 7h) with 30 min stamped break -> JArbSchG requires 60 min -> warning active, 30m effective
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
        self::assertSame(30, $result->effectiveBreakMinutes->toInt());
        self::assertSame(0, $result->statutoryBreakTopUpMinutes->toInt());
        self::assertSame(390, $result->netMinutes->toInt());
        self::assertTrue($result->statutoryBreakWarningTriggered);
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

    public function testSameOvertimeScenarioWithoutSpontaneousFlagDoesNotAutoDeductAndTriggersWarning(): void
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
        self::assertSame(0, $result->effectiveBreakMinutes->toInt());
        self::assertSame(390, $result->netMinutes->toInt());
        self::assertTrue($result->statutoryBreakWarningTriggered);
        self::assertNotNull($result->statutoryBreakWarningMessage);
        self::assertStringContainsString('ArbZG/JArbSchG', $result->statutoryBreakWarningMessage);
        self::assertSame(0, $result->spontaneousOvertimeMinutes);
    }

    public function testThreeBlocksWithTwoSubminuteBreaksSumsSecondsWithoutAutoDeductionAndTriggersWarning(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('UTC');

        // 3 work blocks with short 10-min gaps (< 14.5m -> not credited under ArbZG):
        // 08:00-10:00 (120m) + 10:10-12:10 (120m) + 12:20-15:00 (160m) = 400m gross (> 6h -> 30m statutory break required)
        // 2 stamped breaks of 9m50s each -> 1180s total -> 19 min (no per-interval truncation to 18 min, no auto top-up, warning active!)
        $result = $calculator->calculate(
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 08:00:00', $tz),
                    new \DateTimeImmutable('2026-12-17 10:00:00', $tz),
                ),
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 10:10:00', $tz),
                    new \DateTimeImmutable('2026-12-17 12:10:00', $tz),
                ),
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 12:20:00', $tz),
                    new \DateTimeImmutable('2026-12-17 15:00:00', $tz),
                ),
            ],
            breaks: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 09:00:00', $tz),
                    new \DateTimeImmutable('2026-12-17 09:09:50', $tz),
                ),
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 13:00:00', $tz),
                    new \DateTimeImmutable('2026-12-17 13:09:50', $tz),
                ),
            ],
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );

        self::assertSame(400, $result->grossMinutes->toInt());
        self::assertSame(19, $result->rawStampedBreakMinutes->toInt());
        self::assertSame(30, $result->statutoryBreakMinutes->toInt());
        self::assertSame(19, $result->effectiveBreakMinutes->toInt());
        self::assertSame(0, $result->statutoryBreakTopUpMinutes->toInt());
        self::assertSame(381, $result->netMinutes->toInt());
        self::assertTrue($result->statutoryBreakWarningTriggered);
    }

    public function testFourBlocksWithTwoBreaksCalculatesExactTotals(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('UTC');

        // 4 blocks: 07:30-09:00 (90m) + 09:30-11:15 (105m) + 11:45-14:30 (165m) + 15:00-16:00 (60m) = 420m gross
        // 3 gaps of 30m each (>= 14.5m) -> statutory break reduced to 0m; 2 stamped breaks of 15m + 15m = 30m
        $result = $calculator->calculate(
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 07:30:00', $tz),
                    new \DateTimeImmutable('2026-12-17 09:00:00', $tz),
                ),
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 09:30:00', $tz),
                    new \DateTimeImmutable('2026-12-17 11:15:00', $tz),
                ),
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 11:45:00', $tz),
                    new \DateTimeImmutable('2026-12-17 14:30:00', $tz),
                ),
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 15:00:00', $tz),
                    new \DateTimeImmutable('2026-12-17 16:00:00', $tz),
                ),
            ],
            breaks: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 08:15:00', $tz),
                    new \DateTimeImmutable('2026-12-17 08:30:00', $tz),
                ),
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 12:30:00', $tz),
                    new \DateTimeImmutable('2026-12-17 12:45:00', $tz),
                ),
            ],
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );

        self::assertSame(420, $result->grossMinutes->toInt());
        self::assertSame(30, $result->rawStampedBreakMinutes->toInt());
        self::assertSame(0, $result->statutoryBreakMinutes->toInt());
        self::assertSame(30, $result->effectiveBreakMinutes->toInt());
        self::assertSame(390, $result->netMinutes->toInt());
    }

    public function testOvernightTwoBlockSplitShiftAppliesUnifiedStatutoryBreakFormula(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('UTC');

        // Adult overnight: 19:00-01:00 (360m) + 10m uncredited gap + 01:10-05:10 (240m) = 600m -> 45m statutory break in both modes
        $adultShortGapSegments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 19:00:00', $tz),
                new \DateTimeImmutable('2026-12-18 01:00:00', $tz),
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-12-18 01:10:00', $tz),
                new \DateTimeImmutable('2026-12-18 05:10:00', $tz),
            ),
        ];

        $adultFull = $calculator->calculate($adultShortGapSegments, [], isMinor: false, breakMode: BreakCalculationMode::FullDeduction);
        $adultRamp = $calculator->calculate($adultShortGapSegments, [], isMinor: false, breakMode: BreakCalculationMode::MinuteExact);

        self::assertSame(45, $adultFull->statutoryBreakMinutes->toInt());
        self::assertTrue($adultFull->statutoryBreakWarningTriggered);
        self::assertSame(45, $adultRamp->statutoryBreakMinutes->toInt());
        self::assertTrue($adultRamp->statutoryBreakWarningTriggered);

        // Adult overnight: 19:00-01:00 (360m) + 30m credited gap + 01:30-05:30 (240m) = 600m -> 45 - 30 = 15m statutory break
        $adultCreditedGapSegments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-18 01:30:00', $tz),
                new \DateTimeImmutable('2026-12-18 05:30:00', $tz),
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 19:00:00', $tz),
                new \DateTimeImmutable('2026-12-18 01:00:00', $tz),
            ),
        ];

        $adultCredited = $calculator->calculate($adultCreditedGapSegments, [], isMinor: false, breakMode: BreakCalculationMode::MinuteExact);
        self::assertSame(15, $adultCredited->statutoryBreakMinutes->toInt());

        // Adult overnight: 19:00-01:05 (365m) + 10m gap + 01:15-05:15 (240m) = 605m -> 45m in both modes
        $adultOverSixSegments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 19:00:00', $tz),
                new \DateTimeImmutable('2026-12-18 01:05:00', $tz),
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-12-18 01:15:00', $tz),
                new \DateTimeImmutable('2026-12-18 05:15:00', $tz),
            ),
        ];
        self::assertSame(45, $calculator->calculate($adultOverSixSegments, [], isMinor: false, breakMode: BreakCalculationMode::FullDeduction)->statutoryBreakMinutes->toInt());
        self::assertSame(45, $calculator->calculate($adultOverSixSegments, [], isMinor: false, breakMode: BreakCalculationMode::MinuteExact)->statutoryBreakMinutes->toInt());

        // Youth overnight: 20:00-00:30 (270m) + 10m uncredited gap + 00:40-04:40 (240m) = 510m -> 60m statutory break in both modes
        $youthSegments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 20:00:00', $tz),
                new \DateTimeImmutable('2026-12-18 00:30:00', $tz),
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-12-18 00:40:00', $tz),
                new \DateTimeImmutable('2026-12-18 04:40:00', $tz),
            ),
        ];
        self::assertSame(60, $calculator->calculate($youthSegments, [], isMinor: true, breakMode: BreakCalculationMode::FullDeduction)->statutoryBreakMinutes->toInt());
        self::assertSame(60, $calculator->calculate($youthSegments, [], isMinor: true, breakMode: BreakCalculationMode::MinuteExact)->statutoryBreakMinutes->toInt());

        // Gap boundary around 870s (14m29s = 869s NOT credited vs 14m30s = 870s credited as 14 min)
        $gap869Segments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 20:30:00', $tz),
                new \DateTimeImmutable('2026-12-18 00:00:00', $tz),
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-12-18 00:14:29', $tz),
                new \DateTimeImmutable('2026-12-18 03:44:29', $tz),
            ),
        ];
        $gap870Segments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 20:30:00', $tz),
                new \DateTimeImmutable('2026-12-18 00:00:00', $tz),
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-12-18 00:14:30', $tz),
                new \DateTimeImmutable('2026-12-18 03:44:30', $tz),
            ),
        ];
        // 210m + 210m = 420m -> 30m table break; 869s not credited (30m); 870s credited as 14m -> 16m
        self::assertSame(30, $calculator->calculate($gap869Segments, [], isMinor: false, breakMode: BreakCalculationMode::MinuteExact)->statutoryBreakMinutes->toInt());
        self::assertSame(16, $calculator->calculate($gap870Segments, [], isMinor: false, breakMode: BreakCalculationMode::MinuteExact)->statutoryBreakMinutes->toInt());

        // Adult overnight intrinsic block break dominates over credited gap + caps at 45m
        $adultIntrinsicCapSegments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 18:00:00', $tz),
                new \DateTimeImmutable('2026-12-18 00:30:00', $tz),
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-12-18 01:00:00', $tz),
                new \DateTimeImmutable('2026-12-18 07:30:00', $tz),
            ),
        ];
        self::assertSame(45, $calculator->calculate($adultIntrinsicCapSegments, [], isMinor: false, breakMode: BreakCalculationMode::MinuteExact)->statutoryBreakMinutes->toInt());
    }

    public function testOvernightSplitShiftWithIndividuallyDaytimeValidBlocksDoesNotFabricateFakeGap(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('UTC');

        // Regression (28C-Delta Finding 1):
        // Block 1 (20:00-23:55 = 235m) and Block 2 (00:05-04:00 = 235m) each satisfy end > start within
        // their own calendar day, yet span midnight with only a 10-minute (600s < 870s) uncredited gap.
        // Total worked = 470m (> 6h) -> MUST require 30m statutory break in both modes, NEVER 0m!
        $shortGapOvernight = [
            new TimeInterval(
                new \DateTimeImmutable('2026-05-10 20:00:00', $tz),
                new \DateTimeImmutable('2026-05-10 23:55:00', $tz),
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-05-11 00:05:00', $tz),
                new \DateTimeImmutable('2026-05-11 04:00:00', $tz),
            ),
        ];

        $fullResult = $calculator->calculate($shortGapOvernight, [], isMinor: false, breakMode: BreakCalculationMode::FullDeduction);
        $rampResult = $calculator->calculate($shortGapOvernight, [], isMinor: false, breakMode: BreakCalculationMode::MinuteExact);

        self::assertSame(470, $fullResult->grossMinutes->toInt());
        self::assertSame(30, $fullResult->statutoryBreakMinutes->toInt());
        self::assertTrue($fullResult->statutoryBreakWarningTriggered);
        self::assertSame(30, $rampResult->statutoryBreakMinutes->toInt());
        self::assertTrue($rampResult->statutoryBreakWarningTriggered);

        // Same blocks with a 30-minute credited gap across midnight (23:55 -> 00:25) -> 0m remaining statutory break
        $creditedGapOvernight = [
            new TimeInterval(
                new \DateTimeImmutable('2026-05-11 00:25:00', $tz),
                new \DateTimeImmutable('2026-05-11 04:20:00', $tz),
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-05-10 20:00:00', $tz),
                new \DateTimeImmutable('2026-05-10 23:55:00', $tz),
            ),
        ];
        $creditedResult = $calculator->calculate($creditedGapOvernight, [], isMinor: false, breakMode: BreakCalculationMode::MinuteExact);
        self::assertSame(0, $creditedResult->statutoryBreakMinutes->toInt());
        self::assertFalse($creditedResult->statutoryBreakWarningTriggered);
    }

    public function testDaytimeSplitShiftPreservesExact870SecondGapThreshold(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('UTC');

        // 08:00:00-14:00:00 (360m) + 14m 29s (869s < 870s) + 14:14:29-18:14:29 (240m) = 600m -> 45m (gap NOT credited)
        $gap869 = [
            new TimeInterval(
                new \DateTimeImmutable('2026-05-10 08:00:00', $tz),
                new \DateTimeImmutable('2026-05-10 14:00:00', $tz),
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-05-10 14:14:29', $tz),
                new \DateTimeImmutable('2026-05-10 18:14:29', $tz),
            ),
        ];

        // 08:00:00-14:00:00 (360m) + 14m 30s (870s >= 870s) + 14:14:30-18:14:30 (240m) = 600m -> 45m - 14m = 31m
        $gap870 = [
            new TimeInterval(
                new \DateTimeImmutable('2026-05-10 08:00:00', $tz),
                new \DateTimeImmutable('2026-05-10 14:00:00', $tz),
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-05-10 14:14:30', $tz),
                new \DateTimeImmutable('2026-05-10 18:14:30', $tz),
            ),
        ];

        $res869 = $calculator->calculate($gap869, [], isMinor: false, breakMode: BreakCalculationMode::MinuteExact);
        $res870 = $calculator->calculate($gap870, [], isMinor: false, breakMode: BreakCalculationMode::MinuteExact);

        self::assertSame(45, $res869->statutoryBreakMinutes->toInt());
        self::assertSame(31, $res870->statutoryBreakMinutes->toInt());
        self::assertSame(45, $calculator->calculate($gap869, [], isMinor: false, breakMode: BreakCalculationMode::FullDeduction)->statutoryBreakMinutes->toInt());
        self::assertSame(31, $calculator->calculate($gap870, [], isMinor: false, breakMode: BreakCalculationMode::FullDeduction)->statutoryBreakMinutes->toInt());
    }
}
