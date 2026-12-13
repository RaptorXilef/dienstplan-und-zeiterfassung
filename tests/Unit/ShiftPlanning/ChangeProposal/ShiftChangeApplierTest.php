<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning\ChangeProposal;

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
use App\ShiftPlanning\Application\ChangeProposal\ShiftChangeApplier;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalType;
use PHPUnit\Framework\TestCase;

final class ShiftChangeApplierTest extends TestCase
{
    private ShiftChangeApplier $applier;
    private StaffId $ma1;
    private StaffId $ma2;

    protected function setUp(): void
    {
        $this->applier = new ShiftChangeApplier();
        $this->ma1 = StaffId::fromString('0195b6a0-0000-7000-8000-000000000101');
        $this->ma2 = StaffId::fromString('0195b6a0-0000-7000-8000-000000000102');
    }

    public function testAppliesDifferentContractHoursShiftSwapToBothEmployees(): void
    {
        $snapshot = $this->createSnapshotWithWeek6([
            new EmployeeWeekRecord(
                staffId: $this->ma1,
                days: [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(9, 0, 17, 30)),
                    2 => new DayEntryRecord(2, block1: new ShiftBlockRecord(8, 0, 16, 30)),
                ],
            ),
            new EmployeeWeekRecord(
                staffId: $this->ma2,
                days: [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 14, 0)),
                ],
            ),
        ]);

        // Monday of KW 6 / 2026 = 2026-02-02
        $updated = $this->applier->apply(
            snapshot: $snapshot,
            type: ShiftChangeProposalType::ShiftSwap,
            workDate: new \DateTimeImmutable('2026-02-02', new \DateTimeZone('UTC')),
            initiatorStaffId: $this->ma1,
            partnerStaffId: $this->ma2,
            initiatorBlock1: new ShiftBlockRecord(7, 30, 16, 0),
            partnerBlock1: new ShiftBlockRecord(11, 30, 17, 30),
        );

        $rows = $this->indexWeekRows($updated, 6);

        $ma1Mon = $rows[$this->ma1->toString()]->days[1]->block1;
        $ma1Tue = $rows[$this->ma1->toString()]->days[2]->block1;
        $ma2Mon = $rows[$this->ma2->toString()]->days[1]->block1;

        self::assertNotNull($ma1Mon);
        self::assertSame([7, 30, 16, 0], [$ma1Mon->startHour, $ma1Mon->startMinute, $ma1Mon->endHour, $ma1Mon->endMinute]);

        // Tuesday remains untouched
        self::assertNotNull($ma1Tue);
        self::assertSame([8, 0, 16, 30], [$ma1Tue->startHour, $ma1Tue->startMinute, $ma1Tue->endHour, $ma1Tue->endMinute]);

        self::assertNotNull($ma2Mon);
        self::assertSame([11, 30, 17, 30], [$ma2Mon->startHour, $ma2Mon->startMinute, $ma2Mon->endHour, $ma2Mon->endMinute]);
    }

    public function testSickCoverageAndShiftExtensionLeaveSickColleagueUntouched(): void
    {
        $snapshot = $this->createSnapshotWithWeek6([
            new EmployeeWeekRecord(
                staffId: $this->ma1,
                days: [
                    1 => new DayEntryRecord(1, block1: null, dayNote: 'Krank mit Attest'),
                    2 => new DayEntryRecord(2, block1: null, dayNote: 'Krank'),
                ],
            ),
            new EmployeeWeekRecord(
                staffId: $this->ma2,
                days: [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 14, 0)),
                    2 => new DayEntryRecord(2, block1: new ShiftBlockRecord(9, 0, 15, 0)),
                ],
            ),
        ]);

        // Monday: SickCoverage
        $afterCoverage = $this->applier->apply(
            snapshot: $snapshot,
            type: ShiftChangeProposalType::SickCoverage,
            workDate: new \DateTimeImmutable('2026-02-02', new \DateTimeZone('UTC')),
            initiatorStaffId: $this->ma2,
            partnerStaffId: $this->ma1,
            initiatorBlock1: new ShiftBlockRecord(11, 30, 17, 30),
        );

        // Tuesday: ShiftExtension (09:00-15:00 -> 07:30-16:00)
        $afterExtension = $this->applier->apply(
            snapshot: $afterCoverage,
            type: ShiftChangeProposalType::ShiftExtension,
            workDate: new \DateTimeImmutable('2026-02-03', new \DateTimeZone('UTC')),
            initiatorStaffId: $this->ma2,
            partnerStaffId: $this->ma1,
            initiatorBlock1: new ShiftBlockRecord(7, 30, 16, 0),
        );

        $rows = $this->indexWeekRows($afterExtension, 6);

        // MA1 sick notes remain completely untouched
        self::assertNull($rows[$this->ma1->toString()]->days[1]->block1);
        self::assertSame('Krank mit Attest', $rows[$this->ma1->toString()]->days[1]->dayNote);
        self::assertNull($rows[$this->ma1->toString()]->days[2]->block1);
        self::assertSame('Krank', $rows[$this->ma1->toString()]->days[2]->dayNote);

        // MA2 shifts updated cleanly
        $ma2Mon = $rows[$this->ma2->toString()]->days[1]->block1;
        $ma2Tue = $rows[$this->ma2->toString()]->days[2]->block1;
        self::assertNotNull($ma2Mon);
        self::assertSame([11, 30, 17, 30], [$ma2Mon->startHour, $ma2Mon->startMinute, $ma2Mon->endHour, $ma2Mon->endMinute]);
        self::assertNotNull($ma2Tue);
        self::assertSame([7, 30, 16, 0], [$ma2Tue->startHour, $ma2Tue->startMinute, $ma2Tue->endHour, $ma2Tue->endMinute]);
    }

    /**
     * @param list<EmployeeWeekRecord> $rows
     */
    private function createSnapshotWithWeek6(array $rows): WorkspaceSnapshot
    {
        return new WorkspaceSnapshot(
            facilityId: FacilityId::fromString('0195b6a0-0000-7000-8000-000000000010'),
            planningYear: 2026,
            facilityName: 'Applier Test Kita',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [
                new StaffMemberRecord($this->ma1, 'MA 1', null, null, false, 5, 40.0, 30.0, 0.0, 0, 0.0, 0.0, 1, true),
                new StaffMemberRecord($this->ma2, 'MA 2', null, null, false, 5, 30.0, 30.0, 0.0, 0, 0.0, 0.0, 2, true),
            ],
            weeks: [
                new WeekScheduleRecord(weekNumber: 6, employeeRows: $rows),
            ],
        );
    }

    /**
     * @return array<string, EmployeeWeekRecord>
     */
    private function indexWeekRows(WorkspaceSnapshot $snapshot, int $weekNumber): array
    {
        $indexed = [];
        foreach ($snapshot->weeks as $week) {
            if ($week->weekNumber !== $weekNumber) {
                continue;
            }
            foreach ($week->employeeRows as $row) {
                $indexed[$row->staffId->toString()] = $row;
            }
        }

        return $indexed;
    }
}
