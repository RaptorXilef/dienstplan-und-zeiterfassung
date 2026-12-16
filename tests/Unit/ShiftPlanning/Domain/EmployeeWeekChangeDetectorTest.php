<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning\Domain;

use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\EmployeeWeekChangeDetector;
use PHPUnit\Framework\TestCase;

final class EmployeeWeekChangeDetectorTest extends TestCase
{
    public function testReturnsNullWhenEmployeeWeekIsUnchangedOrOnlyWhitespaceNoiseDiffers(): void
    {
        $detector = new EmployeeWeekChangeDetector();
        $staffA = StaffId::fromString('01950000-0000-7000-8000-000000000010');
        $staffB = StaffId::fromString('01950000-0000-7000-8000-000000000011');

        $oldWeek = new WeekScheduleRecord(
            weekNumber: 12,
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $staffA,
                    days: [
                        1 => new DayEntryRecord(
                            dayOfWeek: 1,
                            block1: new ShiftBlockRecord(8, 0, 14, 0),
                            dayNote: 'Fruehdienst',
                            dayEvents: [
                                new DayEventRecord(
                                    id: 'evt-1',
                                    templateId: null,
                                    code: 'team',
                                    title: 'Team',
                                    startHour: 13,
                                    startMinute: 0,
                                    endHour: 14,
                                    endMinute: 0,
                                    privateNote: 'Interne Notiz Alt',
                                ),
                            ],
                        ),
                    ],
                ),
            ],
        );

        $newWeek = new WeekScheduleRecord(
            weekNumber: 12,
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $staffA,
                    days: [
                        1 => new DayEntryRecord(
                            dayOfWeek: 1,
                            block1: new ShiftBlockRecord(8, 0, 14, 0),
                            dayNote: '  Fruehdienst  ',
                            dayEvents: [
                                new DayEventRecord(
                                    id: 'evt-2',
                                    templateId: null,
                                    code: 'team',
                                    title: 'Team',
                                    startHour: 13,
                                    startMinute: 0,
                                    endHour: 14,
                                    endMinute: 0,
                                    privateNote: 'Interne Notiz Neu',
                                ),
                            ],
                        ),
                    ],
                ),
                new EmployeeWeekRecord(
                    staffId: $staffB,
                    days: [
                        2 => new DayEntryRecord(
                            dayOfWeek: 2,
                            block1: new ShiftBlockRecord(9, 0, 15, 0),
                        ),
                    ],
                ),
            ],
        );

        self::assertNull($detector->detectChangeSummary($oldWeek, $newWeek, $staffA));
        self::assertSame('Di: Frei -> 09:00-15:00', $detector->detectChangeSummary($oldWeek, $newWeek, $staffB));
    }

    public function testDetectsModifiedAddedRemovedBlocksNotesAndEvents(): void
    {
        $detector = new EmployeeWeekChangeDetector();
        $staffId = StaffId::fromString('01950000-0000-7000-8000-000000000012');

        $oldWeek = new WeekScheduleRecord(
            weekNumber: 14,
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $staffId,
                    days: [
                        1 => new DayEntryRecord(
                            dayOfWeek: 1,
                            block1: new ShiftBlockRecord(8, 0, 14, 0),
                        ),
                        3 => new DayEntryRecord(
                            dayOfWeek: 3,
                            dayNote: 'Urlaub',
                        ),
                        4 => new DayEntryRecord(
                            dayOfWeek: 4,
                            block1: new ShiftBlockRecord(7, 30, 13, 30),
                        ),
                    ],
                ),
            ],
        );

        $newWeek = new WeekScheduleRecord(
            weekNumber: 14,
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $staffId,
                    days: [
                        1 => new DayEntryRecord(
                            dayOfWeek: 1,
                            block1: new ShiftBlockRecord(9, 0, 15, 0),
                            additionalBlocks: [new ShiftBlockRecord(16, 0, 17, 0)],
                        ),
                        3 => new DayEntryRecord(
                            dayOfWeek: 3,
                            block1: new ShiftBlockRecord(8, 0, 14, 0),
                        ),
                        5 => new DayEntryRecord(
                            dayOfWeek: 5,
                            dayEvents: [
                                new DayEventRecord(
                                    id: 'evt-fobi',
                                    templateId: null,
                                    code: 'fortbildung',
                                    title: 'Fortbildung',
                                    startHour: 9,
                                    startMinute: 0,
                                    endHour: 12,
                                    endMinute: 0,
                                ),
                            ],
                        ),
                    ],
                ),
            ],
        );

        $summary = $detector->detectChangeSummary($oldWeek, $newWeek, $staffId);
        self::assertNotNull($summary);
        self::assertStringContainsString('Mo: 08:00-14:00 -> 09:00-15:00, 16:00-17:00', $summary);
        self::assertStringContainsString('Mi: Urlaub -> 08:00-14:00', $summary);
        self::assertStringContainsString('Do: 07:30-13:30 -> Frei', $summary);
        self::assertStringContainsString('Fr: Frei -> Fortbildung (09:00-12:00)', $summary);
    }
}
