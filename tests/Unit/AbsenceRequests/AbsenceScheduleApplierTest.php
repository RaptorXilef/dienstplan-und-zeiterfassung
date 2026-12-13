<?php

declare(strict_types=1);

namespace App\Tests\Unit\AbsenceRequests;

use App\AbsenceRequests\Domain\AbsenceScheduleApplier;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use PHPUnit\Framework\TestCase;

final class AbsenceScheduleApplierTest extends TestCase
{
    public function testAppliesFullDayAbsencesAndClearsConflictingShiftsWithoutTouchingOtherStaffOrDays(): void
    {
        $expander = new WorkdayRangeExpander();
        $applier = new AbsenceScheduleApplier();

        $staff1 = StaffId::fromString('01950000-0000-7000-8000-000000000301');
        $staff2 = StaffId::fromString('01950000-0000-7000-8000-000000000302');

        $snapshot = new WorkspaceSnapshot(
            facilityId: FacilityId::fromString('01950000-0000-7000-8000-000000000001'),
            planningYear: 2027,
            facilityName: 'Kita Test',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                $this->createStaff($staff1, 'Testkraft Eins'),
                $this->createStaff($staff2, 'Testkraft Zwei'),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 28, // 2027-07-12 (Mo) .. 2027-07-16 (Fr)
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staff1,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0)),
                                2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 0)),
                                4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 14, 0)),
                            ],
                        ),
                        new EmployeeWeekRecord(
                            staffId: $staff2,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 30, 15, 30)),
                            ],
                        ),
                    ],
                ),
            ],
        );

        // Apply vacation Mon-Wed (days 1..3) for staff1
        $slots = $expander->expand('2027-07-12', '2027-07-14');
        $updated = $applier->applyFullDayAbsence($snapshot, $staff1, $slots, 'Urlaub');

        $week28 = $updated->weeks[0];
        $row1 = $this->findRow($week28, $staff1);
        $row2 = $this->findRow($week28, $staff2);

        self::assertNotNull($row1);
        self::assertNull($row1->days[1]->block1);
        self::assertSame('Urlaub', $row1->days[1]->dayNote);
        self::assertNull($row1->days[2]->block1);
        self::assertSame('Urlaub', $row1->days[2]->dayNote);
        self::assertSame('Urlaub', $row1->days[3]->dayNote);

        // Day 4 untouched
        self::assertNotNull($row1->days[4]->block1);
        self::assertSame(8, $row1->days[4]->block1->startHour);
        self::assertSame(14, $row1->days[4]->block1->endHour);

        // Staff 2 completely untouched
        self::assertNotNull($row2);
        self::assertNotNull($row2->days[1]->block1);
        self::assertSame(7, $row2->days[1]->block1->startHour);
        self::assertSame(30, $row2->days[1]->block1->startMinute);

        // Now apply sick leave on Thu-Fri (days 4..5)
        $sickSlots = $expander->expand('2027-07-15', '2027-07-16');
        $withSick = $applier->applyFullDayAbsence($updated, $staff1, $sickSlots, 'Krank mit Attest');
        $row1Sick = $this->findRow($withSick->weeks[0], $staff1);
        self::assertNotNull($row1Sick);
        self::assertNull($row1Sick->days[4]->block1);
        self::assertSame('Krank mit Attest', $row1Sick->days[4]->dayNote);
        self::assertSame('Krank mit Attest', $row1Sick->days[5]->dayNote);
    }

    public function testAppliesHourlyOvertimeReductionByTrimmingAndSplittingShifts(): void
    {
        $expander = new WorkdayRangeExpander();
        $applier = new AbsenceScheduleApplier();
        $staff1 = StaffId::fromString('01950000-0000-7000-8000-000000000301');

        $snapshot = new WorkspaceSnapshot(
            facilityId: FacilityId::fromString('01950000-0000-7000-8000-000000000001'),
            planningYear: 2027,
            facilityName: 'Kita Test',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$this->createStaff($staff1, 'Testkraft Eins')],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 28,
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staff1,
                            days: [
                                // Mon: 08:00-14:00 -> reduce 12:00-14:00 => trims to 08:00-12:00
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0)),
                                // Tue: 08:00-16:00 -> reduce 11:00-13:00 => splits to 08:00-11:00 and 13:00-16:00
                                2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 0)),
                            ],
                        ),
                    ],
                ),
            ],
        );

        $afterMon = $applier->applyHourlyOvertimeReduction(
            snapshot: $snapshot,
            staffId: $staff1,
            workdays: $expander->expand('2027-07-12', '2027-07-12'),
            reductionWindow: new TimeRange(new TimeOfDay(12, 0), new TimeOfDay(14, 0)),
        );

        $rowMon = $this->findRow($afterMon->weeks[0], $staff1);
        self::assertNotNull($rowMon);
        self::assertNotNull($rowMon->days[1]->block1);
        self::assertSame(8, $rowMon->days[1]->block1->startHour);
        self::assertSame(12, $rowMon->days[1]->block1->endHour);
        self::assertNull($rowMon->days[1]->block2);
        self::assertSame('Mehrzeit 12:00-14:00', $rowMon->days[1]->dayNote);

        $afterTue = $applier->applyHourlyOvertimeReduction(
            snapshot: $afterMon,
            staffId: $staff1,
            workdays: $expander->expand('2027-07-13', '2027-07-13'),
            reductionWindow: new TimeRange(new TimeOfDay(11, 0), new TimeOfDay(13, 0)),
        );

        $rowTue = $this->findRow($afterTue->weeks[0], $staff1);
        self::assertNotNull($rowTue);
        self::assertNotNull($rowTue->days[2]->block1);
        self::assertSame(8, $rowTue->days[2]->block1->startHour);
        self::assertSame(11, $rowTue->days[2]->block1->endHour);
        self::assertNotNull($rowTue->days[2]->block2);
        self::assertSame(13, $rowTue->days[2]->block2->startHour);
        self::assertSame(16, $rowTue->days[2]->block2->endHour);
        self::assertSame('Mehrzeit 11:00-13:00', $rowTue->days[2]->dayNote);
    }

    private function createStaff(StaffId $id, string $name): StaffMemberRecord
    {
        return new StaffMemberRecord(
            id: $id,
            displayName: $name,
            personnelNumber: null,
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 2.0,
            regenerationDays: 2.0,
            sortOrder: 0,
            isActive: true,
        );
    }

    private function findRow(WeekScheduleRecord $week, StaffId $staffId): ?EmployeeWeekRecord
    {
        foreach ($week->employeeRows as $row) {
            if ($row->staffId->equals($staffId)) {
                return $row;
            }
        }

        return null;
    }
}
