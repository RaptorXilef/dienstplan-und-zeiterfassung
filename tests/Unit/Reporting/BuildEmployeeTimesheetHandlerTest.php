<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reporting;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RoleDefaultPermissions;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\OvertimeCreditRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetHandler;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetQuery;
use App\Reporting\Application\EmployeeTimesheet\UpdateTimesheetRemarksCommand;
use App\Reporting\Application\EmployeeTimesheet\UpdateTimesheetRemarksHandler;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use PHPUnit\Framework\TestCase;

final class BuildEmployeeTimesheetHandlerTest extends TestCase
{
    public function testDynamicMonthStatusBoundaryBetweenActiveAndCompletedMonth(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000001');
        $staffId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000100');

        // 2027-01-04 (Mon, KW 1): 08:00-17:00 (30m break => 8:30 net, +30m), Tue-Fri 08:00-16:30 (8:00 net, 0m)
        // 2027-01-25 (Mon, KW 4): 08:00-17:00 (+30m), Tue-Fri 08:00-16:30 (0m)
        $publishedAt = new \DateTimeImmutable('2027-01-01 08:00:00', new \DateTimeZone('UTC'));
        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Kita Test',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                $this->createStaff($staffId, 'Alex Test', overtimeCarryoverMinutes: 60),
            ],
            weeks: [
                (new WeekScheduleRecord(
                    weekNumber: 1,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 0)),
                                2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                                3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                                4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                                5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
                            ],
                        ),
                    ],
                ))->markPublished($publishedAt, 'test-publisher'),
                (new WeekScheduleRecord(
                    weekNumber: 4,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 0)),
                                2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                                3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                                4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                                5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
                            ],
                        ),
                    ],
                ))->markPublished($publishedAt, 'test-publisher'),
            ],
        );

        $directory = $this->createDirectory($facilityId, 'Kita Test', 2027);
        $repo = $this->createInMemoryRepo([2027 => $snapshot]);
        $actor = $this->createActor(UserRole::Leitung, $facilityId);

        // Case 1: Mid-month 2027-01-15 -> active month, future days (2027-01-25) hidden
        $midMonthHandler = new BuildEmployeeTimesheetHandler($directory, $repo, $this->fixedClock('2027-01-15'));
        $midView = $midMonthHandler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 1, $actor));

        self::assertFalse($midView->isCompletedMonth);
        self::assertSame('Dienstplan', $midView->documentTitle);
        self::assertFalse($midView->showSignatures);
        self::assertNull($midView->closingOvertimeMinutes);
        self::assertNull($midView->verificationStatement);

        // Day 4 (past, 2027-01-04): delta +30m, running +90m
        $jan4 = $midView->days[3];
        self::assertSame('2027-01-04', $jan4->isoDate);
        self::assertSame(30, $jan4->dailyDeltaMinutes);
        self::assertSame(90, $jan4->runningOvertimeMinutes);

        // Day 25 (future, 2027-01-25): delta and running hidden
        $jan25 = $midView->days[24];
        self::assertSame('2027-01-25', $jan25->isoDate);
        self::assertTrue($jan25->isFuture);
        self::assertNull($jan25->dailyDeltaMinutes);
        self::assertNull($jan25->runningOvertimeMinutes);

        // Case 2: Exact boundary 2027-01-31 -> still active ("Dienstplan", no signatures)
        $endOfMonthHandler = new BuildEmployeeTimesheetHandler($directory, $repo, $this->fixedClock('2027-01-31'));
        $jan31View = $endOfMonthHandler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 1, $actor));

        self::assertFalse($jan31View->isCompletedMonth);
        self::assertSame('Dienstplan', $jan31View->documentTitle);
        self::assertFalse($jan31View->showSignatures);
        self::assertNull($jan31View->closingOvertimeMinutes);

        // Case 3: Exact boundary 2027-02-01 -> completed ("Arbeitszeiterfassung", signatures + carryover visible)
        $completedHandler = new BuildEmployeeTimesheetHandler($directory, $repo, $this->fixedClock('2027-02-01'));
        $completedView = $completedHandler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 1, $actor));

        self::assertTrue($completedView->isCompletedMonth);
        self::assertSame('Arbeitszeiterfassung', $completedView->documentTitle);
        self::assertTrue($completedView->showSignatures);
        self::assertSame(BuildEmployeeTimesheetHandler::VERIFICATION_STATEMENT, $completedView->verificationStatement);
        self::assertSame(120, $completedView->closingOvertimeMinutes);
        self::assertSame('+02:00', $completedView->closingOvertimeFormatted);
        self::assertSame(2.0, $completedView->closingOvertimeDecimal);
    }

    public function testMonthToMonthCarryoverAndZeroTargetOnSchuleAndFrei(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000002');
        $staffId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000200');

        // Year 2027:
        // KW 1 (2027-01-04..08): Mon 08:00-17:00 (+30m vs 8h? Wait: Fri is Schule -> effectiveWorkdays=4 -> dailyTarget = 40/4 = 10h!)
        // Wait: let's test both normal week (KW 1) and Schule week (KW 5: 2027-02-01..05)!
        // KW 1 (Jan 4-8): Mon 08:00-17:00 (510 net vs 480 target => +30m), Tue-Fri 08:00-16:30 (480 net vs 480 target => 0m). Total Jan delta = +30m.
        // KW 5 (Feb 1-5): Mon Schule (target=0, net=0), Tue Frei (target=0, net=0) -> effectiveWorkdays = 5-2 = 3 -> dailyTarget = 40/3 = 800 min (13:20).
        // Let's use weeklyHours = 30.0, weeklyWorkDays = 5 (6h/day = 360 min).
        // KW 1 (Jan 4-8): Mon 08:00-14:30 (390m -> 30m break? 6h30m -> 30m break -> 360 net) vs Mon 08:00-15:00 (420m -> 30m break -> 390 net => +30m).
        // KW 5 (Feb 1-5): Mon Schule (SOLL=0), Tue..Fri 08:00-15:30 (7h30m -> 30m break -> 420 net, SOLL = 30/4 = 7.5h = 450m => -30m each * 4 = -120m).
        $publishedAt = new \DateTimeImmutable('2027-01-01 08:00:00', new \DateTimeZone('UTC'));
        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Hort Rechenkern',
            facilityType: FacilityType::Hort,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                $this->createStaff($staffId, 'Sam Muster', weeklyWorkDays: 5, weeklyHours: 30.0, overtimeCarryoverMinutes: 60),
            ],
            weeks: [
                (new WeekScheduleRecord(
                    weekNumber: 1,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 15, 0)), // 7h gross, 30m break = 6h30m (390m) vs 360m => +30m
                                2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 14, 0)), // 6h gross, 0m break = 360m vs 360m => 0
                                3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 14, 0)),
                                4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 14, 0)),
                                5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 14, 0)),
                            ],
                        ),
                    ],
                ))->markPublished($publishedAt, 'test-publisher'),
                (new WeekScheduleRecord(
                    weekNumber: 5,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(1, dayNote: 'Schule'), // SOLL = 0, IST = 0
                                2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 15, 30)), // 7h30m - 30m = 420m vs 450m => -30m
                                3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 15, 30)), // -30m
                                4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 15, 30)), // -30m
                                5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 15, 30)), // -30m
                            ],
                        ),
                    ],
                ))->markPublished($publishedAt, 'test-publisher'),
            ],
        );

        $handler = new BuildEmployeeTimesheetHandler(
            $this->createDirectory($facilityId, 'Hort Rechenkern', 2027),
            $this->createInMemoryRepo([2027 => $snapshot]),
            $this->fixedClock('2027-04-01'),
        );
        $actor = $this->createActor(UserRole::Leitung, $facilityId);

        $jan = $handler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 1, $actor));
        self::assertSame(60, $jan->carryoverFromPreviousMonthMinutes);
        self::assertSame(90, $jan->closingOvertimeMinutes);

        $feb = $handler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 2, $actor));
        self::assertSame(90, $feb->carryoverFromPreviousMonthMinutes);
        // Feb 1 (Mon) is Schule => SOLL = 0, IST = 0, delta = 0
        $feb1 = $feb->days[0];
        self::assertSame('2027-02-01', $feb1->isoDate);
        self::assertSame(0, $feb1->targetMinutes);
        self::assertSame(0, $feb1->netMinutes);
        self::assertSame(0, $feb1->dailyDeltaMinutes);
        // Feb closing = 90 - 120 = -30 min
        self::assertSame(-30, $feb->closingOvertimeMinutes);

        $mar = $handler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 3, $actor));
        self::assertSame(-30, $mar->carryoverFromPreviousMonthMinutes);
        self::assertSame('-00:30', $mar->carryoverFromPreviousMonthFormatted);
    }

    public function testAbsenceCodeExpansionAndTimesheetRemarkOverrides(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000003');
        $staffId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000300');

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Kita Bemerkung',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                $this->createStaff($staffId, 'Mika Beispiel'),
            ],
            weeks: [
                (new WeekScheduleRecord(
                    weekNumber: 1,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(1, dayNote: 'BU'),
                                2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 14, 0), dayNote: 'MPA'),
                                3 => new DayEntryRecord(3, dayNote: 'RT 0,5'),
                                4 => new DayEntryRecord(4, dayNote: 'BU', timesheetRemarkOverride: 'x'),
                                5 => new DayEntryRecord(5, dayNote: 'MPA', timesheetRemarkOverride: 'Elternabend Vorbereitung'),
                            ],
                        ),
                    ],
                ))->markPublished(new \DateTimeImmutable('2027-01-01 08:00:00', new \DateTimeZone('UTC')), 'test-publisher'),
            ],
        );

        $directory = $this->createDirectory($facilityId, 'Kita Bemerkung', 2027);
        $repo = $this->createInMemoryRepo([2027 => $snapshot]);
        $actor = $this->createActor(UserRole::Leitung, $facilityId);

        $handler = new BuildEmployeeTimesheetHandler($directory, $repo, $this->fixedClock('2027-02-01'));
        $view = $handler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 1, $actor));

        // 2027-01-04..08 are indices 3..7
        self::assertSame('Bildungsurlaub', $view->days[3]->remark);
        self::assertSame('Mittelbare paed. Arbeit', $view->days[4]->remark);
        self::assertSame('Regenerationstag 0,5', $view->days[5]->remark);
        self::assertSame('', $view->days[6]->remark);
        self::assertSame('Elternabend Vorbereitung', $view->days[7]->remark);

        // Update override via UpdateTimesheetRemarksHandler
        $updateHandler = new UpdateTimesheetRemarksHandler($directory, $repo);
        $updateHandler->handle(new UpdateTimesheetRemarksCommand(
            facilityId: $facilityId,
            staffId: $staffId,
            year: 2027,
            month: 1,
            remarksByIsoDate: [
                '2027-01-04' => 'X',
                '2027-01-07' => '',
            ],
            actor: $actor,
        ));

        $updatedView = $handler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 1, $actor));
        self::assertSame('', $updatedView->days[3]->remark); // suppressed via uppercase X
        self::assertSame('Bildungsurlaub', $updatedView->days[6]->remark); // cleared override reverts to expanded BU
    }

    public function testPlanerAndOtherEmployeeAreDeniedTimesheetAccess(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000004');
        $staffA = StaffId::fromString('0195b6a0-0000-7000-8000-000000000400');
        $staffB = StaffId::fromString('0195b6a0-0000-7000-8000-000000000401');

        $handler = new BuildEmployeeTimesheetHandler(
            $this->createDirectory($facilityId, 'Kita Guard', 2027),
            $this->createInMemoryRepo([]),
            $this->fixedClock('2027-02-01'),
        );

        try {
            $handler->handle(new BuildEmployeeTimesheetQuery(
                $facilityId,
                $staffA,
                2027,
                1,
                $this->createActor(UserRole::Planer, $facilityId),
            ));
            self::fail('Expected Planer to be denied timesheet access.');
        } catch (ReportingAccessDeniedException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(ReportingAccessDeniedException::class);
        $handler->handle(new BuildEmployeeTimesheetQuery(
            $facilityId,
            $staffB,
            2027,
            1,
            $this->createActor(UserRole::Mitarbeiter, $facilityId, $staffA),
        ));
    }

    public function testDailyPostingOfCorrectionsAndDatedCreditsMatchesMonthEndZeitkonto(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000005');
        $staffId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000500');
        $tz = new \DateTimeZone('Europe/Berlin');

        // December 2026:
        // KW 51 (Dec 14-20): Tue Dec 15: 08:00-16:30 (480m net) + manual correction +15m = +15m delta
        //   AND dated overtime credit +120m ("Elternabend") on 2026-12-15 -> running Zeitkonto on Dec 15 = +135m (+02:15)
        //   AND dated overtime credit +60m ("Kita-Fest Samstag") on Sat 2026-12-19 -> weekend row visible & running = +195m (+03:15)
        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Zeitkonto',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                $this->createStaff($staffId, 'Eva Exakt', overtimeCarryoverMinutes: 0),
            ],
            weeks: [
                (new WeekScheduleRecord(
                    weekNumber: 51,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                                2 => new DayEntryRecord(
                                    dayOfWeek: 2,
                                    block1: new ShiftBlockRecord(8, 0, 16, 30),
                                    manualOvertimeCorrectionMinutes: 15,
                                ),
                                3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                                4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                                5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
                            ],
                        ),
                    ],
                ))->markPublished(new \DateTimeImmutable('2026-12-01 08:00:00', new \DateTimeZone('UTC')), 'test-publisher'),
            ],
            overtimeCredits: [
                new OvertimeCreditRecord(
                    id: '0195b6a0-0000-7000-8000-000000000501',
                    facilityId: $facilityId->toString(),
                    staffId: $staffId->toString(),
                    creditDate: '2026-12-15',
                    minutes: 120,
                    reasonPreset: 'Veranstaltung / Elternabend',
                    reason: 'Elternabend',
                    grantedByUserId: '0195b6a0-0000-7000-8000-000000009999',
                    grantedByName: 'Leitung Test',
                    grantedAt: new \DateTimeImmutable('2026-12-15 20:00:00', $tz),
                ),
                new OvertimeCreditRecord(
                    id: '0195b6a0-0000-7000-8000-000000000502',
                    facilityId: $facilityId->toString(),
                    staffId: $staffId->toString(),
                    creditDate: '2026-12-19',
                    minutes: 60,
                    reasonPreset: 'Veranstaltung / Elternabend',
                    reason: 'Kita-Fest Samstag',
                    grantedByUserId: '0195b6a0-0000-7000-8000-000000009999',
                    grantedByName: 'Leitung Test',
                    grantedAt: new \DateTimeImmutable('2026-12-19 15:00:00', $tz),
                ),
            ],
        );

        $handler = new BuildEmployeeTimesheetHandler(
            $this->createDirectory($facilityId, 'Kita Zeitkonto', 2026),
            $this->createInMemoryRepo([2026 => $snapshot]),
            $this->fixedClock('2027-01-05'),
        );
        $actor = $this->createActor(UserRole::Leitung, $facilityId);

        $view = $handler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2026, 12, $actor));

        $dec15 = $view->days[14];
        self::assertSame('2026-12-15', $dec15->isoDate);
        self::assertSame('+00:15', $dec15->manualCorrectionFormatted);
        self::assertCount(1, $dec15->dayCredits);
        self::assertSame('+02:00', $dec15->dayCredits[0]['formatted']);
        self::assertSame('Elternabend', $dec15->dayCredits[0]['reason']);
        self::assertSame(135, $dec15->runningOvertimeMinutes);
        self::assertSame('+02:15', $dec15->runningOvertimeFormatted);

        // Weekend credit on Sat Dec 19 MUST render visibly and update Zeitkonto immediately!
        $dec19 = $view->days[18];
        self::assertSame('2026-12-19', $dec19->isoDate);
        self::assertTrue($dec19->hasEntry);
        self::assertCount(1, $dec19->dayCredits);
        self::assertSame('+01:00', $dec19->dayCredits[0]['formatted']);
        self::assertSame(195, $dec19->runningOvertimeMinutes);
        self::assertSame('+03:15', $dec19->runningOvertimeFormatted);

        // Dec 31 matches closingOvertimeMinutes to the exact minute (zero jump!)
        $dec31 = $view->days[30];
        self::assertSame('2026-12-31', $dec31->isoDate);
        self::assertSame($view->closingOvertimeMinutes, $dec31->runningOvertimeMinutes);
        self::assertSame(195, $view->closingOvertimeMinutes);
    }

    public function testDynamicThreeTierPrintDensitySelectsNormalCompactAndTight(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000006');
        $staffId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000600');
        $actor = $this->createActor(UserRole::Leitung, $facilityId);

        // 1. Normal month (no extra wrapped lines) -> 'normal'
        $normalSnapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Kita Dichte',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$this->createStaff($staffId, 'Normal User')],
            weeks: [],
        );
        $normalHandler = new BuildEmployeeTimesheetHandler(
            $this->createDirectory($facilityId, 'Kita Dichte', 2027),
            $this->createInMemoryRepo([2027 => $normalSnapshot]),
            $this->fixedClock('2027-02-05'),
        );
        $normalView = $normalHandler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 1, $actor));
        self::assertSame('normal', $normalView->printDensity);

        // 2. Compact month (10 days with 2 blocks -> 10 extra lines -> 'compact')
        $densityPublishedAt = new \DateTimeImmutable('2027-01-01 08:00:00', new \DateTimeZone('UTC'));
        $compactWeeks = [];
        for ($w = 1; $w <= 2; ++$w) {
            $days = [];
            for ($d = 1; $d <= 5; ++$d) {
                $days[$d] = new DayEntryRecord(
                    dayOfWeek: $d,
                    block1: new ShiftBlockRecord(7, 30, 12, 0),
                    block2: new ShiftBlockRecord(13, 0, 16, 30),
                );
            }
            $compactWeeks[] = (new WeekScheduleRecord(weekNumber: $w, employeeRows: [new EmployeeWeekRecord($staffId, $days)]))
                ->markPublished($densityPublishedAt, 'test-publisher');
        }
        $compactSnapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Kita Dichte',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$this->createStaff($staffId, 'Compact User')],
            weeks: $compactWeeks,
        );
        $compactHandler = new BuildEmployeeTimesheetHandler(
            $this->createDirectory($facilityId, 'Kita Dichte', 2027),
            $this->createInMemoryRepo([2027 => $compactSnapshot]),
            $this->fixedClock('2027-02-05'),
        );
        $compactView = $compactHandler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 1, $actor));
        self::assertSame('compact', $compactView->printDensity);

        // 3. Tight month (20 days with 4 blocks + employee note + long remark -> > 16 extra lines -> 'tight')
        $tightWeeks = [];
        for ($w = 1; $w <= 4; ++$w) {
            $days = [];
            for ($d = 1; $d <= 5; ++$d) {
                $days[$d] = new DayEntryRecord(
                    dayOfWeek: $d,
                    block1: new ShiftBlockRecord(7, 30, 9, 30),
                    block2: new ShiftBlockRecord(10, 0, 12, 0),
                    dayNote: 'MPA',
                    timesheetRemarkOverride: 'Ausfuehrliche Projektdokumentation und Elterngespraech am Nachmittag',
                    additionalBlocks: [
                        new ShiftBlockRecord(12, 30, 14, 30),
                        new ShiftBlockRecord(15, 0, 16, 30),
                    ],
                    employeeTimesheetNote: 'Eigener Hinweis zum Tag',
                );
            }
            $tightWeeks[] = (new WeekScheduleRecord(weekNumber: $w, employeeRows: [new EmployeeWeekRecord($staffId, $days)]))
                ->markPublished($densityPublishedAt, 'test-publisher');
        }
        $tightSnapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Kita Dichte',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$this->createStaff($staffId, 'Tight User')],
            weeks: $tightWeeks,
        );
        $tightHandler = new BuildEmployeeTimesheetHandler(
            $this->createDirectory($facilityId, 'Kita Dichte', 2027),
            $this->createInMemoryRepo([2027 => $tightSnapshot]),
            $this->fixedClock('2027-02-05'),
        );
        $tightView = $tightHandler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 1, $actor));
        self::assertSame('tight', $tightView->printDensity);
    }

    private function createStaff(
        StaffId $id,
        string $name,
        int $weeklyWorkDays = 5,
        float $weeklyHours = 40.0,
        int $overtimeCarryoverMinutes = 0,
    ): StaffMemberRecord {
        return new StaffMemberRecord(
            id: $id,
            displayName: $name,
            personnelNumber: 'PN-1',
            areaId: null,
            isMinor: false,
            weeklyWorkDays: $weeklyWorkDays,
            weeklyHours: $weeklyHours,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: $overtimeCarryoverMinutes,
            azvDays: 2.0,
            regenerationDays: 1.0,
            sortOrder: 0,
            isActive: true,
        );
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

    /**
     * @param list<FacilityAreaSummary> $areas
     */
    private function createDirectory(FacilityId $facilityId, string $name, int $year, array $areas = []): FacilityDirectoryInterface
    {
        $summary = new FacilitySummary($facilityId, $name, FacilityType::Kita, $year);

        return new readonly class($summary, $areas) implements FacilityDirectoryInterface {
            /** @param list<FacilityAreaSummary> $areas */
            public function __construct(
                private FacilitySummary $summary,
                private array $areas,
            ) {
            }

            public function findSummaryById(FacilityId $facilityId): ?FacilitySummary
            {
                return $this->summary->id->equals($facilityId) ? $this->summary : null;
            }

            public function findByKioskCode(string $code): ?FacilitySummary
            {
                return $this->summary->kioskCode === strtolower(trim($code)) ? $this->summary : null;
            }

            public function findAllSummaries(): array
            {
                return [$this->summary];
            }

            public function findSummariesByCarrierId(CarrierId $carrierId): array
            {
                return $this->summary->carrierId !== null && $this->summary->carrierId->equals($carrierId) ? [$this->summary] : [];
            }

            public function findAreasByFacilityId(FacilityId $facilityId): array
            {
                return $this->summary->id->equals($facilityId) ? $this->areas : [];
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

    /**
     * @param list<AreaId> $allowedAreaIds
     */
    private function createActor(
        UserRole $role,
        FacilityId $facilityId,
        ?StaffId $linkedStaffId = null,
        array $allowedAreaIds = [],
    ): AuthenticatedActorInterface {
        return new readonly class($role, $facilityId, $linkedStaffId, $allowedAreaIds) implements AuthenticatedActorInterface {
            /** @param list<AreaId> $allowedAreaIds */
            public function __construct(
                private UserRole $role,
                private FacilityId $facilityId,
                private ?StaffId $linkedStaffId,
                private array $allowedAreaIds,
            ) {
            }

            public function getActorUserId(): UserId
            {
                return UserId::fromString('0195b6a0-0000-7000-8000-000000009999');
            }

            public function getEmail(): string
            {
                return 'actor@example.test';
            }

            public function getDisplayName(): string
            {
                return 'Test Actor';
            }

            public function getPrimaryRole(): UserRole
            {
                return $this->role;
            }

            public function highestRole(): UserRole
            {
                return $this->role;
            }

            public function getFacilityId(): ?FacilityId
            {
                return $this->role->isGlobal() ? null : $this->facilityId;
            }

            public function carrierId(): ?CarrierId
            {
                return null;
            }

            public function getLinkedStaffId(): ?StaffId
            {
                return $this->linkedStaffId;
            }

            public function getAllowedAreaIds(): array
            {
                return $this->allowedAreaIds;
            }

            public function effectivePermissions(): array
            {
                return RoleDefaultPermissions::forRole($this->role);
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
                return $this->role === UserRole::SuperAdmin;
            }

            public function isSystemAdmin(): bool
            {
                return $this->role->isGlobal();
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
