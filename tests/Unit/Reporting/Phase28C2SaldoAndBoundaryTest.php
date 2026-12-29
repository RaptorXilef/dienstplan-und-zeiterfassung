<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reporting;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RoleDefaultPermissions;
use App\Contracts\Security\UserRole;
use App\Contracts\TimeTracking\TrackedDaySummary;
use App\Contracts\TimeTracking\TrackedWorkTimeProviderInterface;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetHandler;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetQuery;
use App\Reporting\Application\Projection\AnnualWorkspaceProjectionService;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use PHPUnit\Framework\TestCase;

final class Phase28C2SaldoAndBoundaryTest extends TestCase
{
    public function testPartTime4Day32hWorkingFiveDaysShowsPlus8hInTimesheetAndAnnualSummary(): void
    {
        $facilityId = FacilityId::fromString('0195c200-0000-7000-8000-000000000001');
        $staffId = StaffId::fromString('0195c200-0000-7000-8000-000000000101');
        $publishedAt = new \DateTimeImmutable('2027-01-01 08:00:00', new \DateTimeZone('UTC'));

        // 4d / 32h Even contract working 5 full 8h net days (08:00-16:30 => 480m net each) in 2027-W01
        $days = [];
        for ($d = 1; $d <= 5; ++$d) {
            $days[$d] = new DayEntryRecord($d, new ShiftBlockRecord(8, 0, 16, 30));
        }

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Kita Teilzeit',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                $this->createStaff($staffId, 'Tina Teilzeit', weeklyWorkDays: 4, weeklyHours: 32.0),
            ],
            weeks: [
                (new WeekScheduleRecord(1, [], [new EmployeeWeekRecord($staffId, $days)]))
                    ->markPublished($publishedAt, 'tester'),
            ],
        );

        $projectionService = new AnnualWorkspaceProjectionService();
        $annual = $projectionService->project($snapshot, publishedOnly: true);
        $empProjection = $annual->findEmployee($staffId);
        self::assertNotNull($empProjection);
        self::assertSame(1920, $empProjection->totalTargetTime->toInt());
        self::assertSame(2400, $empProjection->totalNetTime->toInt());
        self::assertSame(480, $empProjection->endOvertimeBalance->toInt());

        // Friday (5th worked day) carries 00:00 target so Mo-Fr sum equals 32:00 exactly
        self::assertSame(480, $empProjection->daysByIsoDate['2027-01-04']->effectiveDailyTarget->toInt());
        self::assertSame(480, $empProjection->daysByIsoDate['2027-01-07']->effectiveDailyTarget->toInt());
        self::assertSame(0, $empProjection->daysByIsoDate['2027-01-08']->effectiveDailyTarget->toInt());
        self::assertSame(480, $empProjection->daysByIsoDate['2027-01-08']->dailyDelta->toInt());

        $handler = new BuildEmployeeTimesheetHandler(
            $this->createDirectory($facilityId, 'Kita Teilzeit', 2027),
            $this->createInMemoryRepo([2027 => $snapshot]),
            $this->fixedClock('2027-02-05'),
            $projectionService,
        );
        $jan = $handler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 1, $this->createActor($facilityId)));

        self::assertSame(1920, $jan->totalTargetMinutes);
        self::assertSame(2400, $jan->totalNetMinutes);
        self::assertSame(480, $jan->closingOvertimeMinutes);
        self::assertSame('+08:00', $jan->closingOvertimeFormatted);
        self::assertSame($empProjection->endOvertimeBalance->toInt(), $jan->closingOvertimeMinutes);
    }

    public function testFullTimeAndTimeOnlyMissingFridayShowsMinus8hInTimesheetAndAnnualSummary(): void
    {
        $facilityId = FacilityId::fromString('0195c200-0000-7000-8000-000000000002');
        $staffId = StaffId::fromString('0195c200-0000-7000-8000-000000000102');

        // Time-only employee (isScheduledInRoster = false, 5d / 40h) punched Mon-Thu (8h net each), Friday unlogged!
        $trackedByDate = [
            '2027-01-04' => $this->createTrackedDay('2027-01-04', $staffId, 8, 0, 16, 30, 30, 480),
            '2027-01-05' => $this->createTrackedDay('2027-01-05', $staffId, 8, 0, 16, 30, 30, 480),
            '2027-01-06' => $this->createTrackedDay('2027-01-06', $staffId, 8, 0, 16, 30, 30, 480),
            '2027-01-07' => $this->createTrackedDay('2027-01-07', $staffId, 8, 0, 16, 30, 30, 480),
        ];

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Kita TimeOnly',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Tom TimeOnly',
                    personnelNumber: null,
                    areaId: null,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                    entryDate: '2027-01-04',
                    exitDate: '2027-01-10',
                    isScheduledInRoster: false,
                ),
            ],
            weeks: [],
        );

        $trackedProvider = $this->createTrackedProvider([2027 => [$staffId->toString() => $trackedByDate]]);
        $projectionService = new AnnualWorkspaceProjectionService(trackedWorkTimeProvider: $trackedProvider);

        $annual = $projectionService->project(
            $snapshot,
            useTrackedTime: true,
            publishedOnly: true,
            timeTrackingEnabled: true,
            today: new \DateTimeImmutable('2027-02-05', new \DateTimeZone('UTC')),
        );
        $empProjection = $annual->findEmployee($staffId);
        self::assertNotNull($empProjection);
        self::assertSame(2400, $empProjection->totalTargetTime->toInt());
        self::assertSame(1920, $empProjection->totalNetTime->toInt());
        self::assertSame(-480, $empProjection->endOvertimeBalance->toInt());

        // Missing Friday carries its 8h target and produces -08:00 delta
        self::assertSame(480, $empProjection->daysByIsoDate['2027-01-08']->effectiveDailyTarget->toInt());
        self::assertSame(-480, $empProjection->daysByIsoDate['2027-01-08']->dailyDelta->toInt());

        $handler = new BuildEmployeeTimesheetHandler(
            $this->createDirectory($facilityId, 'Kita TimeOnly', 2027, timeTrackingEnabled: true),
            $this->createInMemoryRepo([2027 => $snapshot]),
            $this->fixedClock('2027-02-05'),
            $projectionService,
            trackedWorkTimeProvider: $trackedProvider,
        );
        $jan = $handler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 1, $this->createActor($facilityId)));

        self::assertSame(2400, $jan->totalTargetMinutes);
        self::assertSame(1920, $jan->totalNetMinutes);
        self::assertSame(-480, $jan->closingOvertimeMinutes);
        self::assertSame('-08:00', $jan->closingOvertimeFormatted);
        self::assertSame($empProjection->endOvertimeBalance->toInt(), $jan->closingOvertimeMinutes);
    }

    public function test2027JanuaryFirstBoundaryProjectsInBothModesWithoutDoubleCounting(): void
    {
        $facilityId = FacilityId::fromString('0195c200-0000-7000-8000-000000000003');
        $staffId = StaffId::fromString('0195c200-0000-7000-8000-000000000103');
        $publishedAt = new \DateTimeImmutable('2026-12-20 08:00:00', new \DateTimeZone('UTC'));

        // 2026-W53 covers Mon 2026-12-28 .. Fri 2027-01-01 (Neujahr / Feiertag) .. Sun 2027-01-03
        $snapshot2026 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Jahreswechsel',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$this->createStaff($staffId, 'Jana Jahreswechsel')],
            weeks: [
                (new WeekScheduleRecord(
                    weekNumber: 53,
                    facilityDayNotices: [5 => 'Feiertag'],
                    employeeRows: [
                        new EmployeeWeekRecord($staffId, [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                            2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                            3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                            4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                        ]),
                    ],
                ))->markPublished($publishedAt, 'tester'),
            ],
        );

        // 2027 starts with +01:00 carryover from 2026 (which already settled 2026-W53!)
        // In 2027-W01 (Jan 4-8): Mon +30m, Tue-Fri exact 8h -> +30m for 2027 => closing +90m (+01:30)
        $snapshot2027 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Kita Jahreswechsel',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$this->createStaff($staffId, 'Jana Jahreswechsel', overtimeCarryoverMinutes: 60)],
            weeks: [
                (new WeekScheduleRecord(
                    weekNumber: 1,
                    employeeRows: [
                        new EmployeeWeekRecord($staffId, [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 0)),
                            2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                            3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                            4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                            5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
                        ]),
                    ],
                ))->markPublished($publishedAt, 'tester'),
            ],
        );

        $repo = $this->createInMemoryRepo([2026 => $snapshot2026, 2027 => $snapshot2027]);
        $actor = $this->createActor($facilityId);

        // 1. Schedule Mode: 2027-01-01 shows Feiertag + "Saldo in 2026-W53 beruecksichtigt" with 0 delta (zero double-counting!)
        $scheduleProjection = new AnnualWorkspaceProjectionService();
        $scheduleHandler = new BuildEmployeeTimesheetHandler(
            $this->createDirectory($facilityId, 'Kita Jahreswechsel', 2027, timeTrackingEnabled: false),
            $repo,
            $this->fixedClock('2028-01-10'),
            $scheduleProjection,
        );
        $janSchedule = $scheduleHandler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 1, $actor));
        $decSchedule = $scheduleHandler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 12, $actor));

        $jan1Schedule = $janSchedule->days[0];
        self::assertSame('2027-01-01', $jan1Schedule->isoDate);
        self::assertStringContainsString('Feiertag', $jan1Schedule->remark);
        self::assertStringContainsString('Saldo in 2026-W53 beruecksichtigt', $jan1Schedule->remark);
        self::assertSame(0, $jan1Schedule->dailyDeltaMinutes);
        self::assertSame(90, $janSchedule->closingOvertimeMinutes);
        self::assertSame(90, $decSchedule->closingOvertimeMinutes);

        $annualSchedule = $scheduleProjection->projectPeriod(
            period: AnnualCutoffDate::calendarYear()->resolvePeriodByEndYear(2027),
            primarySnapshot: $snapshot2027,
            snapshotsByYear: [2026 => $snapshot2026, 2027 => $snapshot2027],
            publishedOnly: true,
        )->findEmployee($staffId);
        self::assertNotNull($annualSchedule);
        self::assertSame($annualSchedule->endOvertimeBalance->toInt(), $decSchedule->closingOvertimeMinutes);

        // 2. Tracked-Time Mode: New Year's Eve spillover on 2027-01-01 (00:00-04:30) renders cleanly with ZERO double-counting!
        $trackedByDate = [
            '2027-01-01' => new TrackedDaySummary(
                date: '2027-01-01',
                staffId: $staffId,
                checkInHour: 0,
                checkInMinute: 0,
                checkOutHour: 4,
                checkOutMinute: 30,
                recordedBreakMinutes: 0,
                effectiveBreakMinutes: 0,
                netMinutes: 270,
                wasRetroactivelyEdited: false,
                confirmationStatus: 'auto_confirmed',
                continuesFromPreviousDay: true,
            ),
            '2027-01-04' => $this->createTrackedDay('2027-01-04', $staffId, 8, 0, 17, 0, 30, 510),
            '2027-01-05' => $this->createTrackedDay('2027-01-05', $staffId, 8, 0, 16, 30, 30, 480),
            '2027-01-06' => $this->createTrackedDay('2027-01-06', $staffId, 8, 0, 16, 30, 30, 480),
            '2027-01-07' => $this->createTrackedDay('2027-01-07', $staffId, 8, 0, 16, 30, 30, 480),
            '2027-01-08' => $this->createTrackedDay('2027-01-08', $staffId, 8, 0, 16, 30, 30, 480),
        ];
        $trackedProvider = $this->createTrackedProvider([2027 => [$staffId->toString() => $trackedByDate]]);
        $trackedProjection = new AnnualWorkspaceProjectionService(trackedWorkTimeProvider: $trackedProvider);
        $trackedHandler = new BuildEmployeeTimesheetHandler(
            $this->createDirectory($facilityId, 'Kita Jahreswechsel', 2027, timeTrackingEnabled: true),
            $repo,
            $this->fixedClock('2028-01-10'),
            $trackedProjection,
            trackedWorkTimeProvider: $trackedProvider,
        );

        $janTracked = $trackedHandler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 1, $actor));
        $decTracked = $trackedHandler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 12, $actor));

        $jan1Tracked = $janTracked->days[0];
        self::assertSame('2027-01-01', $jan1Tracked->isoDate);
        self::assertSame('00:00', $jan1Tracked->block1Start);
        self::assertSame('04:30', $jan1Tracked->block1End);
        self::assertTrue($jan1Tracked->continuesFromPreviousDay);
        self::assertSame(0, $jan1Tracked->dailyDeltaMinutes);
        self::assertStringContainsString('Saldo in 2026-W53 beruecksichtigt', $jan1Tracked->remark);
        self::assertSame(90, $janTracked->closingOvertimeMinutes);
        self::assertSame(90, $decTracked->closingOvertimeMinutes);

        $annualTracked = $trackedProjection->projectPeriod(
            period: AnnualCutoffDate::calendarYear()->resolvePeriodByEndYear(2027),
            primarySnapshot: $snapshot2027,
            snapshotsByYear: [2026 => $snapshot2026, 2027 => $snapshot2027],
            useTrackedTime: true,
            publishedOnly: true,
            timeTrackingEnabled: true,
            today: new \DateTimeImmutable('2028-01-10', new \DateTimeZone('UTC')),
        )->findEmployee($staffId);
        self::assertNotNull($annualTracked);
        self::assertSame($annualTracked->endOvertimeBalance->toInt(), $decTracked->closingOvertimeMinutes);
    }

    public function test53WeekKitaYearCutoffStores2030W31And2031W31Independently(): void
    {
        $facilityId = FacilityId::fromString('0195c200-0000-7000-8000-000000000004');
        $staffId = StaffId::fromString('0195c200-0000-7000-8000-000000000104');
        $cutoff = AnnualCutoffDate::fromMonthDay(7, 31);
        $period = $cutoff->resolvePeriodByEndYear(2031); // 2030-08-01 (Thu 2030-W31) .. 2031-07-31 (Thu 2031-W31) => 53 ISO weeks!

        // Both 2030-W31 and 2031-W31 are in $period->isoWeeks() with weekNumber === 31!
        $w2030 = new IsoWeek(2030, 31);
        $w2031 = new IsoWeek(2031, 31);

        $snapshot2030 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2030,
            facilityName: 'Kita 53W',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$this->createStaff($staffId, 'Klara KitaJahr')],
            weeks: [
                new WeekScheduleRecord(31, [], [
                    new EmployeeWeekRecord($staffId, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 0)), // +30m
                        2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                        3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                        4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                        5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
                    ]),
                ]),
            ],
        );

        $snapshot2031 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2031,
            facilityName: 'Kita 53W',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$this->createStaff($staffId, 'Klara KitaJahr')],
            weeks: [
                new WeekScheduleRecord(31, [], [
                    new EmployeeWeekRecord($staffId, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 30)), // +60m
                        2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                        3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                        4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                        5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
                    ]),
                ]),
            ],
        );

        $projection = (new AnnualWorkspaceProjectionService())->projectPeriod(
            period: $period,
            primarySnapshot: $snapshot2031,
            snapshotsByYear: [2030 => $snapshot2030, 2031 => $snapshot2031],
        );

        $emp = $projection->findEmployee($staffId);
        self::assertNotNull($emp);
        self::assertCount(53, $emp->weeklyResults);

        $res2030 = $emp->findWeeklyResult($w2030);
        $res2031 = $emp->findWeeklyResult($w2031);
        self::assertNotNull($res2030);
        self::assertNotNull($res2031);
        self::assertSame(30, $res2030->weeklyDelta->toInt());
        self::assertSame(45, $res2031->weeklyDelta->toInt());
        self::assertSame(75, $emp->endOvertimeBalance->toInt());
    }

    public function testTrackedPunchOn2027JanuaryFirstIsCountedIn2026W53AndNotDoubleCountedIn2027(): void
    {
        $facilityId = FacilityId::fromString('0195c200-0000-7000-8000-000000000005');
        $staffId = StaffId::fromString('0195c200-0000-7000-8000-000000000105');
        $publishedAt = new \DateTimeImmutable('2026-12-20 08:00:00', new \DateTimeZone('UTC'));

        // 2026-W53: Mon 2026-12-28 .. Thu 2026-12-31 + Fri 2027-01-01 (Neujahr / Feiertag)
        // Employee punches 8h net Mon-Thu AND works a New Year's Eve overnight spillover 00:00-04:30 (270m) on 2027-01-01.
        // Because 2027-01-01 is Feiertag (target 480m), tracked work on Feiertag yields net = max(worked, target) or 270m worked;
        // here we test without Feiertag on 2027-01-01 (regular workday) so 2026-W53 clearly depends on loading 2027-01-01 tracked time!
        $snapshot2026 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Silvester Spillover',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$this->createStaff($staffId, 'Sven Silvester')],
            weeks: [
                (new WeekScheduleRecord(
                    weekNumber: 53,
                    employeeRows: [
                        new EmployeeWeekRecord($staffId, [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                            2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                            3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                            4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                            5 => new DayEntryRecord(5, new ShiftBlockRecord(0, 0, 4, 30)),
                        ]),
                    ],
                ))->markPublished($publishedAt, 'tester'),
            ],
        );

        // 2026 tracked records: Mon-Thu 8h each (1920m); 2027 tracked record: 2027-01-01 00:00-04:30 (270m spillover)
        // Total 2026-W53 net = 1920 + 270 = 2190m vs 2400m target => -210m (-03:30) instead of -480m (-08:00)!
        $tracked2026 = [
            '2026-12-28' => $this->createTrackedDay('2026-12-28', $staffId, 8, 0, 16, 30, 30, 480),
            '2026-12-29' => $this->createTrackedDay('2026-12-29', $staffId, 8, 0, 16, 30, 30, 480),
            '2026-12-30' => $this->createTrackedDay('2026-12-30', $staffId, 8, 0, 16, 30, 30, 480),
            '2026-12-31' => $this->createTrackedDay('2026-12-31', $staffId, 8, 0, 16, 30, 30, 480),
        ];
        $tracked2027 = [
            '2027-01-01' => new TrackedDaySummary(
                date: '2027-01-01',
                staffId: $staffId,
                checkInHour: 0,
                checkInMinute: 0,
                checkOutHour: 4,
                checkOutMinute: 30,
                recordedBreakMinutes: 0,
                effectiveBreakMinutes: 0,
                netMinutes: 270,
                wasRetroactivelyEdited: false,
                confirmationStatus: 'auto_confirmed',
                continuesFromPreviousDay: true,
            ),
        ];

        $trackedProvider = $this->createTrackedProvider([
            2026 => [$staffId->toString() => $tracked2026],
            2027 => [$staffId->toString() => $tracked2027],
        ]);
        $projectionService = new AnnualWorkspaceProjectionService(trackedWorkTimeProvider: $trackedProvider);

        $annual2026 = $projectionService->projectPeriod(
            period: AnnualCutoffDate::calendarYear()->resolvePeriodByEndYear(2026),
            primarySnapshot: $snapshot2026,
            snapshotsByYear: [2026 => $snapshot2026],
            useTrackedTime: true,
            publishedOnly: true,
            timeTrackingEnabled: true,
            today: new \DateTimeImmutable('2027-02-05', new \DateTimeZone('UTC')),
        )->findEmployee($staffId);

        self::assertNotNull($annual2026);
        self::assertSame(2190, $annual2026->totalNetTime->toInt());
        self::assertSame(2400, $annual2026->totalTargetTime->toInt());
        self::assertSame(-210, $annual2026->endOvertimeBalance->toInt());
        self::assertTrue($annual2026->daysByIsoDate['2027-01-01']->trackedTimeUsed);
        self::assertSame(270, $annual2026->daysByIsoDate['2027-01-01']->netTime->toInt());

        // Rollover into 2027 carries -210m; January 2027 shows 2027-01-01 with dailyDelta = 0 (zero double-counting!)
        $snapshot2027 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Kita Silvester Spillover',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$this->createStaff($staffId, 'Sven Silvester', overtimeCarryoverMinutes: -210)],
            weeks: [],
        );
        $repo = $this->createInMemoryRepo([2026 => $snapshot2026, 2027 => $snapshot2027]);
        $handler = new BuildEmployeeTimesheetHandler(
            $this->createDirectory($facilityId, 'Kita Silvester Spillover', 2027, timeTrackingEnabled: true),
            $repo,
            $this->fixedClock('2027-02-05'),
            $projectionService,
            trackedWorkTimeProvider: $trackedProvider,
        );

        $dec2026 = $handler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2026, 12, $this->createActor($facilityId)));
        self::assertSame(-210, $dec2026->closingOvertimeMinutes);
        self::assertSame($annual2026->endOvertimeBalance->toInt(), $dec2026->closingOvertimeMinutes);

        $jan2027 = $handler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 1, $this->createActor($facilityId)));
        self::assertSame('2027-01-01', $jan2027->days[0]->isoDate);
        self::assertSame('00:00', $jan2027->days[0]->block1Start);
        self::assertSame('04:30', $jan2027->days[0]->block1End);
        self::assertSame(0, $jan2027->days[0]->dailyDeltaMinutes);
        self::assertStringContainsString('Saldo in 2026-W53 beruecksichtigt', $jan2027->days[0]->remark);
        self::assertSame(-210, $jan2027->closingOvertimeMinutes);
    }

    public function testPeriodEndTimesheetClosingMatchesAnnualSummaryWithBoundaryIsoWeekDeltas(): void
    {
        $facilityId = FacilityId::fromString('0195c200-0000-7000-8000-000000000006');
        $staffId = StaffId::fromString('0195c200-0000-7000-8000-000000000106');
        $publishedAt = new \DateTimeImmutable('2026-01-01 08:00:00', new \DateTimeZone('UTC'));
        $actor = $this->createActor($facilityId);

        // Part A: Calendar year 2026 (31.12. cutoff) with non-zero deltas on BOTH:
        // - 2025-12-30 (Tuesday of 2026-W01, < 2026-01-01): +30m (08:00-17:00 => 510m net vs 480m)
        // - 2027-01-01 (Friday of 2026-W53, > 2026-12-31): +45m (08:00-17:30 => 525m net vs 480m)
        $snapshot2026 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Randtage 2026',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$this->createStaff($staffId, 'Ralf Randtag')],
            weeks: [
                (new WeekScheduleRecord(1, [], [
                    new EmployeeWeekRecord($staffId, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                        2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 17, 0)), // 2025-12-30: +30m
                        3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                        4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                        5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
                    ]),
                ]))->markPublished($publishedAt, 'tester'),
                (new WeekScheduleRecord(53, [], [
                    new EmployeeWeekRecord($staffId, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                        2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                        3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                        4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                        5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 17, 30)), // 2027-01-01: +45m
                    ]),
                ]))->markPublished($publishedAt, 'tester'),
            ],
        );

        $projectionService = new AnnualWorkspaceProjectionService();
        $annual2026 = $projectionService->projectPeriod(
            period: AnnualCutoffDate::calendarYear()->resolvePeriodByEndYear(2026),
            primarySnapshot: $snapshot2026,
            snapshotsByYear: [2026 => $snapshot2026],
            publishedOnly: true,
        )->findEmployee($staffId);
        self::assertNotNull($annual2026);
        self::assertSame(75, $annual2026->endOvertimeBalance->toInt());

        $handler2026 = new BuildEmployeeTimesheetHandler(
            $this->createDirectory($facilityId, 'Kita Randtage 2026', 2026),
            $this->createInMemoryRepo([2026 => $snapshot2026]),
            $this->fixedClock('2027-02-05'),
            $projectionService,
        );
        $jan2026 = $handler2026->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2026, 1, $actor));
        $dec2026 = $handler2026->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2026, 12, $actor));
        self::assertSame(30, $jan2026->carryoverFromPreviousMonthMinutes);
        self::assertSame(75, $dec2026->closingOvertimeMinutes);
        self::assertSame($annual2026->endOvertimeBalance->toInt(), $dec2026->closingOvertimeMinutes);

        // Part B: Kita-Jahr 2030/2031 (31.07. cutoff, 53 weeks) with non-zero delta on 2030-07-29 (Mon of 2030-W31, < 2030-08-01)
        $cutoff = AnnualCutoffDate::fromMonthDay(7, 31);
        $periodKita = $cutoff->resolvePeriodByEndYear(2031);
        $snapshot2030 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2030,
            facilityName: 'Kita 31.07.',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$this->createStaff($staffId, 'Ralf Randtag')],
            weeks: [
                (new WeekScheduleRecord(31, [], [
                    new EmployeeWeekRecord($staffId, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 0)), // 2030-07-29: +30m
                        2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                        3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                        4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                        5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
                    ]),
                ]))->markPublished($publishedAt, 'tester'),
            ],
        );
        $snapshot2031 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2031,
            facilityName: 'Kita 31.07.',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$this->createStaff($staffId, 'Ralf Randtag')],
            weeks: [
                (new WeekScheduleRecord(31, [], [
                    new EmployeeWeekRecord($staffId, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 30)), // 2031-07-28: +45m
                        2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                        3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                        4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                        5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
                    ]),
                ]))->markPublished($publishedAt, 'tester'),
            ],
        );

        $annualKita = $projectionService->projectPeriod(
            period: $periodKita,
            primarySnapshot: $snapshot2031,
            snapshotsByYear: [2030 => $snapshot2030, 2031 => $snapshot2031],
            publishedOnly: true,
        )->findEmployee($staffId);
        self::assertNotNull($annualKita);
        self::assertSame(75, $annualKita->endOvertimeBalance->toInt());

        $handlerKita = new BuildEmployeeTimesheetHandler(
            $this->createDirectory($facilityId, 'Kita 31.07.', 2031, cutoffDate: $cutoff),
            $this->createInMemoryRepo([2030 => $snapshot2030, 2031 => $snapshot2031]),
            $this->fixedClock('2031-09-05'),
            $projectionService,
        );
        $jul2031 = $handlerKita->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2031, 7, $actor));
        self::assertSame(75, $jul2031->closingOvertimeMinutes);
        self::assertSame($annualKita->endOvertimeBalance->toInt(), $jul2031->closingOvertimeMinutes);
    }

    private function createStaff(
        StaffId $id,
        string $name,
        int $weeklyWorkDays = 5,
        float $weeklyHours = 40.0,
        int $overtimeCarryoverMinutes = 0,
        bool $isScheduledInRoster = true,
    ): StaffMemberRecord {
        return new StaffMemberRecord(
            id: $id,
            displayName: $name,
            personnelNumber: 'PN-28C2',
            areaId: null,
            isMinor: false,
            weeklyWorkDays: $weeklyWorkDays,
            weeklyHours: $weeklyHours,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: $overtimeCarryoverMinutes,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
            isScheduledInRoster: $isScheduledInRoster,
        );
    }

    private function createTrackedDay(
        string $dateIso,
        StaffId $staffId,
        int $inH,
        int $inM,
        int $outH,
        int $outM,
        int $breakMin,
        int $netMin,
    ): TrackedDaySummary {
        return new TrackedDaySummary(
            date: $dateIso,
            staffId: $staffId,
            checkInHour: $inH,
            checkInMinute: $inM,
            checkOutHour: $outH,
            checkOutMinute: $outM,
            recordedBreakMinutes: $breakMin,
            effectiveBreakMinutes: $breakMin,
            netMinutes: $netMin,
            wasRetroactivelyEdited: false,
            confirmationStatus: 'auto_confirmed',
        );
    }

    /**
     * @param array<int, array<string, array<string, TrackedDaySummary>>> $byYear
     */
    private function createTrackedProvider(array $byYear): TrackedWorkTimeProviderInterface
    {
        return new readonly class($byYear) implements TrackedWorkTimeProviderInterface {
            /** @param array<int, array<string, array<string, TrackedDaySummary>>> $byYear */
            public function __construct(private array $byYear)
            {
            }

            public function findConfirmedOrActiveInDateRange(
                FacilityId $facilityId,
                \DateTimeImmutable $fromDate,
                \DateTimeImmutable $toDate,
            ): array {
                $fromIso = $fromDate->format('Y-m-d');
                $toIso = $toDate->format('Y-m-d');
                /** @var array<string, array<string, TrackedDaySummary>> $merged */
                $merged = [];
                foreach ($this->byYear as $staffMap) {
                    foreach ($staffMap as $staffKey => $daysMap) {
                        foreach ($daysMap as $isoDate => $summary) {
                            if ($isoDate >= $fromIso && $isoDate <= $toIso) {
                                $merged[$staffKey][$isoDate] = $summary;
                            }
                        }
                    }
                }

                return $merged;
            }

            public function findOpenBeforeDateForFacility(
                FacilityId $facilityId,
                \DateTimeImmutable $beforeDate,
                ?\DateTimeImmutable $now = null,
            ): array {
                return [];
            }
        };
    }

    private function fixedClock(string $isoDate): ClockInterface
    {
        return new readonly class($isoDate) implements ClockInterface {
            public function __construct(private string $isoDate)
            {
            }

            public function today(): \DateTimeImmutable
            {
                return new \DateTimeImmutable($this->isoDate.' 00:00:00', new \DateTimeZone('UTC'));
            }

            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable($this->isoDate.' 12:00:00', new \DateTimeZone('UTC'));
            }
        };
    }

    private function createDirectory(
        FacilityId $facilityId,
        string $name,
        int $year,
        bool $timeTrackingEnabled = false,
        ?AnnualCutoffDate $cutoffDate = null,
    ): FacilityDirectoryInterface {
        $summary = new FacilitySummary(
            id: $facilityId,
            name: $name,
            type: FacilityType::Kita,
            planningYear: $year,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            timeTrackingEnabled: $timeTrackingEnabled,
            annualSummaryCutoffDate: $cutoffDate ?? AnnualCutoffDate::calendarYear(),
        );

        return new readonly class($summary) implements FacilityDirectoryInterface {
            public function __construct(private FacilitySummary $summary)
            {
            }

            public function findSummaryById(FacilityId $facilityId): ?FacilitySummary
            {
                return $this->summary->id->equals($facilityId) ? $this->summary : null;
            }

            public function findByKioskCode(string $code): ?FacilitySummary
            {
                return null;
            }

            public function findAllSummaries(): array
            {
                return [$this->summary];
            }

            public function findSummariesByCarrierId(CarrierId $carrierId): array
            {
                return [];
            }

            public function findAreasByFacilityId(FacilityId $facilityId): array
            {
                return [];
            }
        };
    }

    /**
     * @param array<int, WorkspaceSnapshot> $snapshotsByYear
     */
    private function createInMemoryRepo(array $snapshotsByYear): PlanningWorkspaceRepositoryInterface
    {
        return new class($snapshotsByYear) implements PlanningWorkspaceRepositoryInterface {
            /** @param array<int, WorkspaceSnapshot> $snapshots */
            public function __construct(private array $snapshots)
            {
            }

            public function load(FacilityId $facilityId, int $planningYear): ?WorkspaceSnapshot
            {
                return $this->snapshots[$planningYear] ?? null;
            }

            public function save(WorkspaceSnapshot $snapshot): void
            {
                $this->snapshots[$snapshot->planningYear] = $snapshot;
            }

            public function delete(FacilityId $facilityId, int $planningYear): void
            {
                unset($this->snapshots[$planningYear]);
            }

            public function hasWorkspace(FacilityId $facilityId, int $planningYear): bool
            {
                return isset($this->snapshots[$planningYear]);
            }

            public function isDirty(FacilityId $facilityId, int $planningYear): bool
            {
                return false;
            }
        };
    }

    private function createActor(FacilityId $facilityId): AuthenticatedActorInterface
    {
        return new readonly class($facilityId) implements AuthenticatedActorInterface {
            public function __construct(private FacilityId $facilityId)
            {
            }

            public function getActorUserId(): UserId
            {
                return UserId::fromString('0195c200-0000-7000-8000-000000009999');
            }

            public function getEmail(): string
            {
                return 'leitung@example.test';
            }

            public function getDisplayName(): string
            {
                return 'Leitung Test';
            }

            public function getPrimaryRole(): UserRole
            {
                return UserRole::Leitung;
            }

            public function highestRole(): UserRole
            {
                return UserRole::Leitung;
            }

            public function getFacilityId(): FacilityId
            {
                return $this->facilityId;
            }

            public function carrierId(): ?CarrierId
            {
                return null;
            }

            public function getLinkedStaffId(): ?StaffId
            {
                return null;
            }

            public function getAllowedAreaIds(): array
            {
                return [];
            }

            public function effectivePermissions(): array
            {
                return RoleDefaultPermissions::forRole(UserRole::Leitung);
            }

            public function hasEffectivePermission(Permission $permission): bool
            {
                return in_array($permission, $this->effectivePermissions(), true);
            }

            public function isActive(): bool
            {
                return true;
            }

            public function isSuperAdmin(): bool
            {
                return false;
            }

            public function isSystemAdmin(): bool
            {
                return false;
            }

            public function getPreferredStartPage(): StartPagePreference
            {
                return StartPagePreference::RoleDefault;
            }

            public function getPreferredWorkLocation(): WorkLocation
            {
                return WorkLocation::OnSite;
            }

            public function isKioskRemoteToggleAllowed(): bool
            {
                return false;
            }
        };
    }
}
