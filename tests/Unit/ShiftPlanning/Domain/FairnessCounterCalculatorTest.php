<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning\Domain;

use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\FairnessCounterCalculator;
use PHPUnit\Framework\TestCase;

final class FairnessCounterCalculatorTest extends TestCase
{
    public function testBuildsSameYearAndCrossYearRollingWindowLabelsAndHistoricalWeeks(): void
    {
        $calculator = new FairnessCounterCalculator();

        $midYear = new IsoWeek(2026, 24);
        $histMid = $calculator->historicalWeeksBefore($midYear);
        self::assertSame([21, 22, 23], array_map(static fn (IsoWeek $w): int => $w->week, $histMid));
        self::assertSame('KW 21-24 (4 KW, inkl. Entwurf)', $calculator->buildWindowLabel($midYear));

        $crossYear = new IsoWeek(2027, 1);
        $histCross = $calculator->historicalWeeksBefore($crossYear);
        self::assertSame(2026, $histCross[0]->year);
        self::assertSame(51, $histCross[0]->week);
        self::assertSame(53, $histCross[2]->week);
        self::assertSame('KW 51/2026-KW 01/2027 (4 KW, inkl. Entwurf)', $calculator->buildWindowLabel($crossYear));
    }

    public function testCountsHistoricalEarlyAndLateShiftsAndExcludesAbsencesFlextimeAndNonCoverageEvents(): void
    {
        $calculator = new FairnessCounterCalculator();
        $catalog = new AbsenceCodeCatalog();
        $staffId = StaffId::fromString('01950000-0000-7000-8000-000000000301');

        $weekRow1 = new EmployeeWeekRecord(
            staffId: $staffId,
            days: [
                // Covers early (06:15-14:00)
                1 => new DayEntryRecord(
                    dayOfWeek: 1,
                    block1: new ShiftBlockRecord(6, 15, 14, 0),
                ),
                // Contiguous split covering late (16:00-17:00 + 17:00-17:30)
                2 => new DayEntryRecord(
                    dayOfWeek: 2,
                    block1: new ShiftBlockRecord(16, 0, 17, 0),
                    block2: new ShiftBlockRecord(17, 0, 17, 30),
                ),
                // Full-day absence -> excluded even if block1 present
                3 => new DayEntryRecord(
                    dayOfWeek: 3,
                    block1: new ShiftBlockRecord(6, 15, 14, 0),
                    dayNote: 'Urlaub',
                ),
                // Flextime day -> excluded
                4 => new DayEntryRecord(
                    dayOfWeek: 4,
                    block1: new ShiftBlockRecord(6, 15, 14, 0),
                    isFlextimeDay: true,
                    flextimeLabel: 'Homeoffice',
                ),
                // Full-day non-coverage event -> excluded
                5 => new DayEntryRecord(
                    dayOfWeek: 5,
                    block1: new ShiftBlockRecord(9, 0, 17, 30),
                    dayEvents: [
                        new DayEventRecord(
                            id: 'ev-1',
                            templateId: null,
                            code: 'fobi',
                            title: 'Fortbildung',
                            startHour: null,
                            startMinute: null,
                            endHour: null,
                            endMinute: null,
                            countsInGroupCoverage: false,
                        ),
                    ],
                ),
            ],
        );

        // Week 2 uses actualBlock1 override when $applyScheduleActualCorrections is true
        $weekRow2 = new EmployeeWeekRecord(
            staffId: $staffId,
            days: [
                1 => new DayEntryRecord(
                    dayOfWeek: 1,
                    block1: new ShiftBlockRecord(8, 0, 16, 0),
                    actualBlock1: new ShiftBlockRecord(6, 0, 14, 0),
                ),
            ],
        );

        $countsWithActual = $calculator->countHistoricalBase(
            historicalWeekRows: [$weekRow1, $weekRow2, null],
            earlyStartMinutes: 375,
            earlyEndMinutes: 450,
            lateStartMinutes: 990,
            lateEndMinutes: 1050,
            absenceCatalog: $catalog,
            applyScheduleActualCorrections: true,
        );
        self::assertSame(['early' => 2, 'late' => 1], $countsWithActual);

        $countsPlannedOnly = $calculator->countHistoricalBase(
            historicalWeekRows: [$weekRow1, $weekRow2, null],
            earlyStartMinutes: 375,
            earlyEndMinutes: 450,
            lateStartMinutes: 990,
            lateEndMinutes: 1050,
            absenceCatalog: $catalog,
            applyScheduleActualCorrections: false,
        );
        self::assertSame(['early' => 1, 'late' => 1], $countsPlannedOnly);
    }

    public function testExtractsPreviousWeekGhostShiftStrictlyWithoutNotesAbsencesOrFlextime(): void
    {
        $calculator = new FairnessCounterCalculator();
        $catalog = new AbsenceCodeCatalog();

        self::assertNull($calculator->extractPreviousWeekGhostShift(null, $catalog));

        // Absence day -> null (no ghost leaked)
        $sickEntry = new DayEntryRecord(
            dayOfWeek: 1,
            block1: new ShiftBlockRecord(7, 30, 15, 30),
            dayNote: 'Krank mit Attest',
        );
        self::assertNull($calculator->extractPreviousWeekGhostShift($sickEntry, $catalog));

        // Flextime day -> null
        $flexEntry = new DayEntryRecord(
            dayOfWeek: 2,
            block1: new ShiftBlockRecord(8, 0, 16, 0),
            isFlextimeDay: true,
            flextimeLabel: 'Homeoffice',
        );
        self::assertNull($calculator->extractPreviousWeekGhostShift($flexEntry, $catalog));

        // Normal shift with block2 + additionalBlock + note -> ONLY time blocks returned
        $normalEntry = new DayEntryRecord(
            dayOfWeek: 3,
            block1: new ShiftBlockRecord(7, 30, 12, 0),
            block2: new ShiftBlockRecord(13, 0, 16, 0),
            dayNote: 'MPA',
            additionalBlocks: [new ShiftBlockRecord(17, 0, 18, 0)],
        );
        $ghost = $calculator->extractPreviousWeekGhostShift($normalEntry, $catalog);
        self::assertSame([
            'block1' => ['start' => '07:30', 'end' => '12:00'],
            'block2' => ['start' => '13:00', 'end' => '16:00'],
            'additionalBlocks' => [['start' => '17:00', 'end' => '18:00']],
        ], $ghost);
    }
}
