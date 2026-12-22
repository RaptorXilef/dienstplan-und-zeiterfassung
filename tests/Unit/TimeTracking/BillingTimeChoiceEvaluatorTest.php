<?php

declare(strict_types=1);

namespace App\Tests\Unit\TimeTracking;

use App\Contracts\TimeTracking\PlannedShiftForDay;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\TimeTracking\Domain\BillingTimeChoice;
use App\TimeTracking\Domain\BillingTimeChoiceEvaluator;
use App\TimeTracking\Domain\LiveDayWorkSummaryCalculator;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use PHPUnit\Framework\TestCase;

final class BillingTimeChoiceEvaluatorTest extends TestCase
{
    public function testCheckInDeviationAtOrAboveThresholdPromptsPlannedVsPhysical(): void
    {
        $evaluator = new BillingTimeChoiceEvaluator();
        $tz = new \DateTimeZone('UTC');

        $planned = new PlannedShiftForDay(
            date: '2026-06-15',
            block1StartHour: 7,
            block1StartMinute: 30,
            block1EndHour: 16,
            block1EndMinute: 0,
        );

        $prompt = $evaluator->evaluateCheckIn(
            plannedShift: $planned,
            physicalCheckIn: new \DateTimeImmutable('2026-06-15 07:20:00', $tz),
            thresholdMinutes: 5,
        );

        self::assertNotNull($prompt);
        self::assertTrue($prompt->shouldPrompt);
        self::assertSame('07:30', $prompt->plannedStartFormatted);
        self::assertSame('07:20', $prompt->physicalStartFormatted);
        self::assertSame(-10, $prompt->deviationMinutes);
        self::assertSame(10, $prompt->absoluteDeviationMinutes);
        self::assertStringContainsString('07:30', $prompt->plannedOptionLabel);
        self::assertStringContainsString('07:20', $prompt->physicalOptionLabel);
    }

    public function testCheckInWithinThresholdDoesNotNag(): void
    {
        $evaluator = new BillingTimeChoiceEvaluator();
        $tz = new \DateTimeZone('UTC');

        $planned = new PlannedShiftForDay(
            date: '2026-06-15',
            block1StartHour: 8,
            block1StartMinute: 0,
            block1EndHour: 14,
            block1EndMinute: 0,
        );

        $prompt = $evaluator->evaluateCheckIn(
            plannedShift: $planned,
            physicalCheckIn: new \DateTimeImmutable('2026-06-15 07:58:00', $tz),
            thresholdMinutes: 5,
        );

        self::assertNotNull($prompt);
        self::assertFalse($prompt->shouldPrompt);
        self::assertSame(2, $prompt->absoluteDeviationMinutes);
    }

    public function testCheckOutWhenBothStartAndEndDeviatedOffersAllFourCombinations(): void
    {
        $evaluator = new BillingTimeChoiceEvaluator();
        $tz = new \DateTimeZone('UTC');

        $planned = new PlannedShiftForDay(
            date: '2026-06-15',
            block1StartHour: 8,
            block1StartMinute: 0,
            block1EndHour: 14,
            block1EndMinute: 0,
        );

        $prompt = $evaluator->evaluateCheckOut(
            plannedShift: $planned,
            physicalCheckIn: new \DateTimeImmutable('2026-06-15 07:50:00', $tz),
            physicalCheckOut: new \DateTimeImmutable('2026-06-15 14:20:00', $tz),
            previousStartChoice: BillingTimeChoice::Planned,
            thresholdMinutes: 5,
            stampedBreakMinutes: 0,
            isMinor: false,
        );

        self::assertNotNull($prompt);
        self::assertTrue($prompt->shouldPrompt);
        self::assertTrue($prompt->startDeviated);
        self::assertTrue($prompt->endDeviated);
        self::assertTrue($prompt->canUseSpontaneousOvertimeWithoutBreak);
        self::assertCount(4, $prompt->options);

        self::assertSame('planned:planned', $prompt->options[0]->key);
        self::assertSame('08:00 - 14:00', $prompt->options[0]->rangeLabel);
        self::assertFalse($prompt->options[0]->exceedsPlannedShift);
        self::assertFalse($prompt->options[0]->crossesStatutoryBreakThreshold);
        self::assertTrue($prompt->options[0]->isDefault);

        self::assertSame('physical:physical', $prompt->options[1]->key);
        self::assertSame('07:50 - 14:20', $prompt->options[1]->rangeLabel);
        self::assertTrue($prompt->options[1]->exceedsPlannedShift);
        self::assertTrue($prompt->options[1]->crossesStatutoryBreakThreshold);

        self::assertSame('planned:physical', $prompt->options[2]->key);
        self::assertSame('08:00 - 14:20', $prompt->options[2]->rangeLabel);
        self::assertTrue($prompt->options[2]->exceedsPlannedShift);
        self::assertTrue($prompt->options[2]->crossesStatutoryBreakThreshold);

        self::assertSame('physical:planned', $prompt->options[3]->key);
        self::assertSame('07:50 - 14:00', $prompt->options[3]->rangeLabel);
        self::assertTrue($prompt->options[3]->exceedsPlannedShift);
        self::assertTrue($prompt->options[3]->crossesStatutoryBreakThreshold);
    }

    public function testCheckOutWhenOnlyEndDeviatedOffersTwoOptions(): void
    {
        $evaluator = new BillingTimeChoiceEvaluator();
        $tz = new \DateTimeZone('UTC');

        $planned = new PlannedShiftForDay(
            date: '2026-06-15',
            block1StartHour: 8,
            block1StartMinute: 0,
            block1EndHour: 16,
            block1EndMinute: 0,
        );

        $prompt = $evaluator->evaluateCheckOut(
            plannedShift: $planned,
            physicalCheckIn: new \DateTimeImmutable('2026-06-15 08:00:00', $tz),
            physicalCheckOut: new \DateTimeImmutable('2026-06-15 16:20:00', $tz),
            previousStartChoice: BillingTimeChoice::Physical,
            thresholdMinutes: 5,
            stampedBreakMinutes: 30,
            isMinor: false,
        );

        self::assertNotNull($prompt);
        self::assertTrue($prompt->shouldPrompt);
        self::assertFalse($prompt->startDeviated);
        self::assertTrue($prompt->endDeviated);
        self::assertFalse($prompt->canUseSpontaneousOvertimeWithoutBreak);
        self::assertCount(2, $prompt->options);
        self::assertSame('08:00 - 16:00', $prompt->options[0]->rangeLabel);
        self::assertSame('08:00 - 16:20', $prompt->options[1]->rangeLabel);
    }

    public function testCheckOutWithinThresholdSuppressesPrompt(): void
    {
        $evaluator = new BillingTimeChoiceEvaluator();
        $tz = new \DateTimeZone('UTC');

        $planned = new PlannedShiftForDay(
            date: '2026-06-15',
            block1StartHour: 8,
            block1StartMinute: 0,
            block1EndHour: 14,
            block1EndMinute: 0,
        );

        $prompt = $evaluator->evaluateCheckOut(
            plannedShift: $planned,
            physicalCheckIn: new \DateTimeImmutable('2026-06-15 07:58:00', $tz),
            physicalCheckOut: new \DateTimeImmutable('2026-06-15 14:03:00', $tz),
            previousStartChoice: BillingTimeChoice::Physical,
            thresholdMinutes: 5,
        );

        self::assertNotNull($prompt);
        self::assertFalse($prompt->shouldPrompt);
        self::assertCount(1, $prompt->options);
    }

    public function testResolveBilledSegmentAppliesChosenStartAndEnd(): void
    {
        $evaluator = new BillingTimeChoiceEvaluator();
        $tz = new \DateTimeZone('UTC');

        $planned = new PlannedShiftForDay(
            date: '2026-06-15',
            block1StartHour: 8,
            block1StartMinute: 0,
            block1EndHour: 14,
            block1EndMinute: 0,
        );

        $segment = $evaluator->resolveBilledSegment(
            physicalStart: new \DateTimeImmutable('2026-06-15 07:50:00', $tz),
            physicalEnd: new \DateTimeImmutable('2026-06-15 14:20:00', $tz),
            plannedShift: $planned,
            startChoice: BillingTimeChoice::Planned,
            endChoice: BillingTimeChoice::Physical,
        );

        self::assertSame('08:00', $segment->startAt->format('H:i'));
        self::assertSame('14:20', $segment->endAt?->format('H:i'));
        self::assertSame(380, $segment->durationMinutes());
    }

    public function testFlextimeDaySuppressesCheckInAndCheckOutPromptsWhileKeepingStatutoryBreaksAndTarget(): void
    {
        $evaluator = new BillingTimeChoiceEvaluator();
        $tz = new \DateTimeZone('UTC');

        $hypotheticalShift = new PlannedShiftForDay(
            date: '2026-06-15',
            block1StartHour: 8,
            block1StartMinute: 0,
            block1EndHour: 16,
            block1EndMinute: 30,
        );

        // Even with a large early/late deviation, flextime suppresses both prompts completely
        self::assertNull($evaluator->evaluateCheckIn(
            plannedShift: $hypotheticalShift,
            physicalCheckIn: new \DateTimeImmutable('2026-06-15 07:10:00', $tz),
            thresholdMinutes: 5,
            isFlextimeDay: true,
        ));

        self::assertNull($evaluator->evaluateCheckOut(
            plannedShift: $hypotheticalShift,
            physicalCheckIn: new \DateTimeImmutable('2026-06-15 07:10:00', $tz),
            physicalCheckOut: new \DateTimeImmutable('2026-06-15 17:45:00', $tz),
            previousStartChoice: BillingTimeChoice::Physical,
            thresholdMinutes: 5,
            stampedBreakMinutes: 0,
            isMinor: false,
            isFlextimeDay: true,
        ));

        // Live summary shows contractual daily target (08:00) AND still enforces ArbZG 30 min mandatory break after >6h!
        $summaryCalculator = new LiveDayWorkSummaryCalculator();
        $state = new PunchState(
            status: PunchSessionStatus::CheckedOut,
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-06-15 08:00:00', $tz),
                    new \DateTimeImmutable('2026-06-15 16:30:00', $tz),
                ),
            ],
            breaks: [],
        );

        $summary = $summaryCalculator->calculate(
            state: $state,
            now: new \DateTimeImmutable('2026-06-15 16:30:00', $tz),
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            plannedShift: null,
            isFlextimeDay: true,
            flextimeDailyTargetNetMinutes: 480,
            flextimeLabel: 'Homeoffice',
        );

        self::assertSame('Gleitzeit - Homeoffice (Soll: 08:00)', $summary->plannedWindowLabel);
        self::assertSame(480, $summary->plannedTargetNetMinutes);
        self::assertSame(30, $summary->statutoryBreakMinutes);
        self::assertSame(0, $summary->statutoryBreakTopUpMinutes);
        self::assertSame(0, $summary->effectiveBreakMinutes);
        self::assertSame(510, $summary->creditedNetMinutes);
        self::assertSame(30, $summary->overtimeDeltaMinutes);
    }
}
