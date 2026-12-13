<?php

declare(strict_types=1);

namespace App\Tests\Unit\SharedKernel\Domain;

use App\SharedKernel\Domain\IsoWeek;
use PHPUnit\Framework\TestCase;

final class IsoWeekTest extends TestCase
{
    public function testWorkdaysMondayToFridayFor2026Week1(): void
    {
        // ISO 2026-W01 starts on Monday 2025-12-29 and ends on Friday 2026-01-02
        $week = new IsoWeek(2026, 1);

        self::assertSame('2026-W01', $week->format());
        self::assertSame('2026-W01', (string) $week);
        self::assertSame('2025-12-29', $week->monday()->format('Y-m-d'));
        self::assertSame('2025-12-30', $week->tuesday()->format('Y-m-d'));
        self::assertSame('2025-12-31', $week->wednesday()->format('Y-m-d'));
        self::assertSame('2026-01-01', $week->thursday()->format('Y-m-d'));
        self::assertSame('2026-01-02', $week->friday()->format('Y-m-d'));

        $workdays = $week->workdays();
        self::assertCount(5, $workdays);
        self::assertSame('2025-12-29', $workdays[0]->format('Y-m-d'));
        self::assertSame('2026-01-02', $workdays[4]->format('Y-m-d'));
    }

    public function test53WeekYearAndNavigation(): void
    {
        self::assertSame(52, IsoWeek::weeksInYear(2025));
        self::assertSame(53, IsoWeek::weeksInYear(2026));
        self::assertSame(52, IsoWeek::weeksInYear(2027));

        $lastWeek2026 = new IsoWeek(2026, 53);
        self::assertSame('2026-12-28', $lastWeek2026->monday()->format('Y-m-d'));
        self::assertSame('2027-01-01', $lastWeek2026->friday()->format('Y-m-d'));
        self::assertTrue($lastWeek2026->next()->equals(new IsoWeek(2027, 1)));
        self::assertTrue($lastWeek2026->next()->previous()->equals($lastWeek2026));
    }

    public function testFromDateUsesIsoWeekNumberingYear(): void
    {
        $date = new \DateTimeImmutable('2025-12-31', new \DateTimeZone('UTC'));
        $isoWeek = IsoWeek::fromDate($date);

        self::assertTrue($isoWeek->equals(new IsoWeek(2026, 1)));
    }

    public function testWeek53In52WeekYearThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new IsoWeek(2025, 53);
    }

    public function testWeekZeroThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new IsoWeek(2026, 0);
    }
}
