<?php

declare(strict_types=1);

namespace App\Tests\Unit\AbsenceRequests;

use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\AbsenceRequests\Domain\WorkdaySlot;
use PHPUnit\Framework\TestCase;

final class WorkdayRangeExpanderTest extends TestCase
{
    public function testExpandsWorkdaysSkippingWeekendsAndFacilityHolidays(): void
    {
        $expander = new WorkdayRangeExpander();

        // 2027-07-08 (Thu KW 27) .. 2027-07-13 (Tue KW 28)
        // Mark Fri 2027-07-09 (KW 27 day 5) as Feiertag and Mon 2027-07-12 (KW 28 day 1) as Frei
        $notices = [
            2027 => [
                27 => [5 => 'Feiertag'],
                28 => [1 => 'Frei'],
            ],
        ];

        $slots = $expander->expand('2027-07-08', '2027-07-13', $notices);

        self::assertCount(2, $slots);

        self::assertSame('2027-07-08', $slots[0]->dateIso);
        self::assertSame(2027, $slots[0]->isoYear);
        self::assertSame(27, $slots[0]->weekNumber);
        self::assertSame(4, $slots[0]->dayOfWeek);

        self::assertSame('2027-07-13', $slots[1]->dateIso);
        self::assertSame(2027, $slots[1]->isoYear);
        self::assertSame(28, $slots[1]->weekNumber);
        self::assertSame(2, $slots[1]->dayOfWeek);
    }

    public function testHandlesCrossWeekAndCrossIsoYearRanges(): void
    {
        $expander = new WorkdayRangeExpander();

        // 2026-12-31 is Thu of KW 53/2026; 2027-01-04 is Mon of KW 1/2027
        $slots = $expander->expand('2026-12-31', '2027-01-05');

        self::assertSame(
            ['2026-12-31', '2027-01-01', '2027-01-04', '2027-01-05'],
            array_map(static fn (WorkdaySlot $slot): string => $slot->dateIso, $slots),
        );
        self::assertSame(2026, $slots[0]->isoYear);
        self::assertSame(53, $slots[0]->weekNumber);
        self::assertSame(2026, $slots[1]->isoYear);
        self::assertSame(53, $slots[1]->weekNumber);
        self::assertSame(2027, $slots[2]->isoYear);
        self::assertSame(1, $slots[2]->weekNumber);

        self::assertSame([2026, 2027], $expander->resolveIsoYears('2026-12-31', '2027-01-05'));
    }

    public function testRejectsInvertedDateRange(): void
    {
        $expander = new WorkdayRangeExpander();

        $this->expectException(\InvalidArgumentException::class);
        $expander->expand('2027-07-15', '2027-07-14');
    }
}
