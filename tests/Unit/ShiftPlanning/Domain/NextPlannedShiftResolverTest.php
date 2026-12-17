<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning\Domain;

use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\ShiftPlanning\Domain\NextPlannedShiftResolver;
use PHPUnit\Framework\TestCase;

final class NextPlannedShiftResolverTest extends TestCase
{
    private NextPlannedShiftResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new NextPlannedShiftResolver();
    }

    public function testMondayReturnsTuesdaysPlannedShiftWithMultiBlockAndNetCalculation(): void
    {
        $summary = $this->resolver->resolve(
            todayIso: '2026-12-14', // Monday
            daysByIsoDate: [
                '2026-12-14' => [
                    'dayEntry' => new DayEntryRecord(
                        dayOfWeek: 1,
                        block1: new ShiftBlockRecord(7, 30, 13, 30),
                        block2: new ShiftBlockRecord(14, 0, 16, 0),
                    ),
                    'facilityDayNotice' => null,
                ],
                '2026-12-15' => [
                    'dayEntry' => new DayEntryRecord(
                        dayOfWeek: 2,
                        block1: new ShiftBlockRecord(8, 0, 16, 30),
                    ),
                    'facilityDayNotice' => null,
                ],
            ],
            areaName: 'Krippe',
        );

        self::assertTrue($summary->today->hasWorkShift);
        self::assertSame('Montag, 14.12.2026', $summary->today->dateLabel);
        self::assertSame(['07:30 - 13:30', '14:00 - 16:00'], $summary->today->timeBlocks);
        self::assertSame('07:30 - 13:30 & 14:00 - 16:00', $summary->today->timeBlocksSummary());
        self::assertSame(480, $summary->today->plannedNetMinutes);
        self::assertSame('08:00', $summary->today->plannedNetFormatted);
        self::assertSame('Krippe', $summary->today->areaName);

        self::assertNotNull($summary->nextWorkday);
        self::assertSame('2026-12-15', $summary->nextWorkday->dateIso);
        self::assertSame('Dienstag, 15.12.2026', $summary->nextWorkday->dateLabel);
        self::assertSame(['08:00 - 16:30'], $summary->nextWorkday->timeBlocks);
        self::assertSame('08:00', $summary->nextWorkday->plannedNetFormatted);
        self::assertNull($summary->interveningAbsenceSummary);
    }

    public function testFridayInNormalWeekSkipsEmptyWeekendAndReturnsMonday(): void
    {
        $summary = $this->resolver->resolve(
            todayIso: '2026-12-18', // Friday
            daysByIsoDate: [
                '2026-12-18' => [
                    'dayEntry' => new DayEntryRecord(5, block1: new ShiftBlockRecord(7, 30, 15, 30)),
                    'facilityDayNotice' => null,
                ],
                '2026-12-21' => [
                    'dayEntry' => new DayEntryRecord(1, block1: new ShiftBlockRecord(7, 30, 15, 30)),
                    'facilityDayNotice' => null,
                ],
            ],
        );

        self::assertTrue($summary->today->hasWorkShift);
        self::assertSame('Freitag, 18.12.2026', $summary->today->dateLabel);

        self::assertNotNull($summary->nextWorkday);
        self::assertSame('2026-12-21', $summary->nextWorkday->dateIso);
        self::assertSame('Montag, 21.12.2026', $summary->nextWorkday->dateLabel);
        self::assertSame(['07:30 - 15:30'], $summary->nextWorkday->timeBlocks);
        self::assertFalse($summary->nextWorkday->isWeekend);
    }

    public function testFridayWithSaturdayKitaSommerfestReturnsSaturdayInsteadOfMonday(): void
    {
        $summary = $this->resolver->resolve(
            todayIso: '2026-12-18', // Friday
            daysByIsoDate: [
                '2026-12-18' => [
                    'dayEntry' => new DayEntryRecord(5, block1: new ShiftBlockRecord(7, 30, 15, 30)),
                    'facilityDayNotice' => null,
                ],
                '2026-12-19' => [
                    'dayEntry' => new DayEntryRecord(6, block1: new ShiftBlockRecord(9, 0, 14, 0), dayNote: 'Kita Sommerfest'),
                    'facilityDayNotice' => null,
                ],
                '2026-12-21' => [
                    'dayEntry' => new DayEntryRecord(1, block1: new ShiftBlockRecord(7, 30, 15, 30)),
                    'facilityDayNotice' => null,
                ],
            ],
        );

        self::assertNotNull($summary->nextWorkday);
        self::assertSame('2026-12-19', $summary->nextWorkday->dateIso);
        self::assertSame('Samstag, 19.12.2026', $summary->nextWorkday->dateLabel);
        self::assertSame(['09:00 - 14:00'], $summary->nextWorkday->timeBlocks);
        self::assertSame(300, $summary->nextWorkday->plannedNetMinutes);
        self::assertSame('Kita Sommerfest', $summary->nextWorkday->statusOrNoteLabel);
        self::assertTrue($summary->nextWorkday->isWeekend);
    }

    public function testFridayWithSundayEventAndEmptySaturdayReturnsSunday(): void
    {
        $summary = $this->resolver->resolve(
            todayIso: '2026-12-18', // Friday
            daysByIsoDate: [
                '2026-12-18' => [
                    'dayEntry' => new DayEntryRecord(5, block1: new ShiftBlockRecord(8, 0, 14, 0)),
                    'facilityDayNotice' => null,
                ],
                '2026-12-20' => [
                    'dayEntry' => new DayEntryRecord(7, block1: new ShiftBlockRecord(10, 0, 15, 0), dayNote: 'Laternenfest'),
                    'facilityDayNotice' => null,
                ],
                '2026-12-21' => [
                    'dayEntry' => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 16, 0)),
                    'facilityDayNotice' => null,
                ],
            ],
        );

        self::assertNotNull($summary->nextWorkday);
        self::assertSame('2026-12-20', $summary->nextWorkday->dateIso);
        self::assertSame('Sonntag, 20.12.2026', $summary->nextWorkday->dateLabel);
        self::assertSame(['10:00 - 15:00'], $summary->nextWorkday->timeBlocks);
        self::assertTrue($summary->nextWorkday->isWeekend);
    }

    public function testFridayDecember31CrossesYearBoundaryToJanuaryShift(): void
    {
        // 2027-12-31 is a Friday! 2028-01-03 is Monday!
        $summary = $this->resolver->resolve(
            todayIso: '2027-12-31',
            daysByIsoDate: [
                '2027-12-31' => [
                    'dayEntry' => new DayEntryRecord(5, block1: new ShiftBlockRecord(8, 0, 12, 0)),
                    'facilityDayNotice' => null,
                ],
                '2028-01-03' => [
                    'dayEntry' => new DayEntryRecord(1, block1: new ShiftBlockRecord(7, 30, 15, 30)),
                    'facilityDayNotice' => null,
                ],
            ],
        );

        self::assertNotNull($summary->nextWorkday);
        self::assertSame('2028-01-03', $summary->nextWorkday->dateIso);
        self::assertSame('Montag, 03.01.2028', $summary->nextWorkday->dateLabel);
        self::assertSame(['07:30 - 15:30'], $summary->nextWorkday->timeBlocks);
    }

    public function testInterveningLeaveAndFreiDaysAreSkippedAndPrivateNotesAreNeverExposed(): void
    {
        $eventWithPrivateNote = new DayEventRecord(
            id: 'evt-1',
            templateId: null,
            code: 'eltern',
            title: 'Elterngespraech',
            startHour: 14,
            startMinute: 0,
            endHour: 15,
            endMinute: 0,
            countsInGroupCoverage: false,
            targetAreaId: null,
            note: 'Raum 2',
            privateNote: 'STRENG VERTRAULICH',
        );

        $summary = $this->resolver->resolve(
            todayIso: '2026-12-18', // Friday
            daysByIsoDate: [
                '2026-12-18' => [
                    'dayEntry' => new DayEntryRecord(5, block1: new ShiftBlockRecord(8, 0, 16, 0), dayEvents: [$eventWithPrivateNote]),
                    'facilityDayNotice' => null,
                ],
                '2026-12-21' => [
                    'dayEntry' => new DayEntryRecord(1, dayNote: 'Frei'),
                    'facilityDayNotice' => null,
                ],
                '2026-12-22' => [
                    'dayEntry' => new DayEntryRecord(2, dayNote: 'U'),
                    'facilityDayNotice' => null,
                ],
                '2026-12-23' => [
                    'dayEntry' => new DayEntryRecord(3, dayNote: 'Urlaub'),
                    'facilityDayNotice' => null,
                ],
                '2026-12-28' => [
                    'dayEntry' => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 16, 0)),
                    'facilityDayNotice' => null,
                ],
            ],
        );

        self::assertSame('Elterngespraech', $summary->today->statusOrNoteLabel);
        self::assertStringNotContainsString('STRENG VERTRAULICH', $summary->today->statusOrNoteLabel);

        self::assertNotNull($summary->nextWorkday);
        self::assertSame('2026-12-28', $summary->nextWorkday->dateIso);
        self::assertSame('Montag, 28.12.2026', $summary->nextWorkday->dateLabel);
        self::assertSame('Dazwischen: Urlaub', $summary->interveningAbsenceSummary);
    }

    public function testNoUpcomingShiftWithinLookaheadWindowReturnsNullCleanly(): void
    {
        $summary = $this->resolver->resolve(
            todayIso: '2026-12-18',
            daysByIsoDate: [],
        );

        self::assertFalse($summary->today->hasWorkShift);
        self::assertSame('Kein Dienst geplant', $summary->today->timeBlocksSummary());
        self::assertNull($summary->nextWorkday);
        self::assertNull($summary->interveningAbsenceSummary);
    }
}
