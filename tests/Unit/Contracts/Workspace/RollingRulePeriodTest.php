<?php

declare(strict_types=1);

namespace App\Tests\Unit\Contracts\Workspace;

use App\Contracts\Workspace\EmployeeShiftAllowanceRecord;
use App\Contracts\Workspace\FairnessPolicyRecord;
use App\Contracts\Workspace\RollingRulePeriod;
use App\Contracts\Workspace\RollingRulePeriodUnit;
use PHPUnit\Framework\TestCase;

final class RollingRulePeriodTest extends TestCase
{
    public function testDaysWeeksMonthsGermanFormattingAndEquality(): void
    {
        $oneDay = RollingRulePeriod::days(1);
        $sixtyDays = RollingRulePeriod::days(60);
        $oneWeek = RollingRulePeriod::weeks(1);
        $fourWeeks = RollingRulePeriod::weeks(4);
        $oneMonth = RollingRulePeriod::months(1);
        $twoMonths = RollingRulePeriod::months(2);

        self::assertSame('1 Tag', $oneDay->formatGerman());
        self::assertSame('60 Tage', $sixtyDays->formatGerman());
        self::assertSame('1 Woche', $oneWeek->formatGerman());
        self::assertSame('4 Wochen', $fourWeeks->formatGerman());
        self::assertSame('1 Monat', $oneMonth->formatGerman());
        self::assertSame('2 Monate', $twoMonths->formatGerman());

        self::assertSame('60:days', $sixtyDays->windowKey());
        self::assertTrue($sixtyDays->equals(RollingRulePeriod::fromArray($sixtyDays->toArray())));
        self::assertTrue($sixtyDays->equals(RollingRulePeriod::fromArray(['value' => 60, 'unit' => ' days '])));
        self::assertFalse($sixtyDays->equals($twoMonths));
        self::assertFalse(RollingRulePeriod::days(4)->equals(RollingRulePeriod::weeks(4)));
        self::assertFalse(RollingRulePeriod::days(4)->equals(RollingRulePeriod::days(5)));

        // Upper inclusive bounds are valid (365 days, 52 weeks, 12 months)
        self::assertSame(365, RollingRulePeriod::days(365)->value);
        self::assertSame(52, RollingRulePeriod::weeks(52)->value);
        self::assertSame(12, RollingRulePeriod::months(12)->value);
    }

    public function testResolveWindowEndingOnAcrossYearBoundaryAndLeapYear(): void
    {
        // 60 days ending 2026-01-15 crosses 31.12.2025 -> 01.01.2026
        $ref = new \DateTimeImmutable('2026-01-15', new \DateTimeZone('UTC'));
        $window60d = RollingRulePeriod::days(60)->resolveWindowEndingOn($ref);
        self::assertSame('2025-11-17', $window60d['start']->format('Y-m-d'));
        self::assertSame('2026-01-15', $window60d['end']->format('Y-m-d'));
        self::assertSame(59, (int) $window60d['start']->diff($window60d['end'])->days);

        // 1 day inclusive is [ref .. ref] with normalized 00:00:00 timestamps
        $refWithTime = new \DateTimeImmutable('2026-01-15 14:35:22', new \DateTimeZone('UTC'));
        $window1d = RollingRulePeriod::days(1)->resolveWindowEndingOn($refWithTime);
        self::assertSame('2026-01-15 00:00:00', $window1d['start']->format('Y-m-d H:i:s'));
        self::assertSame('2026-01-15 00:00:00', $window1d['end']->format('Y-m-d H:i:s'));

        // 2 days inclusive is [2026-01-14 .. 2026-01-15]
        $window2d = RollingRulePeriod::days(2)->resolveWindowEndingOn($refWithTime);
        self::assertSame('2026-01-14 00:00:00', $window2d['start']->format('Y-m-d H:i:s'));
        self::assertSame('2026-01-15 00:00:00', $window2d['end']->format('Y-m-d H:i:s'));

        // 1 month on February (targetMonthZero === 0 -> stays in same year 2026-01-16 00:00:00)
        $windowFeb1m = RollingRulePeriod::months(1)->resolveWindowEndingOn(new \DateTimeImmutable('2026-02-15 14:35:22', new \DateTimeZone('UTC')));
        self::assertSame('2026-01-16 00:00:00', $windowFeb1m['start']->format('Y-m-d H:i:s'));
        self::assertSame('2026-02-15 00:00:00', $windowFeb1m['end']->format('Y-m-d H:i:s'));

        // 2 months ending 2026-04-30 (prev month has 31 days; targetMonthZero > 0) -> 2026-03-01 00:00:00
        $windowApr2m = RollingRulePeriod::months(2)->resolveWindowEndingOn(new \DateTimeImmutable('2026-04-30 10:15:30', new \DateTimeZone('UTC')));
        self::assertSame('2026-03-01 00:00:00', $windowApr2m['start']->format('Y-m-d H:i:s'));
        self::assertSame('2026-04-30 00:00:00', $windowApr2m['end']->format('Y-m-d H:i:s'));

        // Leap year: 1 month ending 2024-03-29 => [2024-03-01 .. 2024-03-29]
        $leapRef = new \DateTimeImmutable('2024-03-29', new \DateTimeZone('UTC'));
        $windowLeap = RollingRulePeriod::months(1)->resolveWindowEndingOn($leapRef);
        self::assertSame('2024-03-01', $windowLeap['start']->format('Y-m-d'));
        self::assertSame('2024-03-29', $windowLeap['end']->format('Y-m-d'));

        // Month-end clamping: 1 month ending 2026-03-31 => [2026-03-01 .. 2026-03-31]
        $marchEnd = new \DateTimeImmutable('2026-03-31', new \DateTimeZone('UTC'));
        $windowMarch1m = RollingRulePeriod::months(1)->resolveWindowEndingOn($marchEnd);
        self::assertSame('2026-03-01', $windowMarch1m['start']->format('Y-m-d'));
        self::assertSame('2026-03-31', $windowMarch1m['end']->format('Y-m-d'));

        // 2 months ending 2026-01-15 => [2025-11-16 .. 2026-01-15]
        $window2mCrossYear = RollingRulePeriod::months(2)->resolveWindowEndingOn($ref);
        self::assertSame('2025-11-16', $window2mCrossYear['start']->format('Y-m-d'));
        self::assertSame('2026-01-15', $window2mCrossYear['end']->format('Y-m-d'));

        // 4 weeks ending Friday KW 02 2026 (2026-01-09) walks back to Monday KW 51 2025 (2025-12-15)
        $friKw2 = new \DateTimeImmutable('2026-01-09', new \DateTimeZone('UTC'));
        $window4w = RollingRulePeriod::weeks(4)->resolveWindowEndingOn($friKw2);
        self::assertSame('2025-12-15', $window4w['start']->format('Y-m-d'));
        self::assertSame('2026-01-09', $window4w['end']->format('Y-m-d'));
    }

    public function testRejectsOutOfBoundsPeriods(): void
    {
        foreach ([
            [0, RollingRulePeriodUnit::Days],
            [366, RollingRulePeriodUnit::Days],
            [0, RollingRulePeriodUnit::Weeks],
            [53, RollingRulePeriodUnit::Weeks],
            [0, RollingRulePeriodUnit::Months],
            [13, RollingRulePeriodUnit::Months],
        ] as [$value, $unit]) {
            try {
                new RollingRulePeriod($value, $unit);
                self::fail(sprintf('Expected InvalidArgumentException for %d %s.', $value, $unit->value));
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('muss zwischen 1 und', $exception->getMessage());
            }
        }
    }

    public function testLegacyFairnessAndAllowanceDefaultsMapToRollingPeriods(): void
    {
        $legacyPolicy = new FairnessPolicyRecord(
            fridayLateShiftRollingWindowWeeks: 6,
            defaultMaxLateShiftsPerMonth: 5,
        );

        self::assertTrue($legacyPolicy->effectiveFridayLatePeriod()->equals(RollingRulePeriod::weeks(6)));
        $lateLimit = $legacyPolicy->effectiveLateShiftRollingLimit();
        self::assertNotNull($lateLimit);
        self::assertSame(5, $lateLimit['max']);
        self::assertTrue($lateLimit['period']->equals(RollingRulePeriod::months(1)));
        self::assertNull($legacyPolicy->effectiveEarlyShiftRollingLimit());

        $explicitPolicy = new FairnessPolicyRecord(
            defaultMaxEarlyShifts: 4,
            defaultEarlyShiftPeriod: RollingRulePeriod::days(60),
            defaultMaxLateShiftsLimit: 3,
            defaultLateShiftPeriod: RollingRulePeriod::months(2),
            fridayLateShiftPeriod: RollingRulePeriod::days(45),
        );
        self::assertTrue($explicitPolicy->effectiveFridayLatePeriod()->equals(RollingRulePeriod::days(45)));
        self::assertSame(4, $explicitPolicy->effectiveEarlyShiftRollingLimit()['max'] ?? null);
        self::assertSame(3, $explicitPolicy->effectiveLateShiftRollingLimit()['max'] ?? null);

        $legacyAllowance = new EmployeeShiftAllowanceRecord('st-sd', maxPerMonth: 4);
        $resolvedLegacy = $legacyAllowance->effectiveRollingLimit();
        self::assertNotNull($resolvedLegacy);
        self::assertSame(4, $resolvedLegacy['max']);
        self::assertTrue($resolvedLegacy['period']->equals(RollingRulePeriod::months(1)));

        $explicitAllowance = new EmployeeShiftAllowanceRecord(
            shiftTypeId: 'st-sd',
            rollingLimitCount: 2,
            rollingLimitPeriod: RollingRulePeriod::days(60),
        );
        $resolvedExplicit = $explicitAllowance->effectiveRollingLimit();
        self::assertNotNull($resolvedExplicit);
        self::assertSame(2, $resolvedExplicit['max']);
        self::assertTrue($resolvedExplicit['period']->equals(RollingRulePeriod::days(60)));
    }
}
