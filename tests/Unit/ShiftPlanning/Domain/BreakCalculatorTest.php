<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\TimeRange;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\BreakCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BreakCalculatorTest extends TestCase
{
    private BreakCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new BreakCalculator();
    }

    #[DataProvider('provideAdultAndYouthThresholdCases')]
    public function testSingleShiftThresholdsBothModes(
        string $start,
        string $end,
        bool $isYouth,
        BreakCalculationMode $mode,
        int $expectedBreakMinutes,
    ): void {
        $result = $this->calculator->calculate(
            firstBlock: TimeRange::fromStrings($start, $end),
            secondBlock: null,
            isYouth: $isYouth,
            mode: $mode,
        );

        self::assertSame($expectedBreakMinutes, $result->automaticBreak->value);
        self::assertSame($expectedBreakMinutes, $result->totalBreak->value);
    }

    /**
     * @return iterable<string, array{string, string, bool, BreakCalculationMode, int}>
     */
    public static function provideAdultAndYouthThresholdCases(): iterable
    {
        // Adults - MinuteExact (Variante 1)
        yield 'adult minute_exact 6:00' => ['08:00', '14:00', false, BreakCalculationMode::MinuteExact, 0];
        yield 'adult minute_exact 6:01' => ['08:00', '14:01', false, BreakCalculationMode::MinuteExact, 1];
        yield 'adult minute_exact 6:15' => ['08:00', '14:15', false, BreakCalculationMode::MinuteExact, 15];
        yield 'adult minute_exact 6:30' => ['08:00', '14:30', false, BreakCalculationMode::MinuteExact, 30];
        yield 'adult minute_exact 8:00' => ['08:00', '16:00', false, BreakCalculationMode::MinuteExact, 30];
        yield 'adult minute_exact 9:00' => ['08:00', '17:00', false, BreakCalculationMode::MinuteExact, 30];
        yield 'adult minute_exact 9:01' => ['08:00', '17:01', false, BreakCalculationMode::MinuteExact, 31];
        yield 'adult minute_exact 9:14' => ['08:00', '17:14', false, BreakCalculationMode::MinuteExact, 44];
        yield 'adult minute_exact 9:15' => ['08:00', '17:15', false, BreakCalculationMode::MinuteExact, 45];
        yield 'adult minute_exact 10:00' => ['08:00', '18:00', false, BreakCalculationMode::MinuteExact, 45];

        // Adults - FullDeduction (Variante 2)
        yield 'adult full_deduction 6:00' => ['08:00', '14:00', false, BreakCalculationMode::FullDeduction, 0];
        yield 'adult full_deduction 6:01' => ['08:00', '14:01', false, BreakCalculationMode::FullDeduction, 30];
        yield 'adult full_deduction 6:30' => ['08:00', '14:30', false, BreakCalculationMode::FullDeduction, 30];
        yield 'adult full_deduction 9:00' => ['08:00', '17:00', false, BreakCalculationMode::FullDeduction, 30];
        yield 'adult full_deduction 9:01' => ['08:00', '17:01', false, BreakCalculationMode::FullDeduction, 45];
        yield 'adult full_deduction 9:15' => ['08:00', '17:15', false, BreakCalculationMode::FullDeduction, 45];

        // Youth (< 18, JArbSchG) - MinuteExact (Variante 1)
        yield 'youth minute_exact 4:30' => ['08:00', '12:30', true, BreakCalculationMode::MinuteExact, 0];
        yield 'youth minute_exact 4:31' => ['08:00', '12:31', true, BreakCalculationMode::MinuteExact, 1];
        yield 'youth minute_exact 4:45' => ['08:00', '12:45', true, BreakCalculationMode::MinuteExact, 15];
        yield 'youth minute_exact 5:00' => ['08:00', '13:00', true, BreakCalculationMode::MinuteExact, 30];
        yield 'youth minute_exact 6:00' => ['08:00', '14:00', true, BreakCalculationMode::MinuteExact, 30];
        yield 'youth minute_exact 6:01' => ['08:00', '14:01', true, BreakCalculationMode::MinuteExact, 31];
        yield 'youth minute_exact 6:30' => ['08:00', '14:30', true, BreakCalculationMode::MinuteExact, 60];
        yield 'youth minute_exact 8:00' => ['08:00', '16:00', true, BreakCalculationMode::MinuteExact, 60];

        // Youth (< 18, JArbSchG) - FullDeduction (Variante 2)
        yield 'youth full_deduction 4:30' => ['08:00', '12:30', true, BreakCalculationMode::FullDeduction, 0];
        yield 'youth full_deduction 4:31' => ['08:00', '12:31', true, BreakCalculationMode::FullDeduction, 30];
        yield 'youth full_deduction 5:00' => ['08:00', '13:00', true, BreakCalculationMode::FullDeduction, 30];
        yield 'youth full_deduction 6:00' => ['08:00', '14:00', true, BreakCalculationMode::FullDeduction, 30];
        yield 'youth full_deduction 6:01' => ['08:00', '14:01', true, BreakCalculationMode::FullDeduction, 60];
        yield 'youth full_deduction 6:30' => ['08:00', '14:30', true, BreakCalculationMode::FullDeduction, 60];
    }

    public function testExplicitGapSecondsThreshold870(): void
    {
        // @phpstan-ignore staticMethod.alreadyNarrowedType
        self::assertSame(870, BreakCalculator::MIN_CREDITED_GAP_SECONDS);
        self::assertFalse($this->calculator->isGapCredited(869));
        self::assertTrue($this->calculator->isGapCredited(870));
    }

    public function testSplitShiftGap14MinNotCreditedVs15MinCreditedForAdults(): void
    {
        // Both blocks < 6:00 h (3:30 + 3:30 = 7:00 h -> 30 min table break)
        $with14MinGap = $this->calculator->calculate(
            firstBlock: TimeRange::fromStrings('08:00', '11:30'),
            secondBlock: TimeRange::fromStrings('11:44', '15:14'),
            isYouth: false,
            mode: BreakCalculationMode::MinuteExact,
        );

        self::assertSame(30, $with14MinGap->automaticBreak->value);

        $with15MinGap = $this->calculator->calculate(
            firstBlock: TimeRange::fromStrings('08:00', '11:30'),
            secondBlock: TimeRange::fromStrings('11:45', '15:15'),
            isYouth: false,
            mode: BreakCalculationMode::MinuteExact,
        );

        self::assertSame(15, $with15MinGap->automaticBreak->value);

        $with35MinGap = $this->calculator->calculate(
            firstBlock: TimeRange::fromStrings('08:00', '11:30'),
            secondBlock: TimeRange::fromStrings('12:05', '15:35'),
            isYouth: false,
            mode: BreakCalculationMode::MinuteExact,
        );

        self::assertSame(0, $with35MinGap->automaticBreak->value);
    }

    public function testSplitShiftCaseBWhenOneBlockReachesThreshold(): void
    {
        // Adult: Block 1 = 6:00 h (360m) + 10m uncredited gap + Block 2 = 2:00 h (120m) = 480m -> 30 min statutory break
        $exactSixHoursBlock = $this->calculator->calculate(
            firstBlock: TimeRange::fromStrings('08:00', '14:00'),
            secondBlock: TimeRange::fromStrings('14:10', '16:10'),
            isYouth: false,
            mode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(30, $exactSixHoursBlock->automaticBreak->value);

        // Adult: Block 1 = 6:30 h (30 min), Block 2 = 6:30 h (30 min) -> capped at 45 min
        $adultCapped = $this->calculator->calculate(
            firstBlock: TimeRange::fromStrings('06:00', '12:30'),
            secondBlock: TimeRange::fromStrings('13:00', '19:30'),
            isYouth: false,
            mode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(45, $adultCapped->automaticBreak->value);

        // Youth: Block 1 = 6:30 h (60 min), Block 2 = 5:00 h (30 min) -> capped at 60 min
        $youthCapped = $this->calculator->calculate(
            firstBlock: TimeRange::fromStrings('06:00', '12:30'),
            secondBlock: TimeRange::fromStrings('13:00', '18:00'),
            isYouth: true,
            mode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(60, $youthCapped->automaticBreak->value);
    }

    #[DataProvider('provideSplitShiftUnifiedFormulaCases')]
    public function testSplitShiftUnifiedFormulaPreservesStatutoryBreak(
        string $firstStart,
        string $firstEnd,
        string $secondStart,
        string $secondEnd,
        bool $isYouth,
        BreakCalculationMode $mode,
        int $expectedBreakMinutes,
    ): void {
        $result = $this->calculator->calculate(
            firstBlock: TimeRange::fromStrings($firstStart, $firstEnd),
            secondBlock: TimeRange::fromStrings($secondStart, $secondEnd),
            isYouth: $isYouth,
            mode: $mode,
        );

        self::assertSame($expectedBreakMinutes, $result->automaticBreak->value);
    }

    /**
     * @return iterable<string, array{string, string, string, string, bool, BreakCalculationMode, int}>
     */
    public static function provideSplitShiftUnifiedFormulaCases(): iterable
    {
        // Adult 360 + 10m gap + 240 = 600m -> 45m in both modes
        yield 'adult 360+10m+240 FullDeduction' => ['06:00', '12:00', '12:10', '16:10', false, BreakCalculationMode::FullDeduction, 45];
        yield 'adult 360+10m+240 MinuteExact' => ['06:00', '12:00', '12:10', '16:10', false, BreakCalculationMode::MinuteExact, 45];
        // Adult 360 + 30m credited gap + 240 = 600m -> 45 - 30 = 15m in both modes
        yield 'adult 360+30m+240 FullDeduction' => ['06:00', '12:00', '12:30', '16:30', false, BreakCalculationMode::FullDeduction, 15];
        yield 'adult 360+30m+240 MinuteExact' => ['06:00', '12:00', '12:30', '16:30', false, BreakCalculationMode::MinuteExact, 15];
        // Adult 365 + 10m gap + 240 = 605m -> 45m in both modes
        yield 'adult 365+10m+240 FullDeduction' => ['06:00', '12:05', '12:15', '16:15', false, BreakCalculationMode::FullDeduction, 45];
        yield 'adult 365+10m+240 MinuteExact' => ['06:00', '12:05', '12:15', '16:15', false, BreakCalculationMode::MinuteExact, 45];
        // Adult 390 + 45m credited gap + 150 = 540m (day=30, gap=45 -> gapReduced=0, intrinsic=30 -> max(30, 0) = 30m)
        yield 'adult intrinsic dominates over gap-reduced day break' => ['06:00', '12:30', '13:15', '15:45', false, BreakCalculationMode::MinuteExact, 30];
        // Youth 270 + 10m gap + 240 = 510m -> 60m in both modes
        yield 'youth 270+10m+240 FullDeduction' => ['08:00', '12:30', '12:40', '16:40', true, BreakCalculationMode::FullDeduction, 60];
        yield 'youth 270+10m+240 MinuteExact' => ['08:00', '12:30', '12:40', '16:40', true, BreakCalculationMode::MinuteExact, 60];
        // Unordered inputs still sort chronologically before computing gap
        yield 'unordered blocks still credit 30m gap' => ['12:30', '16:30', '06:00', '12:00', false, BreakCalculationMode::MinuteExact, 15];
    }

    #[DataProvider('provideBreakWaiverCases')]
    public function testBreakWaiversWithAndWithoutManualCorrection(
        ?string $note,
        ?string $facilityDayInfo,
        int $manualCorrectionMinutes,
        int $expectedTotalBreak,
    ): void {
        $result = $this->calculator->calculate(
            firstBlock: TimeRange::fromStrings('08:00', '16:30'),
            secondBlock: null,
            isYouth: false,
            mode: BreakCalculationMode::MinuteExact,
            note: $note,
            facilityDayInfo: $facilityDayInfo,
            manualCorrection: Minutes::fromInt($manualCorrectionMinutes),
        );

        self::assertSame(0, $result->automaticBreak->value);
        self::assertSame($expectedTotalBreak, $result->totalBreak->value);
    }

    /**
     * @return iterable<string, array{?string, ?string, int, int}>
     */
    public static function provideBreakWaiverCases(): iterable
    {
        yield 'ohnePause without manual correction' => ['ohnePause', null, 0, 0];
        yield 'oP with +15 min manual correction' => ['oP', null, 15, 15];
        yield 'ohne Pause with +20 min manual correction' => ['ohne Pause', null, 20, 20];
        yield 'facility Feiertag' => [null, 'Feiertag', 0, 0];
        yield 'facility Frei with manual correction' => [null, 'Frei', 10, 10];
        yield 'full paid absence Urlaub' => ['Urlaub', null, 0, 0];
        yield '0h absence Ueberstunden' => ['Ueberstunden', null, 0, 0];
        yield '0h target reduction Schule' => ['Schule', null, 0, 0];
        yield 'composite ohnePause with Dienstberatung' => ['ohnePause | Dienstberatung', null, 0, 0];
        yield 'composite W1 with Urlaub' => ['W1 | Urlaub', null, 0, 0];
        yield 'composite partial vacation with ohnePause' => ['W1 | Urlaub 0,5 | ohnePause', null, 0, 0];
    }

    public function testManualBreakCorrectionOnRegularDayAndNonNegativeClamp(): void
    {
        $reduced = $this->calculator->calculate(
            firstBlock: TimeRange::fromStrings('08:00', '16:00'),
            secondBlock: null,
            isYouth: false,
            mode: BreakCalculationMode::MinuteExact,
            manualCorrection: Minutes::fromInt(-10),
        );

        self::assertSame(30, $reduced->automaticBreak->value);
        self::assertSame(20, $reduced->totalBreak->value);

        $clamped = $this->calculator->calculate(
            firstBlock: TimeRange::fromStrings('08:00', '12:00'),
            secondBlock: null,
            isYouth: false,
            mode: BreakCalculationMode::MinuteExact,
            manualCorrection: Minutes::fromInt(-15),
        );

        self::assertSame(0, $clamped->automaticBreak->value);
        self::assertSame(0, $clamped->totalBreak->value);
    }

    public function testThreeBlockDayCreditsAllQualifyingGapsTowardStatutoryBreak(): void
    {
        // Real-world example: 07:30-13:30 (360m), gap 30m, 14:00-16:00 (120m), gap 15m, 16:15-17:30 (75m)
        // Total worked = 555 min (9h15 -> 45 min adult statutory break), qualifying gaps = 30m + 15m = 45m -> 0 min auto deduction
        $result = $this->calculator->calculate(
            firstBlock: TimeRange::fromStrings('07:30', '13:30'),
            secondBlock: TimeRange::fromStrings('14:00', '16:00'),
            isYouth: false,
            mode: BreakCalculationMode::MinuteExact,
            additionalBlocks: [TimeRange::fromStrings('16:15', '17:30')],
        );

        self::assertSame(0, $result->automaticBreak->value);
        self::assertSame(0, $result->totalBreak->value);

        // Same total worked (555m) when 2nd gap is only 10m (< 14:30 threshold, not credited): 45m - 30m = 15m remaining
        $shortSecondGap = $this->calculator->calculate(
            firstBlock: TimeRange::fromStrings('07:30', '13:30'),
            secondBlock: TimeRange::fromStrings('14:00', '16:00'),
            isYouth: false,
            mode: BreakCalculationMode::MinuteExact,
            additionalBlocks: [TimeRange::fromStrings('16:10', '17:25')],
        );

        self::assertSame(15, $shortSecondGap->automaticBreak->value);

        // Block 1 exceeds 6h continuously (07:00-14:00 = 7h -> intrinsic 30m break required inside Block 1)
        $longFirstBlock = $this->calculator->calculate(
            firstBlock: TimeRange::fromStrings('07:00', '14:00'),
            secondBlock: TimeRange::fromStrings('14:30', '16:00'),
            isYouth: false,
            mode: BreakCalculationMode::MinuteExact,
            additionalBlocks: [TimeRange::fromStrings('16:15', '17:15')],
        );

        self::assertSame(30, $longFirstBlock->automaticBreak->value);
    }

    public function testFourBlockDayWithOneShortGapAndTwoQualifyingGaps(): void
    {
        // 07:30-10:00 (150m), gap 10m (NOT credited), 10:10-12:40 (150m), gap 20m (credited),
        // 13:00-15:00 (120m), gap 15m (credited), 15:15-17:30 (135m)
        // Total worked = 555m (45m statutory break), credited gaps = 20m + 15m = 35m -> 10m remaining auto break
        $result = $this->calculator->calculate(
            firstBlock: TimeRange::fromStrings('07:30', '10:00'),
            secondBlock: TimeRange::fromStrings('10:10', '12:40'),
            isYouth: false,
            mode: BreakCalculationMode::MinuteExact,
            additionalBlocks: [
                TimeRange::fromStrings('13:00', '15:00'),
                TimeRange::fromStrings('15:15', '17:30'),
            ],
        );

        self::assertSame(10, $result->automaticBreak->value);
        self::assertSame(10, $result->totalBreak->value);
    }
}
