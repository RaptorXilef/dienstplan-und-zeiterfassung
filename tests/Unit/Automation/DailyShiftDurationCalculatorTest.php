<?php

declare(strict_types=1);

namespace App\Tests\Unit\Automation;

use App\Automation\Domain\AutoSchedule\DailyShiftDurationCalculator;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\BreakCalculator;
use PHPUnit\Framework\TestCase;

final class DailyShiftDurationCalculatorTest extends TestCase
{
    private DailyShiftDurationCalculator $calculator;
    private BreakCalculator $breakCalculator;

    protected function setUp(): void
    {
        $this->breakCalculator = new BreakCalculator();
        $this->calculator = new DailyShiftDurationCalculator($this->breakCalculator);
    }

    public function testAdult40HoursOver5DaysYields8h30GrossAnd30MinBreak(): void
    {
        $staff = $this->makeStaff(weeklyHours: 40.0, weeklyWorkDays: 5, isMinor: false);

        foreach (BreakCalculationMode::cases() as $mode) {
            $result = $this->calculator->calculate($staff, $mode);

            self::assertSame(480, $result->targetNetMinutes);
            self::assertSame(30, $result->breakMinutes);
            self::assertSame(510, $result->grossMinutes);
            self::assertSame(5, $result->effectiveWorkdays);
            self::assertFalse($result->cappedAtLegalMax);
            self::assertSame(480, $result->grossMinutes - $this->breakCalculator->lookupTableBreak(new Minutes($result->grossMinutes), false, $mode)->value);
        }
    }

    public function testAdult30HoursOver5DaysYields6h00GrossAndZeroBreakAtExactBoundary(): void
    {
        $staff = $this->makeStaff(weeklyHours: 30.0, weeklyWorkDays: 5, isMinor: false);

        foreach (BreakCalculationMode::cases() as $mode) {
            $result = $this->calculator->calculate($staff, $mode);

            self::assertSame(360, $result->targetNetMinutes);
            self::assertSame(0, $result->breakMinutes);
            self::assertSame(360, $result->grossMinutes);
            self::assertSame(360, $result->grossMinutes - $this->breakCalculator->lookupTableBreak(new Minutes($result->grossMinutes), false, $mode)->value);
        }
    }

    public function testAdult25HoursOver5DaysYields5h00GrossAndZeroBreak(): void
    {
        $staff = $this->makeStaff(weeklyHours: 25.0, weeklyWorkDays: 5, isMinor: false);

        $result = $this->calculator->calculate($staff, BreakCalculationMode::MinuteExact);

        self::assertSame(300, $result->targetNetMinutes);
        self::assertSame(0, $result->breakMinutes);
        self::assertSame(300, $result->grossMinutes);
    }

    public function testMinorJArbSchGBreakThresholdsAndLegalDailyCap(): void
    {
        // Minor 25h/5d = 5h00 net -> 5h30 gross (30m JArbSchG break for > 4h30)
        $minor25 = $this->makeStaff(weeklyHours: 25.0, weeklyWorkDays: 5, isMinor: true);
        $res25 = $this->calculator->calculate($minor25, BreakCalculationMode::MinuteExact);
        self::assertSame(300, $res25->targetNetMinutes);
        self::assertSame(30, $res25->breakMinutes);
        self::assertSame(330, $res25->grossMinutes);
        self::assertSame(300, $res25->grossMinutes - $this->breakCalculator->lookupTableBreak(new Minutes($res25->grossMinutes), true, BreakCalculationMode::MinuteExact)->value);

        // Minor 27.5h/5d = 5h30 net -> 6h00 gross (30m JArbSchG break at exact 6h00 gross boundary)
        $minor275 = $this->makeStaff(weeklyHours: 27.5, weeklyWorkDays: 5, isMinor: true);
        $res275 = $this->calculator->calculate($minor275, BreakCalculationMode::MinuteExact);
        self::assertSame(330, $res275->targetNetMinutes);
        self::assertSame(30, $res275->breakMinutes);
        self::assertSame(360, $res275->grossMinutes);

        // Minor 30h/5d = 6h00 net -> gross > 6h00 triggers 60m JArbSchG break -> 7h00 gross yields exact 6h00 net
        $minor30 = $this->makeStaff(weeklyHours: 30.0, weeklyWorkDays: 5, isMinor: true);
        $res30 = $this->calculator->calculate($minor30, BreakCalculationMode::MinuteExact);
        self::assertSame(360, $res30->targetNetMinutes);
        self::assertSame(60, $res30->breakMinutes);
        self::assertSame(420, $res30->grossMinutes);
        self::assertSame(360, $res30->grossMinutes - $this->breakCalculator->lookupTableBreak(new Minutes($res30->grossMinutes), true, BreakCalculationMode::MinuteExact)->value);

        // Minor 40h with 1x Schule -> raw 10h/day capped at 8h00 net (JArbSchG max) -> 9h00 gross with 60m break
        $minor40 = $this->makeStaff(weeklyHours: 40.0, weeklyWorkDays: 5, isMinor: true);
        $existingWithSchool = new EmployeeWeekRecord($minor40->id, [
            1 => new DayEntryRecord(1, dayNote: 'Schule'),
        ]);
        $resCapped = $this->calculator->calculate($minor40, BreakCalculationMode::MinuteExact, $existingWithSchool, true);
        self::assertSame(4, $resCapped->effectiveWorkdays);
        self::assertSame(480, $resCapped->targetNetMinutes);
        self::assertSame(60, $resCapped->breakMinutes);
        self::assertSame(540, $resCapped->grossMinutes);
        self::assertTrue($resCapped->cappedAtLegalMax);
    }

    public function testSchuleAndFreiReduceEffectiveWorkdaysAndIncreaseDailyDuration(): void
    {
        $staff = $this->makeStaff(weeklyHours: 32.0, weeklyWorkDays: 5, isMinor: false);
        $rowWithSchule = new EmployeeWeekRecord($staff->id, [
            3 => new DayEntryRecord(3, dayNote: 'Schule'),
        ]);

        // 32h / (5 - 1) = 8h00 net -> 8h30 gross (30m break)
        $resSchule = $this->calculator->calculate($staff, BreakCalculationMode::MinuteExact, $rowWithSchule);
        self::assertSame(4, $resSchule->effectiveWorkdays);
        self::assertSame(480, $resSchule->targetNetMinutes);
        self::assertSame(30, $resSchule->breakMinutes);
        self::assertSame(510, $resSchule->grossMinutes);

        // 36h / (5 - 1 Frei) = 9h00 net -> 9h45 gross (45m ArbZG break for > 9h)
        $staff36 = $this->makeStaff(weeklyHours: 36.0, weeklyWorkDays: 5, isMinor: false);
        $rowWithFrei = new EmployeeWeekRecord($staff36->id, [
            5 => new DayEntryRecord(5, dayNote: 'Frei'),
        ]);
        $resFrei = $this->calculator->calculate($staff36, BreakCalculationMode::MinuteExact, $rowWithFrei);
        self::assertSame(4, $resFrei->effectiveWorkdays);
        self::assertSame(540, $resFrei->targetNetMinutes);
        self::assertSame(45, $resFrei->breakMinutes);
        self::assertSame(585, $resFrei->grossMinutes);
    }

    private function makeStaff(float $weeklyHours, int $weeklyWorkDays, bool $isMinor): StaffMemberRecord
    {
        return new StaffMemberRecord(
            id: StaffId::fromString('0195b6a0-0000-7000-8000-000000000901'),
            displayName: 'Test MA',
            personnelNumber: null,
            areaId: null,
            isMinor: $isMinor,
            weeklyWorkDays: $weeklyWorkDays,
            weeklyHours: $weeklyHours,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
        );
    }
}
