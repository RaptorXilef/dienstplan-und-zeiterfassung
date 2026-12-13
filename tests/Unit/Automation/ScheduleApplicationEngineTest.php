<?php

declare(strict_types=1);

namespace App\Tests\Unit\Automation;

use App\Automation\Domain\ApplyConflictMode;
use App\Automation\Domain\ScheduleApplicationEngine;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\RecurringPatternRecord;
use App\Contracts\Workspace\RollingRotationRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WeekTemplateRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use PHPUnit\Framework\TestCase;

final class ScheduleApplicationEngineTest extends TestCase
{
    private ScheduleApplicationEngine $engine;

    protected function setUp(): void
    {
        $this->engine = new ScheduleApplicationEngine();
    }

    public function testWeekTemplatePreservesAbsencesAndHolidaysInBothConflictModes(): void
    {
        $staffA = $this->makeStaff('0195b6a0-0000-7000-8000-000000000101', 'MA A');

        $existingWeek = new WeekScheduleRecord(
            weekNumber: 5,
            facilityDayNotices: [3 => 'Feiertag'],
            employeeRows: [
                new EmployeeWeekRecord($staffA->id, [
                    1 => new DayEntryRecord(1, dayNote: 'Urlaub'),
                    2 => new DayEntryRecord(2, dayNote: 'Krank'),
                    4 => new DayEntryRecord(4, block1: new ShiftBlockRecord(9, 0, 15, 0)),
                ]),
            ],
        );

        $snapshot = $this->makeSnapshot([$staffA], [$existingWeek]);

        $template = new WeekTemplateRecord(
            id: 'tpl-1',
            name: 'Standard',
            rows: [
                new EmployeeWeekRecord($staffA->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(7, 30, 15, 30)),
                    2 => new DayEntryRecord(2, block1: new ShiftBlockRecord(7, 30, 15, 30)),
                    3 => new DayEntryRecord(3, block1: new ShiftBlockRecord(7, 30, 15, 30)),
                    4 => new DayEntryRecord(4, block1: new ShiftBlockRecord(7, 30, 15, 30)),
                    5 => new DayEntryRecord(5, block1: new ShiftBlockRecord(7, 30, 15, 30)),
                ]),
            ],
        );

        // Mode 1: PreserveAbsencesAndExisting -> only Day 5 applied!
        $safeResult = $this->engine->applyWeekTemplate(
            $snapshot,
            $template,
            5,
            5,
            ApplyConflictMode::PreserveAbsencesAndExisting,
        );

        self::assertSame(1, $safeResult->summary->appliedDays);
        self::assertSame(2, $safeResult->summary->skippedAbsenceDays);
        self::assertSame(1, $safeResult->summary->skippedHolidayDays);
        self::assertSame(1, $safeResult->summary->skippedExistingDays);

        $safeDays = $safeResult->snapshot->weeks[0]->employeeRows[0]->days;
        self::assertSame('Urlaub', $safeDays[1]->dayNote);
        self::assertNull($safeDays[1]->block1);
        self::assertSame('Krank', $safeDays[2]->dayNote);
        self::assertArrayNotHasKey(3, $safeDays);
        self::assertSame(9, $safeDays[4]->block1?->startHour);
        self::assertSame(7, $safeDays[5]->block1?->startHour);

        // Mode 2: PreserveAbsencesOnly -> Day 4 overwritten + Day 5 applied, absences & holiday STILL protected!
        $overwriteResult = $this->engine->applyWeekTemplate(
            $snapshot,
            $template,
            5,
            5,
            ApplyConflictMode::PreserveAbsencesOnly,
        );

        self::assertSame(2, $overwriteResult->summary->appliedDays);
        self::assertSame(2, $overwriteResult->summary->skippedAbsenceDays);
        self::assertSame(1, $overwriteResult->summary->skippedHolidayDays);
        self::assertSame(0, $overwriteResult->summary->skippedExistingDays);

        $overwriteDays = $overwriteResult->snapshot->weeks[0]->employeeRows[0]->days;
        self::assertSame('Urlaub', $overwriteDays[1]->dayNote);
        self::assertSame('Krank', $overwriteDays[2]->dayNote);
        self::assertArrayNotHasKey(3, $overwriteDays);
        self::assertSame(7, $overwriteDays[4]->block1?->startHour);
        self::assertSame(7, $overwriteDays[5]->block1?->startHour);
    }

    public function testRecurringPatternAppliesCleanlyAcrossMultiWeekRange(): void
    {
        $staffA = $this->makeStaff('0195b6a0-0000-7000-8000-000000000101', 'MA Teilzeit');
        $snapshot = $this->makeSnapshot([$staffA]);

        $pattern = new RecurringPatternRecord(
            id: 'pat-1',
            name: 'Mo-Mi Fix',
            staffId: $staffA->id,
            days: [
                1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 14, 0)),
                2 => new DayEntryRecord(2, block1: new ShiftBlockRecord(8, 0, 14, 0)),
                3 => new DayEntryRecord(3, block1: new ShiftBlockRecord(8, 0, 14, 0)),
            ],
            isActive: true,
        );

        $result = $this->engine->applyRecurringPatterns($snapshot, [$pattern], 2, 4);

        self::assertSame(9, $result->summary->appliedDays);
        self::assertCount(3, $result->snapshot->weeks);
        foreach ($result->snapshot->weeks as $week) {
            self::assertCount(1, $week->employeeRows);
            self::assertCount(3, $week->employeeRows[0]->days);
            self::assertSame(8, $week->employeeRows[0]->days[1]->block1?->startHour);
        }
    }

    public function testRollingRotationRotatesDeterministicallyAndEmitsWarningWhenParticipantOnLeave(): void
    {
        $staffA = $this->makeStaff('0195b6a0-0000-7000-8000-000000000101', 'MA A');
        $staffB = $this->makeStaff('0195b6a0-0000-7000-8000-000000000102', 'MA B');
        $staffC = $this->makeStaff('0195b6a0-0000-7000-8000-000000000103', 'MA C');

        // In KW 2, MA B is on Urlaub on Wednesday (day 3)
        $week2 = new WeekScheduleRecord(
            weekNumber: 2,
            employeeRows: [
                new EmployeeWeekRecord($staffB->id, [
                    3 => new DayEntryRecord(3, dayNote: 'Urlaub'),
                ]),
            ],
        );

        $snapshot = $this->makeSnapshot([$staffA, $staffB, $staffC], [$week2]);

        $rotation = new RollingRotationRecord(
            id: 'rot-1',
            name: 'Fruehdienst Rotation',
            shiftTypeId: null,
            weekdays: [1, 3],
            startHour: 6,
            startMinute: 15,
            endHour: 7,
            endMinute: 30,
            dayNote: 'Schluessel',
            participantStaffIds: [$staffA->id, $staffB->id, $staffC->id],
            anchorWeek: 1,
            rotationIntervalWeeks: 1,
            isActive: true,
        );

        $result = $this->engine->applyRollingRotation($snapshot, $rotation, 1, 8);

        // 8 weeks * 2 weekdays = 16 slots, minus 1 Urlaub skip = 15 applied
        self::assertSame(15, $result->summary->appliedDays);
        self::assertSame(1, $result->summary->skippedAbsenceDays);
        self::assertCount(1, $result->summary->warnings);
        self::assertStringContainsString('KW 2 Mi: MA B abwesend (Urlaub)', $result->summary->warnings[0]);

        // Deterministic rotation sequence for KW 1..8: A, B, C, A, B, C, A, B
        $expectedSequence = [
            1 => $staffA->id,
            2 => $staffB->id,
            3 => $staffC->id,
            4 => $staffA->id,
            5 => $staffB->id,
            6 => $staffC->id,
            7 => $staffA->id,
            8 => $staffB->id,
        ];

        $weeksByNum = [];
        foreach ($result->snapshot->weeks as $week) {
            $weeksByNum[$week->weekNumber] = $week;
        }

        foreach ($expectedSequence as $weekNum => $expectedStaffId) {
            self::assertArrayHasKey($weekNum, $weeksByNum);
            $rows = $weeksByNum[$weekNum]->employeeRows;
            self::assertCount(1, $rows);
            self::assertTrue($rows[0]->staffId->equals($expectedStaffId));
            self::assertSame(6, $rows[0]->days[1]->block1?->startHour);
            self::assertSame('Schluessel', $rows[0]->days[1]->dayNote);
        }

        // KW 2 Wednesday stayed Urlaub (never overwritten!)
        $kw2Days = $weeksByNum[2]->employeeRows[0]->days;
        self::assertSame('Urlaub', $kw2Days[3]->dayNote);
        self::assertNull($kw2Days[3]->block1);
    }

    public function testAreaScopedPlannerNeverTouchesEmployeesOutsideAllowedAreas(): void
    {
        $areaA = AreaId::fromString('0195b6a0-0000-7000-8000-000000000010');
        $areaB = AreaId::fromString('0195b6a0-0000-7000-8000-000000000020');

        $staffInAreaA = $this->makeStaff('0195b6a0-0000-7000-8000-000000000101', 'MA A', $areaA);
        $staffInAreaB = $this->makeStaff('0195b6a0-0000-7000-8000-000000000102', 'MA B', $areaB);

        $snapshot = $this->makeSnapshot([$staffInAreaA, $staffInAreaB]);

        $template = new WeekTemplateRecord(
            id: 'tpl-scoped',
            name: 'Gesamt-Vorlage',
            rows: [
                new EmployeeWeekRecord($staffInAreaA->id, [1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 14, 0))]),
                new EmployeeWeekRecord($staffInAreaB->id, [1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 14, 0))]),
            ],
        );

        $result = $this->engine->applyWeekTemplate(
            snapshot: $snapshot,
            template: $template,
            fromWeek: 3,
            toWeek: 3,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
            allowedAreaIds: [$areaA],
        );

        self::assertSame(1, $result->summary->appliedDays);
        self::assertSame(1, $result->summary->skippedOutOfScopeRows);
        self::assertCount(1, $result->snapshot->weeks[0]->employeeRows);
        self::assertTrue($result->snapshot->weeks[0]->employeeRows[0]->staffId->equals($staffInAreaA->id));
    }

    private function makeStaff(string $id, string $name, ?AreaId $areaId = null): StaffMemberRecord
    {
        return new StaffMemberRecord(
            id: StaffId::fromString($id),
            displayName: $name,
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
        );
    }

    /**
     * @param list<StaffMemberRecord>  $staff
     * @param list<WeekScheduleRecord> $weeks
     */
    private function makeSnapshot(array $staff, array $weeks = []): WorkspaceSnapshot
    {
        return new WorkspaceSnapshot(
            facilityId: FacilityId::fromString('0195b6a0-0000-7000-8000-000000000001'),
            planningYear: 2026,
            facilityName: 'Kita Test',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: $staff,
            weeks: $weeks,
        );
    }
}
