<?php

declare(strict_types=1);

namespace App\Tests\Unit\TimeTracking;

use App\Contracts\TimeTracking\PlannedShiftForDay;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\TimeTracking\Domain\ClockTargetSource;
use App\TimeTracking\Domain\ContractualClockTargetResolver;
use App\TimeTracking\Domain\LiveDayWorkSummaryCalculator;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use PHPUnit\Framework\TestCase;

final class LiveDayWorkSummaryCalculatorTest extends TestCase
{
    public function testOngoingShiftWithShortSmokeBreakReconcilesGrossBreakNetAndZeroOvertime(): void
    {
        $utc = new \DateTimeZone('UTC');
        $calculator = new LiveDayWorkSummaryCalculator();

        $planned = new PlannedShiftForDay(
            date: '2027-01-11',
            block1StartHour: 8,
            block1StartMinute: 0,
            block1EndHour: 14,
            block1EndMinute: 0,
        );

        $state = new PunchState(
            status: PunchSessionStatus::Working,
            segments: [
                new TimeInterval(new \DateTimeImmutable('2027-01-11 08:00:00', $utc), null),
            ],
            breaks: [
                new TimeInterval(
                    new \DateTimeImmutable('2027-01-11 10:00:00', $utc),
                    new \DateTimeImmutable('2027-01-11 10:05:00', $utc),
                ),
            ],
        );

        $summary = $calculator->calculate(
            state: $state,
            now: new \DateTimeImmutable('2027-01-11 14:05:00', $utc),
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            breakGracePeriodMinutes: 10,
            plannedShift: $planned,
        );

        self::assertSame('08:00 - 14:00', $summary->plannedWindowLabel);
        self::assertSame(360, $summary->plannedTargetNetMinutes);
        self::assertSame(365, $summary->presenceGrossMinutes);
        self::assertSame(5, $summary->stampedBreakMinutes);
        self::assertSame(5, $summary->effectiveBreakMinutes);
        self::assertSame(360, $summary->creditedNetMinutes);
        self::assertSame(0, $summary->overtimeDeltaMinutes);
        self::assertTrue($summary->isLiveProjection);
        self::assertSame('06:05', $summary->presenceGrossFormatted());
        self::assertSame('06:00', $summary->creditedNetFormatted());
        self::assertSame('+00:00', $summary->overtimeDeltaFormatted());
        self::assertSame('neutral', $summary->overtimeStatus());
    }

    public function testOngoingShiftCrossingSixHoursWithoutSufficientBreakDoesNotAutoDeduct(): void
    {
        $utc = new \DateTimeZone('UTC');
        $calculator = new LiveDayWorkSummaryCalculator();

        $planned = new PlannedShiftForDay(
            date: '2027-01-11',
            block1StartHour: 8,
            block1StartMinute: 0,
            block1EndHour: 14,
            block1EndMinute: 0,
        );

        $state = new PunchState(
            status: PunchSessionStatus::Working,
            segments: [
                new TimeInterval(new \DateTimeImmutable('2027-01-11 08:00:00', $utc), null),
            ],
            breaks: [
                new TimeInterval(
                    new \DateTimeImmutable('2027-01-11 10:00:00', $utc),
                    new \DateTimeImmutable('2027-01-11 10:05:00', $utc),
                ),
            ],
        );

        // 08:00 -> 14:35 = 395 min presence, 5 min stamped break -> only actually taken 5 min deducted (no auto top-up!)
        $summary = $calculator->calculate(
            state: $state,
            now: new \DateTimeImmutable('2027-01-11 14:35:00', $utc),
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            breakGracePeriodMinutes: 10,
            plannedShift: $planned,
        );

        self::assertSame(395, $summary->presenceGrossMinutes);
        self::assertSame(5, $summary->stampedBreakMinutes);
        self::assertSame(5, $summary->effectiveBreakMinutes);
        self::assertSame(0, $summary->statutoryBreakTopUpMinutes);
        self::assertSame(390, $summary->creditedNetMinutes);
        self::assertSame(30, $summary->overtimeDeltaMinutes);
        self::assertSame('+00:30', $summary->overtimeDeltaFormatted());
        self::assertSame('positive', $summary->overtimeStatus());
        self::assertTrue($summary->isLiveProjection);
    }

    public function testOngoingBreakIncludesActiveBreakInPresenceAndStampedBreak(): void
    {
        $utc = new \DateTimeZone('UTC');
        $calculator = new LiveDayWorkSummaryCalculator();

        $planned = new PlannedShiftForDay(
            date: '2027-01-11',
            block1StartHour: 8,
            block1StartMinute: 0,
            block1EndHour: 14,
            block1EndMinute: 0,
        );

        $state = new PunchState(
            status: PunchSessionStatus::OnBreak,
            segments: [
                new TimeInterval(new \DateTimeImmutable('2027-01-11 08:00:00', $utc), null),
            ],
            breaks: [
                new TimeInterval(new \DateTimeImmutable('2027-01-11 10:00:00', $utc), null),
            ],
        );

        $summary = $calculator->calculate(
            state: $state,
            now: new \DateTimeImmutable('2027-01-11 10:07:30', $utc),
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            plannedShift: $planned,
        );

        self::assertSame(127, $summary->presenceGrossMinutes);
        self::assertSame(7, $summary->stampedBreakMinutes);
        self::assertSame(7, $summary->effectiveBreakMinutes);
        self::assertSame(120, $summary->creditedNetMinutes);
        self::assertSame(-240, $summary->overtimeDeltaMinutes);
        self::assertSame('-04:00', $summary->overtimeDeltaFormatted());
        self::assertSame('negative', $summary->overtimeStatus());
        self::assertSame(30, $summary->presenceSubminuteSeconds);
        self::assertSame(30, $summary->breakSubminuteSeconds);
        self::assertTrue($summary->isLiveProjection);
    }

    public function testUnplannedDayCreditsEntireNetWorkTimeAsPositiveOvertime(): void
    {
        $utc = new \DateTimeZone('UTC');
        $calculator = new LiveDayWorkSummaryCalculator();

        $state = new PunchState(
            status: PunchSessionStatus::Working,
            segments: [
                new TimeInterval(new \DateTimeImmutable('2027-01-11 09:00:00', $utc), null),
            ],
            breaks: [],
        );

        $summary = $calculator->calculate(
            state: $state,
            now: new \DateTimeImmutable('2027-01-11 11:30:00', $utc),
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            plannedShift: null,
        );

        self::assertSame('Kein Dienst geplant', $summary->plannedWindowLabel);
        self::assertSame(0, $summary->plannedTargetNetMinutes);
        self::assertSame(150, $summary->presenceGrossMinutes);
        self::assertSame(0, $summary->stampedBreakMinutes);
        self::assertSame(0, $summary->effectiveBreakMinutes);
        self::assertSame(150, $summary->creditedNetMinutes);
        self::assertSame(150, $summary->overtimeDeltaMinutes);
        self::assertSame('+02:30', $summary->overtimeDeltaFormatted());
        self::assertSame('positive', $summary->overtimeStatus());
        self::assertTrue($summary->isLiveProjection);
    }

    public function testCheckedOutShortTestPunchesReconcileCleanly(): void
    {
        $utc = new \DateTimeZone('UTC');
        $calculator = new LiveDayWorkSummaryCalculator();

        // Zero-minute punch: 20:42-20:42
        $zeroState = new PunchState(
            status: PunchSessionStatus::CheckedOut,
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2027-01-11 20:42:00', $utc),
                    new \DateTimeImmutable('2027-01-11 20:42:00', $utc),
                ),
            ],
            breaks: [],
        );

        $zeroSummary = $calculator->calculate(
            state: $zeroState,
            now: new \DateTimeImmutable('2027-01-11 20:45:00', $utc),
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            plannedShift: null,
        );

        self::assertSame(0, $zeroSummary->presenceGrossMinutes);
        self::assertSame(0, $zeroSummary->stampedBreakMinutes);
        self::assertSame(0, $zeroSummary->effectiveBreakMinutes);
        self::assertSame(0, $zeroSummary->creditedNetMinutes);
        self::assertSame(0, $zeroSummary->overtimeDeltaMinutes);
        self::assertFalse($zeroSummary->isLiveProjection);

        // Short 4-minute punch with 1-minute break: 20:42-20:46, break 20:43-20:44
        $shortState = new PunchState(
            status: PunchSessionStatus::CheckedOut,
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2027-01-11 20:42:00', $utc),
                    new \DateTimeImmutable('2027-01-11 20:46:00', $utc),
                ),
            ],
            breaks: [
                new TimeInterval(
                    new \DateTimeImmutable('2027-01-11 20:43:00', $utc),
                    new \DateTimeImmutable('2027-01-11 20:44:00', $utc),
                ),
            ],
        );

        $shortSummary = $calculator->calculate(
            state: $shortState,
            now: new \DateTimeImmutable('2027-01-11 20:50:00', $utc),
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            plannedShift: null,
        );

        self::assertSame(4, $shortSummary->presenceGrossMinutes);
        self::assertSame(1, $shortSummary->stampedBreakMinutes);
        self::assertSame(1, $shortSummary->effectiveBreakMinutes);
        self::assertSame(3, $shortSummary->creditedNetMinutes);
        self::assertSame($shortSummary->presenceGrossMinutes - $shortSummary->effectiveBreakMinutes, $shortSummary->creditedNetMinutes);
        self::assertSame(3, $shortSummary->overtimeDeltaMinutes);
        self::assertFalse($shortSummary->isLiveProjection);
    }

    public function testCheckedOutSpontaneousOvertimeWithoutBreakReflectsZeroDeductedBreak(): void
    {
        $utc = new \DateTimeZone('UTC');
        $calculator = new LiveDayWorkSummaryCalculator();

        $planned = new PlannedShiftForDay(
            date: '2027-01-11',
            block1StartHour: 8,
            block1StartMinute: 0,
            block1EndHour: 14,
            block1EndMinute: 0,
        );

        $state = new PunchState(
            status: PunchSessionStatus::CheckedOut,
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2027-01-11 08:00:00', $utc),
                    new \DateTimeImmutable('2027-01-11 14:20:00', $utc),
                ),
            ],
            breaks: [],
        );

        $summary = $calculator->calculate(
            state: $state,
            now: new \DateTimeImmutable('2027-01-11 14:25:00', $utc),
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            plannedShift: $planned,
            spontaneousOvertimeWithoutBreak: true,
            spontaneousOvertimeReason: 'Spontane Gruppenvertretung',
        );

        self::assertSame(380, $summary->presenceGrossMinutes);
        self::assertSame(0, $summary->stampedBreakMinutes);
        self::assertSame(0, $summary->effectiveBreakMinutes);
        self::assertSame(380, $summary->creditedNetMinutes);
        self::assertSame(20, $summary->overtimeDeltaMinutes);
        self::assertFalse($summary->isLiveProjection);
    }

    public function testEarlyArrivalDeficitHintTriggersOnlyWhenPhysicalArrivalIsEarlierAndOvertimeIsNegative(): void
    {
        $utc = new \DateTimeZone('UTC');
        $calculator = new LiveDayWorkSummaryCalculator();

        $planned = new PlannedShiftForDay(
            date: '2027-01-11',
            block1StartHour: 7,
            block1StartMinute: 30,
            block1EndHour: 16,
            block1EndMinute: 0,
        );

        // Arrived physically at 07:15, picked planned start 07:30, took 45m break (12:00-12:45) -> at 16:00 net is 465m vs 480m target (-15m)
        $billedState = new PunchState(
            status: PunchSessionStatus::Working,
            segments: [new TimeInterval(new \DateTimeImmutable('2027-01-11 07:30:00', $utc), null)],
            breaks: [
                new TimeInterval(
                    new \DateTimeImmutable('2027-01-11 12:00:00', $utc),
                    new \DateTimeImmutable('2027-01-11 12:45:00', $utc),
                ),
            ],
        );
        $physicalState = new PunchState(
            status: PunchSessionStatus::Working,
            segments: [new TimeInterval(new \DateTimeImmutable('2027-01-11 07:15:00', $utc), null)],
            breaks: $billedState->breaks,
        );

        $deficitSummary = $calculator->calculate(
            state: $billedState,
            now: new \DateTimeImmutable('2027-01-11 16:00:00', $utc),
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            breakGracePeriodMinutes: 0,
            plannedShift: $planned,
            physicalState: $physicalState,
        );

        self::assertSame(-15, $deficitSummary->overtimeDeltaMinutes);
        self::assertTrue($deficitSummary->showEarlyArrivalDeficitHint);
        self::assertSame('07:15', $deficitSummary->physicalCheckInLabel);
        self::assertSame('07:30', $deficitSummary->billingStartLabel);
        self::assertSame(
            'Hinweis: Ihr physischer Check-in war bereits um 07:15 Uhr (Abrechnungsbeginn aktuell 07:30 Uhr). Falls Sie ab 07:15 Uhr tatsaechlich gearbeitet haben, koennen Sie den Abrechnungsbeginn heute noch innerhalb Ihrer Anwesenheit anpassen.',
            $deficitSummary->earlyArrivalDeficitHintMessage(),
        );

        // Once overtime reaches 0 at 16:15, hint disappears
        $balancedSummary = $calculator->calculate(
            state: $billedState,
            now: new \DateTimeImmutable('2027-01-11 16:15:00', $utc),
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            breakGracePeriodMinutes: 0,
            plannedShift: $planned,
            physicalState: $physicalState,
        );

        self::assertSame(0, $balancedSummary->overtimeDeltaMinutes);
        self::assertFalse($balancedSummary->showEarlyArrivalDeficitHint);
        self::assertNull($balancedSummary->earlyArrivalDeficitHintMessage());
    }

    public function testContractFallbackAndExtraDayOvertimeTargetSources(): void
    {
        $utc = new \DateTimeZone('UTC');
        $calculator = new LiveDayWorkSummaryCalculator();

        $sixHourState = new PunchState(
            status: PunchSessionStatus::CheckedOut,
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2027-01-11 08:00:00', $utc),
                    new \DateTimeImmutable('2027-01-11 14:00:00', $utc),
                ),
            ],
            breaks: [],
        );

        $fallbackSummary = $calculator->calculate(
            state: $sixHourState,
            now: new \DateTimeImmutable('2027-01-11 14:00:00', $utc),
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            plannedShift: null,
            contractDailyTargetNetMinutes: 360,
            targetSource: ClockTargetSource::ContractFallback,
            targetSourceNote: ContractualClockTargetResolver::NOTE_CONTRACT_FALLBACK,
        );

        self::assertSame(ClockTargetSource::ContractFallback, $fallbackSummary->targetSource);
        self::assertSame('Tages-Soll (Vertrag): 06:00', $fallbackSummary->plannedWindowLabel);
        self::assertSame(360, $fallbackSummary->plannedTargetNetMinutes);
        self::assertSame(0, $fallbackSummary->overtimeDeltaMinutes);
        self::assertSame(ContractualClockTargetResolver::NOTE_CONTRACT_FALLBACK, $fallbackSummary->targetSourceNote);

        $extraDaySummary = $calculator->calculate(
            state: $sixHourState,
            now: new \DateTimeImmutable('2027-01-16 14:00:00', $utc),
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            plannedShift: null,
            contractDailyTargetNetMinutes: 0,
            targetSource: ClockTargetSource::ExtraDayOvertime,
            targetSourceNote: ContractualClockTargetResolver::NOTE_EXTRA_DAY_OVERTIME,
        );

        self::assertSame(ClockTargetSource::ExtraDayOvertime, $extraDaySummary->targetSource);
        self::assertSame('Kein Soll (Zusatztag)', $extraDaySummary->plannedWindowLabel);
        self::assertSame(0, $extraDaySummary->plannedTargetNetMinutes);
        self::assertSame(360, $extraDaySummary->overtimeDeltaMinutes);
        self::assertSame('+06:00', $extraDaySummary->overtimeDeltaFormatted());
        self::assertSame(ContractualClockTargetResolver::NOTE_EXTRA_DAY_OVERTIME, $extraDaySummary->targetSourceNote);

        // Planned shift always overrides fallback target source
        $planned = new PlannedShiftForDay(
            date: '2027-01-11',
            block1StartHour: 8,
            block1StartMinute: 0,
            block1EndHour: 13,
            block1EndMinute: 0,
        );
        $plannedSummary = $calculator->calculate(
            state: $sixHourState,
            now: new \DateTimeImmutable('2027-01-11 14:00:00', $utc),
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            plannedShift: $planned,
            contractDailyTargetNetMinutes: 360,
            targetSource: ClockTargetSource::ContractFallback,
        );
        self::assertSame(ClockTargetSource::PlannedShift, $plannedSummary->targetSource);
        self::assertSame('08:00 - 13:00', $plannedSummary->plannedWindowLabel);
        self::assertSame(300, $plannedSummary->plannedTargetNetMinutes);
        self::assertSame(60, $plannedSummary->overtimeDeltaMinutes);
    }
}
