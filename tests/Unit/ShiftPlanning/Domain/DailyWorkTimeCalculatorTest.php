<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\ScheduleCodeOrigin;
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

    public function testCompositeNotesCalculateWorkTimeAndBreakExemptionsCorrectly(): void
    {
        // "MPA | DB | Jour-Fixe": normal work hours with regular 30m break
        $infoResult = $this->calculator->calculate(
            entry: new DailyShiftEntry(
                firstBlock: TimeRange::fromStrings('08:00', '16:30'),
                note: 'MPA | DB | Jour-Fixe',
            ),
            dailyTarget: Minutes::fromHours(8),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(510, $infoResult->grossTime->value);
        self::assertSame(30, $infoResult->breakTime->value);
        self::assertSame(480, $infoResult->netTime->value);
        self::assertSame(AbsenceCategory::InfoOnly, $infoResult->absenceCategory);

        // "ohnePause | Dienstberatung": 0m break, full 8h30 net
        $noBreakResult = $this->calculator->calculate(
            entry: new DailyShiftEntry(
                firstBlock: TimeRange::fromStrings('08:00', '16:30'),
                note: 'ohnePause | Dienstberatung',
            ),
            dailyTarget: Minutes::fromHours(8),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(510, $noBreakResult->grossTime->value);
        self::assertSame(0, $noBreakResult->breakTime->value);
        self::assertSame(510, $noBreakResult->netTime->value);

        // "W1 | Urlaub 0,5" + 4h work -> 8h gross, 0m break, 8h net
        $partialResult = $this->calculator->calculate(
            entry: new DailyShiftEntry(
                firstBlock: TimeRange::fromStrings('08:00', '12:00'),
                note: 'W1 | Urlaub 0,5',
            ),
            dailyTarget: Minutes::fromHours(8),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(480, $partialResult->grossTime->value);
        self::assertSame(0, $partialResult->breakTime->value);
        self::assertSame(480, $partialResult->netTime->value);
        self::assertSame(AbsenceCategory::PartialHalf, $partialResult->absenceCategory);
    }

    public function testThreeActualCorrectionBlocksOverridePlanAndComputeExactNineHoursFifteenNet(): void
    {
        $entry = new DailyShiftEntry(
            firstBlock: TimeRange::fromStrings('08:00', '14:00'),
            actualFirstBlock: TimeRange::fromStrings('07:30', '13:30'),
            actualSecondBlock: TimeRange::fromStrings('14:00', '16:00'),
            actualAdditionalBlocks: [
                TimeRange::fromStrings('16:15', '17:30'),
            ],
        );

        $result = $this->calculator->calculate(
            entry: $entry,
            dailyTarget: Minutes::fromHours(8),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );

        // Original planned block remains untouched
        self::assertNotNull($entry->firstBlock);
        self::assertSame('08:00', $entry->firstBlock->start->format());
        self::assertSame('14:00', $entry->firstBlock->end->format());
        self::assertCount(3, $entry->allEffectiveBlocks());

        // 360m + 120m + 75m = 555m (9h15); gaps 30m + 15m = 45m fully cover statutory 45m break -> 0m extra break
        self::assertSame(555, $result->workedTime->value);
        self::assertSame(555, $result->grossTime->value);
        self::assertSame(0, $result->automaticBreakTime->value);
        self::assertSame(0, $result->breakTime->value);
        self::assertSame(555, $result->netTime->value);
    }

    public function testCustomScheduleCodesApplyHintPaidNeutralAndPartialEffects(): void
    {
        $customCatalog = ScheduleCodeCatalog::merge(
            carrierCodes: [
                new ScheduleCodeDefinition(
                    id: '019b1000-0000-7000-8000-000000000301',
                    code: 'FOBI',
                    fullName: 'Fortbildung extern',
                    effect: ScheduleCodeEffect::PaidNeutralDay,
                    counter: ScheduleCodeCounter::None,
                    absenceFraction: 1.0,
                    origin: ScheduleCodeOrigin::Carrier,
                ),
            ],
            facilityCodes: [
                new ScheduleCodeDefinition(
                    id: '019b1000-0000-7000-8000-000000000302',
                    code: 'ORGA',
                    fullName: 'Teamtag-Orga',
                    effect: ScheduleCodeEffect::HintOnly,
                    origin: ScheduleCodeOrigin::Facility,
                ),
                new ScheduleCodeDefinition(
                    id: '019b1000-0000-7000-8000-000000000303',
                    code: 'AU0,5',
                    fullName: 'Halber Sonderurlaub',
                    effect: ScheduleCodeEffect::PartialPaidAbsence,
                    counter: ScheduleCodeCounter::Urlaub,
                    counterDelta: 0.5,
                    absenceFraction: 0.5,
                    origin: ScheduleCodeOrigin::Facility,
                ),
            ],
        );

        $customCalculator = new DailyWorkTimeCalculator(customCatalog: $customCatalog);

        // 1. HintOnly ("ORGA"): zero overtime/counter distortion; regular work + break apply normally
        $orgaResult = $customCalculator->calculate(
            entry: new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30'), note: 'ORGA'),
            dailyTarget: Minutes::fromHours(8),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(510, $orgaResult->grossTime->value);
        self::assertSame(30, $orgaResult->breakTime->value);
        self::assertSame(480, $orgaResult->netTime->value);
        self::assertSame(AbsenceCategory::InfoOnly, $orgaResult->absenceCategory);

        // 2. PaidNeutralDay ("FOBI") without work -> daily target credited (+/- 0)
        $fobiNeutral = $customCalculator->calculate(
            entry: new DailyShiftEntry(note: 'FOBI'),
            dailyTarget: Minutes::fromHours(8),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(480, $fobiNeutral->grossTime->value);
        self::assertSame(0, $fobiNeutral->breakTime->value);
        self::assertSame(480, $fobiNeutral->netTime->value);

        // 3. PaidNeutralDay ("FOBI") WITH extra work hours -> extra work adds on top!
        $fobiWithWork = $customCalculator->calculate(
            entry: new DailyShiftEntry(firstBlock: TimeRange::fromStrings('14:00', '16:00'), note: 'FOBI'),
            dailyTarget: Minutes::fromHours(8),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(600, $fobiWithWork->grossTime->value);
        self::assertSame(0, $fobiWithWork->breakTime->value);
        self::assertSame(600, $fobiWithWork->netTime->value);

        // 4. PartialPaidAbsence ("AU0,5") without work -> 0.5 * dailyTarget (240m -> -4h delta)
        $partialNoWork = $customCalculator->calculate(
            entry: new DailyShiftEntry(note: 'AU0,5'),
            dailyTarget: Minutes::fromHours(8),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(240, $partialNoWork->netTime->value);

        // 5. PartialPaidAbsence ("AU0,5" and built-in "U0,5") with 4h work -> 8h net (+/- 0)
        $partialWithWork = $customCalculator->calculate(
            entry: new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '12:00'), note: 'AU0,5'),
            dailyTarget: Minutes::fromHours(8),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(480, $partialWithWork->netTime->value);

        $builtInCompactHalf = $customCalculator->calculate(
            entry: new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '12:00'), note: 'U0,5'),
            dailyTarget: Minutes::fromHours(8),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(480, $builtInCompactHalf->netTime->value);
    }

    public function testTrackedWorkTimeAlwaysWinsOnHoFobiBsItMpaAndUnstampedWorkLikeDaysCreditFullTarget(): void
    {
        // 1. Tracked punches on HO day (08:00-17:00, 30m effective break -> 510m net = +30m vs 8h target)
        $trackedHo = $this->calculator->calculate(
            entry: new DailyShiftEntry(
                firstBlock: TimeRange::fromStrings('08:00', '17:00'),
                note: 'HO',
                manualBreakCorrection: Minutes::fromInt(30),
                isTrackedWorkTime: true,
            ),
            dailyTarget: Minutes::fromHours(8),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(540, $trackedHo->workedTime->value);
        self::assertSame(540, $trackedHo->grossTime->value);
        self::assertSame(30, $trackedHo->breakTime->value);
        self::assertSame(510, $trackedHo->netTime->value);

        // 2. Tracked punches on composite "MPA | Fobi" (2 blocks: 08:00-12:00 + 12:30-16:00 = 450m, 0m extra break -> 450m net)
        $trackedFobi = $this->calculator->calculate(
            entry: new DailyShiftEntry(
                firstBlock: TimeRange::fromStrings('08:00', '12:00'),
                secondBlock: TimeRange::fromStrings('12:30', '16:00'),
                note: 'MPA | Fobi',
                isTrackedWorkTime: true,
            ),
            dailyTarget: Minutes::fromHours(8),
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(450, $trackedFobi->grossTime->value);
        self::assertSame(0, $trackedFobi->breakTime->value);
        self::assertSame(450, $trackedFobi->netTime->value);

        // 3. Unstamped HO / Fobi / MPA / IT days credit full contractual daily target with 0 break (+/- 0)
        foreach (['HO', 'Fobi', 'MPA', 'IT'] as $code) {
            $unstamped = $this->calculator->calculate(
                entry: new DailyShiftEntry(note: $code),
                dailyTarget: Minutes::fromHours(8),
                isYouth: false,
                breakMode: BreakCalculationMode::MinuteExact,
            );
            self::assertSame(480, $unstamped->grossTime->value, 'Expected full target for unstamped '.$code);
            self::assertSame(0, $unstamped->breakTime->value, 'Expected 0 break for unstamped '.$code);
            self::assertSame(480, $unstamped->netTime->value, 'Expected 480m net for unstamped '.$code);
        }
    }
}
