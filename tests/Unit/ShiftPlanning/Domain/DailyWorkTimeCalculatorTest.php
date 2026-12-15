<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\TimeRange;
use App\ShiftPlanning\Domain\AbsenceCategory;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\DailyShiftEntry;
use App\ShiftPlanning\Domain\DailyWorkTimeCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DailyWorkTimeCalculatorTest extends TestCase
{
    private DailyWorkTimeCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new DailyWorkTimeCalculator();
    }

    public function testRegularWorkdayWithManualDecimalAndTimeCorrections(): void
    {
        $entry = new DailyShiftEntry(
            firstBlock: TimeRange::fromStrings('08:00', '16:30'),
            note: 'DB',
            manualOvertimeCorrectionDecimalHours: 0.5,
            manualOvertimeCorrectionTime: Minutes::fromInt(-15),
        );

        $result = $this->calculator->calculate(
            entry: $entry,
            dailyTarget: Minutes::fromHours(8),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );

        // Worked 8:30 (510), Auto break 30, Manual correction +30 - 15 = +15 -> Net 495 (8:15)
        self::assertSame(510, $result->workedTime->value);
        self::assertSame(510, $result->grossTime->value);
        self::assertSame(30, $result->breakTime->value);
        self::assertSame(15, $result->manualCorrectionTime->value);
        self::assertSame(495, $result->netTime->value);
        self::assertSame(AbsenceCategory::InfoOnly, $result->absenceCategory);
    }

    public function testFacilityHolidayOverridesShiftAndGivesDailyTargetWithoutBreak(): void
    {
        $entry = new DailyShiftEntry(
            facilityDayInfo: 'Feiertag',
        );

        $result = $this->calculator->calculate(
            entry: $entry,
            dailyTarget: Minutes::fromInt(473),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );

        self::assertSame(0, $result->workedTime->value);
        self::assertSame(473, $result->grossTime->value);
        self::assertSame(0, $result->breakTime->value);
        self::assertSame(473, $result->netTime->value);
    }

    public function testFullPaidAbsenceGivesDailyTargetWithoutBreak(): void
    {
        $entry = new DailyShiftEntry(note: 'Urlaub');

        $result = $this->calculator->calculate(
            entry: $entry,
            dailyTarget: Minutes::fromHours(8),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );

        self::assertSame(480, $result->grossTime->value);
        self::assertSame(0, $result->breakTime->value);
        self::assertSame(480, $result->netTime->value);
        self::assertSame(AbsenceCategory::FullPaid, $result->absenceCategory);
    }

    #[DataProvider('providePartialAbsenceCases')]
    public function testPartialAbsencesAddWorkedHoursAndApplyBreakOnlyToWorkedTime(
        string $note,
        string $start,
        string $end,
        int $expectedGross,
        int $expectedBreak,
        int $expectedNet,
    ): void {
        $entry = new DailyShiftEntry(
            firstBlock: TimeRange::fromStrings($start, $end),
            note: $note,
        );

        $result = $this->calculator->calculate(
            entry: $entry,
            dailyTarget: Minutes::fromHours(8),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );

        self::assertSame($expectedGross, $result->grossTime->value);
        self::assertSame($expectedBreak, $result->breakTime->value);
        self::assertSame($expectedNet, $result->netTime->value);
    }

    /**
     * @return iterable<string, array{string, string, string, int, int, int}>
     */
    public static function providePartialAbsenceCases(): iterable
    {
        // Daily target = 480 min (8h)
        yield 'U 0,5 + 4h work = 8h gross, 0 break, 8h net' => ['U 0,5', '08:00', '12:00', 480, 0, 480];
        yield 'U 0,50 + 4h work = 8h gross, 0 break, 8h net' => ['U 0,50', '08:00', '12:00', 480, 0, 480];
        yield 'AZV 0,25 + 6h30 work = 8h30 gross, 30m break, 8h net' => ['AZV 0,25', '08:00', '14:30', 510, 30, 480];
        yield 'RT 0,75 + 2h work = 8h gross, 0 break, 8h net' => ['RT 0,75', '08:00', '10:00', 480, 0, 480];
    }

    #[DataProvider('provideZeroHourCodes')]
    public function testZeroHourCodesYieldZeroGrossAndZeroBreak(string $note): void
    {
        $entry = new DailyShiftEntry(note: $note);

        $result = $this->calculator->calculate(
            entry: $entry,
            dailyTarget: Minutes::fromHours(8),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );

        self::assertSame(0, $result->grossTime->value);
        self::assertSame(0, $result->breakTime->value);
        self::assertSame(0, $result->netTime->value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideZeroHourCodes(): iterable
    {
        yield 'Ueberstunden' => ['Ueberstunden'];
        yield 'Mehrzeit' => ['Mehrzeit'];
        yield 'UeS' => ['ÜS'];
        yield 'Fehlt unentschuldigt' => ['Fehlt unentschuldigt'];
        yield 'Schule' => ['Schule'];
        yield 'S' => ['S'];
        yield 'Frei' => ['Frei'];
    }

    public function testTier2ActualCorrectionOverridesCalculationWhileKeepingPlannedBlockUntouched(): void
    {
        $plannedBlock = TimeRange::fromStrings('08:00', '14:00');
        $actualBlock = TimeRange::fromStrings('08:00', '14:30');

        $entry = new DailyShiftEntry(
            firstBlock: $plannedBlock,
            actualFirstBlock: $actualBlock,
            actualBreakCorrection: Minutes::fromInt(-30),
        );

        $result = $this->calculator->calculate(
            entry: $entry,
            dailyTarget: Minutes::fromHours(6),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );

        // Original planned block remains 08:00-14:00 untouched
        self::assertNotNull($entry->firstBlock);
        self::assertSame('08:00', $entry->firstBlock->start->format());
        self::assertSame('14:00', $entry->firstBlock->end->format());
        self::assertTrue($entry->hasActualOverride());

        // Calculation uses actual block (08:00-14:30 = 390 min) with actual break correction (-30 -> 0m break) -> 390 min net (+30 min over 6h target)
        self::assertSame(390, $result->workedTime->value);
        self::assertSame(30, $result->automaticBreakTime->value);
        self::assertSame(0, $result->breakTime->value);
        self::assertSame(390, $result->netTime->value);
    }

    public function testThreeBlockWorkdaySumsAllBlocksAndCreditsQualifyingInterruptions(): void
    {
        $entry = new DailyShiftEntry(
            firstBlock: TimeRange::fromStrings('07:30', '13:30'),
            secondBlock: TimeRange::fromStrings('14:00', '16:00'),
            additionalBlocks: [
                TimeRange::fromStrings('16:15', '17:30'),
            ],
        );

        $result = $this->calculator->calculate(
            entry: $entry,
            dailyTarget: Minutes::fromHours(8),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );

        self::assertSame(555, $result->workedTime->value);
        self::assertSame(555, $result->grossTime->value);
        self::assertSame(0, $result->automaticBreakTime->value);
        self::assertSame(0, $result->breakTime->value);
        self::assertSame(555, $result->netTime->value);
    }
}
