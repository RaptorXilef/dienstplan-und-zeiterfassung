<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning\Domain;

use App\Contracts\Workspace\DailyDistributionMode;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;
use App\ShiftPlanning\Domain\AutoShiftDurationCalculator;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use PHPUnit\Framework\TestCase;

final class AutoShiftDurationCalculatorTest extends TestCase
{
    private AutoShiftDurationCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new AutoShiftDurationCalculator();
    }

    public function testAdultArbzgBoundariesForMinuteExactAndFullDeduction(): void
    {
        $cases = [
            // [targetNet, expectedBreak, expectedGross]
            [0, 0, 0],
            [-15, 0, 0],
            [240, 0, 240], // 4:00h -> 0m break
            [360, 0, 360], // 6:00h -> 0m break (exact boundary)
            [361, 30, 391], // 6:01h -> 30m break
            [480, 30, 510], // 8:00h -> 30m break -> 8:30 gross
            [510, 30, 540], // 8:30h -> 30m break -> 9:00 gross (exact upper boundary for 30m)
            [511, 45, 556], // 8:31h -> 45m break
            [540, 45, 585], // 9:00h -> 45m break (NOT 30m!)
            [570, 45, 615], // 9:30h -> 45m break
            [600, 45, 645], // 10:00h -> 45m break
        ];

        foreach ([BreakCalculationMode::MinuteExact, BreakCalculationMode::FullDeduction] as $mode) {
            foreach ($cases as [$targetNet, $expectedBreak, $expectedGross]) {
                $result = $this->calculator->calculateGrossAndBreak($targetNet, false, $mode);
                self::assertSame(
                    $expectedGross,
                    $result['grossMinutes'],
                    sprintf('Adult gross mismatch for targetNet=%d in mode=%s', $targetNet, $mode->value),
                );
                self::assertSame(
                    $expectedBreak,
                    $result['breakMinutes'],
                    sprintf('Adult break mismatch for targetNet=%d in mode=%s', $targetNet, $mode->value),
                );
            }
        }
    }

    public function testMinorJarbschgBoundariesForMinuteExactAndFullDeduction(): void
    {
        $cases = [
            // [targetNet, expectedBreak, expectedGross]
            [240, 0, 240], // 4:00h -> 0m break
            [270, 0, 270], // 4:30h -> 0m break (exact boundary)
            [271, 30, 301], // 4:31h -> 30m break
            [300, 30, 330], // 5:00h -> 30m break
            [330, 30, 360], // 5:30h -> 30m break (exact upper boundary for 30m)
            [331, 60, 391], // 5:31h -> 60m break
            [360, 60, 420], // 6:00h -> 60m break (NOT 30m!)
            [480, 60, 540], // 8:00h -> 60m break
        ];

        foreach ([BreakCalculationMode::MinuteExact, BreakCalculationMode::FullDeduction] as $mode) {
            foreach ($cases as [$targetNet, $expectedBreak, $expectedGross]) {
                $result = $this->calculator->calculateGrossAndBreak($targetNet, true, $mode);
                self::assertSame(
                    $expectedGross,
                    $result['grossMinutes'],
                    sprintf('Minor gross mismatch for targetNet=%d in mode=%s', $targetNet, $mode->value),
                );
                self::assertSame(
                    $expectedBreak,
                    $result['breakMinutes'],
                    sprintf('Minor break mismatch for targetNet=%d in mode=%s', $targetNet, $mode->value),
                );
            }
        }
    }

    public function testCompleteFromStartAndEndIncludingDayBoundaries(): void
    {
        // 8h adult net (480m -> 510m gross): 08:00 -> 16:30
        $fromStart = $this->calculator->completeFromStart(new TimeOfDay(8, 0), 480, false, BreakCalculationMode::MinuteExact);
        self::assertNotNull($fromStart);
        self::assertSame('08:00', $fromStart->start->format());
        self::assertSame('16:30', $fromStart->end->format());

        // 9h adult net (540m -> 585m gross): 08:00 -> 17:45
        $fromStartNine = $this->calculator->completeFromStart(new TimeOfDay(8, 0), 540, false, BreakCalculationMode::MinuteExact);
        self::assertNotNull($fromStartNine);
        self::assertSame('17:45', $fromStartNine->end->format());

        // 6h minor net (360m -> 420m gross): end 15:00 -> start 08:00
        $fromEndMinor = $this->calculator->completeFromEnd(new TimeOfDay(15, 0), 360, true, BreakCalculationMode::FullDeduction);
        self::assertNotNull($fromEndMinor);
        self::assertSame('08:00', $fromEndMinor->start->format());
        self::assertSame('15:00', $fromEndMinor->end->format());

        // Day boundaries: 18:00 + 8:30h > 23:59 -> null; 05:00 - 8:30h < 00:00 -> null
        self::assertNull($this->calculator->completeFromStart(new TimeOfDay(18, 0), 480, false, BreakCalculationMode::MinuteExact));
        self::assertNull($this->calculator->completeFromEnd(new TimeOfDay(5, 0), 480, false, BreakCalculationMode::MinuteExact));
        self::assertNull($this->calculator->completeFromStart(new TimeOfDay(8, 0), 0, false, BreakCalculationMode::MinuteExact));
        self::assertNull($this->calculator->completeFromEnd(new TimeOfDay(16, 0), 0, false, BreakCalculationMode::MinuteExact));

        // Exact inclusive day boundaries: 20:00 + 239m = 23:59 (valid) vs +240m = 24:00 (null); 04:00 - 240m = 00:00 (valid) vs -241m (null)
        $exactEnd2359 = $this->calculator->completeFromStart(new TimeOfDay(20, 0), 239, false, BreakCalculationMode::MinuteExact);
        self::assertNotNull($exactEnd2359);
        self::assertSame('23:59', $exactEnd2359->end->format());
        self::assertNull($this->calculator->completeFromStart(new TimeOfDay(20, 0), 240, false, BreakCalculationMode::MinuteExact));

        $exactStart0000 = $this->calculator->completeFromEnd(new TimeOfDay(4, 0), 240, false, BreakCalculationMode::MinuteExact);
        self::assertNotNull($exactStart0000);
        self::assertSame('00:00', $exactStart0000->start->format());
        self::assertNull($this->calculator->completeFromEnd(new TimeOfDay(4, 0), 241, false, BreakCalculationMode::MinuteExact));

        // Complete from end with startTotal >= 60 * 10 (e.g. 17:30 - 300m = 12:30 -> 750/60=12 vs 750/59=12; use 18:00 - 240m = 14:00 -> 840/60=14 vs 840/59=14; use 20:00 - 60m = 19:00 -> 1140/60=19 vs 1140/59=19; use 21:00 - 60m = 20:00 -> 1200/60=20 vs 1200/59=20 -> use 23:00 - 60m = 22:00 -> 1320/60=22 vs 1320/59=22 -> wait: 60*1 = 60 -> 60/59 = 1; 60*59 = 3540; for 59m offset: 15:00 - 250m -> 650: intdiv(650,60)=10, intdiv(650,59)=11!)
        $nonBoundaryEnd = $this->calculator->completeFromEnd(new TimeOfDay(15, 0), 250, false, BreakCalculationMode::MinuteExact);
        self::assertNotNull($nonBoundaryEnd);
        self::assertSame('10:50', $nonBoundaryEnd->start->format());

        // Direct resolveGrossMinutesForTargetNet public API checks
        self::assertSame(0, $this->calculator->resolveGrossMinutesForTargetNet(0, false, BreakCalculationMode::MinuteExact));
        self::assertSame(0, $this->calculator->resolveGrossMinutesForTargetNet(-5, false, BreakCalculationMode::MinuteExact));
        self::assertSame(510, $this->calculator->resolveGrossMinutesForTargetNet(480, false, BreakCalculationMode::MinuteExact));
        self::assertSame(540, $this->calculator->resolveGrossMinutesForTargetNet(480, true, BreakCalculationMode::FullDeduction));
    }

    public function testIntegratesWithCustomWeekdayTargetProfile(): void
    {
        $staff = new StaffMemberRecord(
            id: StaffId::fromString('11111111-1111-4111-8111-111111111111'),
            displayName: 'Teilzeit Profil',
            personnelNumber: null,
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 32.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
            defaultDistributionMode: DailyDistributionMode::CustomFixed,
            defaultFixedWeekdayHours: [1 => 6.0, 2 => 6.0, 3 => 6.0, 4 => 6.0, 5 => 8.0],
        );

        $resolver = new StaffEmploymentResolver();
        $resolvedWeek = $resolver->resolveWeeklyTargetForWeek($staff, new \DateTimeImmutable('2026-06-08'));

        self::assertSame(360, $resolvedWeek->dailyTargetNetMinutes[1]);
        self::assertSame(480, $resolvedWeek->dailyTargetNetMinutes[5]);
        self::assertSame(0, $resolvedWeek->dailyTargetNetMinutes[6]);

        // Monday (6h net = 360m -> 0m break): 08:00 -> 14:00
        $monRange = $this->calculator->completeFromStart(
            new TimeOfDay(8, 0),
            $resolvedWeek->dailyTargetNetMinutes[1],
            false,
            BreakCalculationMode::MinuteExact,
        );
        self::assertNotNull($monRange);
        self::assertSame('14:00', $monRange->end->format());

        // Friday (8h net = 480m -> 30m break): 08:00 -> 16:30
        $friRange = $this->calculator->completeFromStart(
            new TimeOfDay(8, 0),
            $resolvedWeek->dailyTargetNetMinutes[5],
            false,
            BreakCalculationMode::MinuteExact,
        );
        self::assertNotNull($friRange);
        self::assertSame('16:30', $friRange->end->format());
    }
}
