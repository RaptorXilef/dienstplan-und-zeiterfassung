<?php

declare(strict_types=1);

namespace App\Tests\Unit\SharedKernel;

use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\IsoWeek;
use PHPUnit\Framework\TestCase;

final class AnnualCutoffDateTest extends TestCase
{
    public function testCalendarYearDefaultsAndPeriodResolution(): void
    {
        $cutoff = AnnualCutoffDate::calendarYear();

        self::assertSame(12, $cutoff->month);
        self::assertSame(31, $cutoff->day);
        self::assertSame('31.12.', $cutoff->formatGerman());
        self::assertTrue($cutoff->isCalendarYear());

        $period2026 = $cutoff->resolvePeriodByEndYear(2026);
        self::assertSame('2026-01-01', $period2026->startIso());
        self::assertSame('2026-12-31', $period2026->endIso());
        self::assertSame(2026, $period2026->endYear);
        self::assertSame('2026', $period2026->periodKey);
        self::assertSame('2026 (01.01.2026 - 31.12.2026)', $period2026->displayLabel);
        self::assertSame([2026], $period2026->involvedCalendarYears());

        $weeks2026 = $period2026->isoWeeks();
        self::assertCount(IsoWeek::weeksInYear(2026), $weeks2026);
        self::assertCount(53, $weeks2026); // 2026 has 53 ISO weeks
        self::assertSame('2026-W01', $weeks2026[0]->format());
        self::assertSame('2026-W53', $weeks2026[count($weeks2026) - 1]->format());

        // Boundary dates: Dec 31 vs Jan 1
        $dec31 = $cutoff->resolvePeriodForDate(new \DateTimeImmutable('2026-12-31', new \DateTimeZone('UTC')));
        $jan01 = $cutoff->resolvePeriodForDate(new \DateTimeImmutable('2027-01-01', new \DateTimeZone('UTC')));
        self::assertSame('2026', $dec31->periodKey);
        self::assertSame('2027', $jan01->periodKey);
    }

    public function testKitaYearCutoffAndBoundaryDates(): void
    {
        $cutoff = AnnualCutoffDate::kitaYear();

        self::assertSame(7, $cutoff->month);
        self::assertSame(31, $cutoff->day);
        self::assertSame('31.07.', $cutoff->formatGerman());
        self::assertFalse($cutoff->isCalendarYear());

        $period2026 = $cutoff->resolvePeriodByEndYear(2026);
        self::assertSame('2025-08-01', $period2026->startIso());
        self::assertSame('2026-07-31', $period2026->endIso());
        self::assertSame('2025/2026', $period2026->periodKey);
        self::assertSame('2025/2026 (01.08.2025 - 31.07.2026)', $period2026->displayLabel);
        self::assertSame([2025, 2026], $period2026->involvedCalendarYears());

        $period2027 = $cutoff->resolvePeriodByEndYear(2027);
        self::assertSame('2026-08-01', $period2027->startIso());
        self::assertSame('2027-07-31', $period2027->endIso());
        self::assertSame('2026/2027', $period2027->periodKey);
        self::assertSame('2026/2027 (01.08.2026 - 31.07.2027)', $period2027->displayLabel);

        // Exact boundary dates: 2026-07-31 vs 2026-08-01
        $jul31 = $cutoff->resolvePeriodForDate(new \DateTimeImmutable('2026-07-31', new \DateTimeZone('UTC')));
        $aug01 = $cutoff->resolvePeriodForDate(new \DateTimeImmutable('2026-08-01', new \DateTimeZone('UTC')));
        self::assertSame('2025/2026', $jul31->periodKey);
        self::assertSame('2026/2027', $aug01->periodKey);

        // ISO weeks across consecutive Kita-Jahr periods partition seamlessly (zero gap, zero overlap)
        $weeks2526 = $period2026->isoWeeks();
        $weeks2627 = $period2027->isoWeeks();
        $lastOf2526 = $weeks2526[count($weeks2526) - 1];
        $firstOf2627 = $weeks2627[0];
        self::assertTrue($lastOf2526->next()->equals($firstOf2627));
    }

    public function testOtherMidYearCutoffsWorkSeamlessly(): void
    {
        $marchCutoff = AnnualCutoffDate::fromMonthDay(3, 31);
        self::assertSame('31.03.', $marchCutoff->formatGerman());
        $marchPeriod = $marchCutoff->resolvePeriodByEndYear(2026);
        self::assertSame('2025-04-01', $marchPeriod->startIso());
        self::assertSame('2026-03-31', $marchPeriod->endIso());
        self::assertSame('2025/2026 (01.04.2025 - 31.03.2026)', $marchPeriod->displayLabel);

        $augustCutoff = AnnualCutoffDate::fromMonthDay(8, 31);
        self::assertSame('31.08.', $augustCutoff->formatGerman());
        $augustPeriod = $augustCutoff->resolvePeriodByEndYear(2026);
        self::assertSame('2025-09-01', $augustPeriod->startIso());
        self::assertSame('2026-08-31', $augustPeriod->endIso());
        self::assertSame('2025/2026 (01.09.2025 - 31.08.2026)', $augustPeriod->displayLabel);
    }

    public function testLeapYearHandlingForFebruary28And29(): void
    {
        $feb28 = AnnualCutoffDate::fromMonthDay(2, 28);
        $p2024 = $feb28->resolvePeriodByEndYear(2024);
        self::assertSame('2023-03-01', $p2024->startIso());
        self::assertSame('2024-02-28', $p2024->endIso());

        $feb29 = AnnualCutoffDate::fromMonthDay(2, 29);
        $leapEnd = $feb29->resolvePeriodByEndYear(2024);
        self::assertSame('2023-03-01', $leapEnd->startIso());
        self::assertSame('2024-02-29', $leapEnd->endIso());

        $nonLeapEnd = $feb29->resolvePeriodByEndYear(2025);
        self::assertSame('2024-03-01', $nonLeapEnd->startIso());
        self::assertSame('2025-02-28', $nonLeapEnd->endIso());
    }

    public function testRejectsImpossibleDatesAndPartialNullableInput(): void
    {
        $invalidPairs = [
            [2, 30],
            [2, 31],
            [4, 31],
            [6, 31],
            [9, 31],
            [11, 31],
            [0, 15],
            [13, 1],
            [12, 0],
            [12, 32],
        ];

        foreach ($invalidPairs as [$month, $day]) {
            try {
                AnnualCutoffDate::fromMonthDay($month, $day);
                self::fail(sprintf('Expected InvalidArgumentException for month=%d, day=%d.', $month, $day));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertNull(AnnualCutoffDate::fromNullableMonthDay(null, null));

        $this->expectException(\InvalidArgumentException::class);
        AnnualCutoffDate::fromNullableMonthDay(7, null);
    }
}
