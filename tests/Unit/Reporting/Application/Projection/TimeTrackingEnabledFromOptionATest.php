<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reporting\Application\Projection;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\Projection\AnnualWorkspaceProjectionService;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use PHPUnit\Framework\TestCase;

final class TimeTrackingEnabledFromOptionATest extends TestCase
{
    public function testOptionASuppressesUnpunchedPastWorkdaysOnlyFromStartDateOnwards(): void
    {
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-0000000016f1');
        $areaId = AreaId::fromString('01950000-0000-7000-8000-0000000016f2');
        $staffId = StaffId::fromString('01950000-0000-7000-8000-0000000016f3');

        $staff = new StaffMemberRecord(
            id: $staffId,
            displayName: 'Erika Muster',
            personnelNumber: 'PN-16F',
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 2.0,
            regenerationDays: 2.0,
            sortOrder: 0,
            isActive: true,
        );

        // KW 50 2026: Mon 2026-12-07 .. Fri 2026-12-11
        // KW 51 2026: Mon 2026-12-14 .. Fri 2026-12-18
        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Option A',
            facilityType: 'kita',
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaId, $facilityId, 'Gruppe A', 0)],
            staffMembers: [$staff],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 50,
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                // Tue 2026-12-08: strictly BEFORE timeTrackingEnabledFrom (2026-12-10) -> keeps planned shift!
                                2 => new DayEntryRecord(2, new ShiftBlockRecord(7, 30, 16, 0)),
                                // Thu 2026-12-10: ON timeTrackingEnabledFrom, Fobi work-like code -> credits target (NOT unpunched!)
                                4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 0), null, 'Fobi'),
                                // Fri 2026-12-11: AFTER timeTrackingEnabledFrom, past regular shift, unpunched -> Nicht gestempelt!
                                5 => new DayEntryRecord(5, new ShiftBlockRecord(7, 30, 16, 0)),
                            ],
                        ),
                    ],
                ),
                new WeekScheduleRecord(
                    weekNumber: 51,
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                // Mon 2026-12-14: past day with OPEN past punch -> must NOT be marked isUnpunchedPastWorkday
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 30, 16, 0)),
                                // Tue 2026-12-15: TODAY -> must NOT be marked isUnpunchedPastWorkday
                                2 => new DayEntryRecord(2, new ShiftBlockRecord(7, 30, 16, 0)),
                                // Wed 2026-12-16: FUTURE -> must NOT be marked isUnpunchedPastWorkday
                                3 => new DayEntryRecord(3, new ShiftBlockRecord(7, 30, 16, 0)),
                            ],
                        ),
                    ],
                ),
            ],
        );

        $service = new AnnualWorkspaceProjectionService();
        $projection = $service->project(
            snapshot: $snapshot,
            useTrackedTime: true,
            timeTrackingEnabled: true,
            timeTrackingEnabledFrom: new \DateTimeImmutable('2026-12-10 00:00:00', new \DateTimeZone('UTC')),
            today: new \DateTimeImmutable('2026-12-15 00:00:00', new \DateTimeZone('UTC')),
            openPastPunchDatesByStaff: [
                $staffId->toString() => ['2026-12-14' => true],
            ],
        );

        $emp = $projection->findEmployee($staffId);
        self::assertNotNull($emp);

        // Dec 8 (before start date): planned shift kept intact (07:30-16:00 = 8h30 - 30m break = 480 min)
        $dec08 = $emp->daysByIsoDate['2026-12-08'];
        self::assertFalse($dec08->isUnpunchedPastWorkday);
        self::assertNotNull($dec08->block1);
        self::assertSame(480, $dec08->netTime->toInt());
        self::assertSame(30, $dec08->breakMinutes);

        // Dec 10 (on start date, Fobi): work-like neutral code credits daily target (480 min), 0 break, NOT unpunched
        $dec10 = $emp->daysByIsoDate['2026-12-10'];
        self::assertFalse($dec10->isUnpunchedPastWorkday);
        self::assertNull($dec10->block1);
        self::assertSame(480, $dec10->netTime->toInt());
        self::assertSame(0, $dec10->breakMinutes);

        // Dec 11 (after start date, past unpunched regular shift): Option A -> 00:00 net, 0 break, -480 delta!
        $dec11 = $emp->daysByIsoDate['2026-12-11'];
        self::assertTrue($dec11->isUnpunchedPastWorkday);
        self::assertNull($dec11->block1);
        self::assertSame(0, $dec11->netTime->toInt());
        self::assertSame(0, $dec11->breakMinutes);
        self::assertSame(480, $dec11->effectiveDailyTarget->toInt());
        self::assertSame(-480, $dec11->dailyDelta->toInt());

        // Dec 14 (open past punch): NOT marked as isUnpunchedPastWorkday
        $dec14 = $emp->daysByIsoDate['2026-12-14'];
        self::assertFalse($dec14->isUnpunchedPastWorkday);

        // Dec 15 (today) and Dec 16 (future): NEVER marked as isUnpunchedPastWorkday
        $dec15 = $emp->daysByIsoDate['2026-12-15'];
        self::assertFalse($dec15->isUnpunchedPastWorkday);
        $dec16 = $emp->daysByIsoDate['2026-12-16'];
        self::assertFalse($dec16->isUnpunchedPastWorkday);
    }
}
