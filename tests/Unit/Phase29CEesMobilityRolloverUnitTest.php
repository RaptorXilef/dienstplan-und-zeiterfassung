<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\AbsenceRequests\Domain\AbsenceScheduleApplier;
use App\AbsenceRequests\Domain\WorkdaySlot;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityPlanningYearUpdaterInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Reporting\TimesheetSignaturePresenceLookupInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RoleDefaultPermissions;
use App\Contracts\Security\UserRole;
use App\Contracts\TimeTracking\DashboardPunchStatus;
use App\Contracts\TimeTracking\OpenPastTimeRecordSummary;
use App\Contracts\TimeTracking\TrackedDaySummary;
use App\Contracts\TimeTracking\TrackedWorkTimeProviderInterface;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\InactivePeriodType;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningCellState;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentLookupInterface;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\AnnualSummary\BuildAnnualSummaryHandler;
use App\Reporting\Application\AnnualSummary\BuildAnnualSummaryQuery;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetHandler;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetQuery;
use App\Reporting\Application\EmployeeTimesheet\UpdateEmployeeTimesheetRemarksCommand;
use App\Reporting\Application\EmployeeTimesheet\UpdateEmployeeTimesheetRemarksHandler;
use App\Reporting\Application\EmployeeTimesheet\UpdateTimesheetRemarksCommand;
use App\Reporting\Application\EmployeeTimesheet\UpdateTimesheetRemarksHandler;
use App\Reporting\Application\Export\AnnualSummaryExportProvider;
use App\Reporting\Application\Projection\AnnualWorkspaceProjectionService;
use App\Reporting\Application\Projection\MultiYearReportingWorkspaceResolver;
use App\Reporting\Application\YearRollover\ExecuteYearRolloverCommand;
use App\Reporting\Application\YearRollover\ExecuteYearRolloverHandler;
use App\Reporting\Application\YearRollover\PreviewYearRolloverHandler;
use App\Reporting\Application\YearRollover\PreviewYearRolloverQuery;
use App\Reporting\Application\YearRollover\YearRolloverOptions;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\ScheduleCodeOrigin;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use App\StaffManagement\Application\DeleteStaffMember\DeleteStaffMemberCommand;
use App\StaffManagement\Application\DeleteStaffMember\DeleteStaffMemberHandler;
use App\StaffManagement\Application\DeleteStaffMember\StaffHasSignedTimesheetsException;
use App\StaffManagement\Application\ToggleStaffActive\ToggleStaffActiveCommand;
use App\StaffManagement\Application\ToggleStaffActive\ToggleStaffActiveHandler;
use App\StaffManagement\Application\UpdateStaffMember\UpdateStaffMemberCommand;
use App\StaffManagement\Application\UpdateStaffMember\UpdateStaffMemberHandler;
use PHPUnit\Framework\TestCase;

final class Phase29CEesMobilityRolloverUnitTest extends TestCase
{
    public function testS202DeactivationRecordsTemporalPeriodPreservesPastAndReactivatesCleanly(): void
    {
        $facilityId = FacilityId::fromString('019c0000-0000-7000-8000-000000000101');
        $staffId = StaffId::fromString('019c0000-0000-7000-8000-000000000102');

        $staff = $this->createStaff($staffId, 'Anna Historie', entryDate: '2026-01-01');
        $snapshot = $this->createSnapshot($facilityId, 2026, [$staff]);
        $repo = $this->createRepo([$facilityId->toString().':2026' => $snapshot]);
        $directory = $this->createDirectory([new FacilitySummary($facilityId, 'Kita Historie', FacilityType::Kita, 2026)]);

        // Deactivate on 2026-06-15
        $toggleJune = new ToggleStaffActiveHandler($directory, $repo, $this->createClock('2026-06-15 10:00:00'));
        $deactivated = $toggleJune->handle(new ToggleStaffActiveCommand($facilityId, $staffId));

        self::assertFalse($deactivated->isActive);
        self::assertCount(1, $deactivated->inactivePeriods);
        self::assertSame(InactivePeriodType::Deaktiviert, $deactivated->inactivePeriods[0]->type);
        self::assertSame('2026-06-15', $deactivated->inactivePeriods[0]->fromDate);
        self::assertSame('9999-12-31', $deactivated->inactivePeriods[0]->toDate);

        $resolver = new StaffEmploymentResolver();
        // Historical date before 2026-06-15 stays ACTIVE (EES history preserved!)
        self::assertTrue($resolver->isEmployedAndActiveOnDate($deactivated, new \DateTimeImmutable('2026-05-15')));
        self::assertNull($resolver->inactiveReasonOnDate($deactivated, new \DateTimeImmutable('2026-06-14')));
        // Date on/after 2026-06-15 is Inaktiv (even when masked)
        self::assertSame('Inaktiv', $resolver->inactiveReasonOnDate($deactivated, new \DateTimeImmutable('2026-06-15'), false));
        self::assertSame('Inaktiv', $resolver->inactiveReasonOnDate($deactivated, new \DateTimeImmutable('2026-06-15'), true));

        // UpdateStaffMemberHandler preserves system Deaktiviert period when saving form
        $updateHandler = new UpdateStaffMemberHandler($directory, $repo, $this->createClock('2026-06-20 10:00:00'));
        $afterEdit = $updateHandler->handle(new UpdateStaffMemberCommand(
            facilityId: $facilityId,
            staffId: $staffId,
            displayName: 'Anna Historie-Geaendert',
            personnelNumber: 'PN-1',
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 2.0,
            regenerationDays: 2.0,
            isActive: false,
            entryDate: '2026-01-01',
            inactivePeriods: [],
        ));
        self::assertTrue($afterEdit->hasDeactivationPeriod());
        self::assertSame('2026-06-15', $afterEdit->inactivePeriods[0]->fromDate);

        // Reactivate on 2026-08-01 -> closes gap cleanly at 2026-07-31
        $toggleAug = new ToggleStaffActiveHandler($directory, $repo, $this->createClock('2026-08-01 09:00:00'));
        $reactivated = $toggleAug->handle(new ToggleStaffActiveCommand($facilityId, $staffId));
        self::assertTrue($reactivated->isActive);
        self::assertCount(1, $reactivated->inactivePeriods);
        self::assertSame('2026-06-15', $reactivated->inactivePeriods[0]->fromDate);
        self::assertSame('2026-07-31', $reactivated->inactivePeriods[0]->toDate);
        self::assertSame('Inaktiv', $resolver->inactiveReasonOnDate($reactivated, new \DateTimeImmutable('2026-07-15')));
        self::assertTrue($resolver->isEmployedAndActiveOnDate($reactivated, new \DateTimeImmutable('2026-08-01')));

        // Same-day deactivate + reactivate leaves zero bogus gap
        $toggleSameDay = new ToggleStaffActiveHandler($directory, $repo, $this->createClock('2026-09-10 09:00:00'));
        $toggleSameDay->handle(new ToggleStaffActiveCommand($facilityId, $staffId));
        $sameDayBack = $toggleSameDay->handle(new ToggleStaffActiveCommand($facilityId, $staffId));
        self::assertTrue($sameDayBack->isActive);
        self::assertCount(1, $sameDayBack->inactivePeriods); // Only the historical Jun-Jul gap remains
        self::assertTrue($resolver->isEmployedAndActiveOnDate($sameDayBack, new \DateTimeImmutable('2026-09-10')));
    }

    public function testS213DeleteStaffMemberBlockedWhenSignedTimesheetsExist(): void
    {
        $facilityId = FacilityId::fromString('019c0000-0000-7000-8000-000000000201');
        $staffId = StaffId::fromString('019c0000-0000-7000-8000-000000000202');

        $staff = $this->createStaff($staffId, 'Berta Signiert');
        $repo = $this->createRepo([$facilityId->toString().':2026' => $this->createSnapshot($facilityId, 2026, [$staff])]);
        $directory = $this->createDirectory([new FacilitySummary($facilityId, 'Kita Signatur', FacilityType::Kita, 2026)]);

        $presenceLookup = new readonly class implements TimesheetSignaturePresenceLookupInterface {
            public function hasAnySignatureForStaff(FacilityId $facilityId, StaffId $staffId): bool
            {
                return true;
            }
        };

        $handler = new DeleteStaffMemberHandler($directory, $repo, $presenceLookup);

        $this->expectException(StaffHasSignedTimesheetsException::class);
        $this->expectExceptionMessage('Bitte deaktivieren Sie die Person stattdessen');
        $handler->handle(new DeleteStaffMemberCommand($facilityId, $staffId));
    }

    public function testS213KitaJahrAnchorsOnStartYearAndMergesEndYearOnlyNewHires(): void
    {
        $facilityId = FacilityId::fromString('019c0000-0000-7000-8000-000000000211');
        $existingId = StaffId::fromString('019c0000-0000-7000-8000-000000000212');
        $newHireId = StaffId::fromString('019c0000-0000-7000-8000-000000000213');

        $facility = new FacilitySummary(
            id: $facilityId,
            name: 'Kita Jahr',
            type: FacilityType::Kita,
            planningYear: 2025,
            annualSummaryCutoffDate: new AnnualCutoffDate(7, 31),
        );
        $period = $facility->annualSummaryCutoffDate->resolvePeriodByEndYear(2026); // 2025-08-01 .. 2026-07-31

        $snap2025 = $this->createSnapshot($facilityId, 2025, [
            $this->createStaff($existingId, 'Altbestand', overtimeCarryoverMinutes: 120),
        ]);
        $snap2026 = $this->createSnapshot($facilityId, 2026, [
            $this->createStaff($existingId, 'Altbestand', overtimeCarryoverMinutes: 999),
            $this->createStaff($newHireId, 'Neuzugang Jan', entryDate: '2026-01-15'),
        ]);

        $repo = $this->createRepo([
            $facilityId->toString().':2025' => $snap2025,
            $facilityId->toString().':2026' => $snap2026,
        ]);

        $resolver = new MultiYearReportingWorkspaceResolver($repo);
        $resolved = $resolver->resolveForPeriod($facility, [], $period);
        self::assertNotNull($resolved);

        // Opening balance MUST stay anchored to 2025 (120 min, NOT 999 min from 2026!)
        self::assertCount(2, $resolved['primarySnapshot']->staffMembers);
        self::assertSame(120, $resolved['primarySnapshot']->staffMembers[0]->overtimeCarryoverMinutes);
        // End-year-only new hire is cleanly merged!
        self::assertSame('Neuzugang Jan', $resolved['primarySnapshot']->staffMembers[1]->displayName);
    }

    public function testS214RemarksAndHourlyReductionPreserveFlextimeAndAutoGeneratedFlags(): void
    {
        $facilityId = FacilityId::fromString('019c0000-0000-7000-8000-000000000301');
        $staffId = StaffId::fromString('019c0000-0000-7000-8000-000000000302');
        $staff = $this->createStaff($staffId, 'Clara Gleitzeit');

        $flexDay = new DayEntryRecord(
            dayOfWeek: 2, // Tue 2026-01-06 (KW 2)
            block1: null,
            autoGenerated: true,
            isFlextimeDay: true,
            flextimeLabel: 'Homeoffice',
            planningState: PlanningCellState::Auto,
        );
        $autoShiftDay = new DayEntryRecord(
            dayOfWeek: 3, // Wed 2026-01-07 (KW 2)
            block1: new ShiftBlockRecord(8, 0, 16, 0),
            autoGenerated: true,
            isFlextimeDay: true,
            flextimeLabel: 'Buero',
            planningState: PlanningCellState::Auto,
        );

        $week = (new WeekScheduleRecord(
            weekNumber: 2,
            employeeRows: [new EmployeeWeekRecord($staffId, [2 => $flexDay, 3 => $autoShiftDay])],
        ))->markPublished(new \DateTimeImmutable('2026-01-01 08:00:00', new \DateTimeZone('UTC')));

        // Restore autoGenerated on draft to test draft preservation too
        $week = $week->withDraftContent([], [new EmployeeWeekRecord($staffId, [2 => $flexDay, 3 => $autoShiftDay])]);

        $repo = $this->createRepo([$facilityId->toString().':2026' => $this->createSnapshot($facilityId, 2026, [$staff], [$week])]);
        $directory = $this->createDirectory([new FacilitySummary($facilityId, 'Kita Flex', FacilityType::Kita, 2026)]);
        $leadActor = $this->createActor(UserRole::Leitung, $facilityId, null);
        $empActor = $this->createActor(UserRole::Mitarbeiter, $facilityId, $staffId);

        // 1. UpdateTimesheetRemarksHandler set + clear remark must preserve isFlextimeDay, flextimeLabel, autoGenerated
        $remarksHandler = new UpdateTimesheetRemarksHandler($directory, $repo);
        $remarksHandler->handle(new UpdateTimesheetRemarksCommand($facilityId, $staffId, 2026, 1, ['2026-01-06' => 'Hinweis'], $leadActor));
        $remarksHandler->handle(new UpdateTimesheetRemarksCommand($facilityId, $staffId, 2026, 1, ['2026-01-06' => ''], $leadActor));

        $afterLeadRemarks = $repo->load($facilityId, 2026);
        self::assertNotNull($afterLeadRemarks);
        $savedTue = $afterLeadRemarks->weeks[0]->employeeRows[0]->days[2] ?? null;
        self::assertNotNull($savedTue);
        self::assertTrue($savedTue->isFlextimeDay);
        self::assertSame('Homeoffice', $savedTue->flextimeLabel);
        self::assertTrue($savedTue->autoGenerated);
        self::assertSame(PlanningCellState::Auto, $savedTue->planningState);

        // 2. UpdateEmployeeTimesheetRemarksHandler set + clear must keep flextime day (not drop as empty)
        $empRemarksHandler = new UpdateEmployeeTimesheetRemarksHandler($directory, $repo);
        $empRemarksHandler->handle(new UpdateEmployeeTimesheetRemarksCommand($facilityId, $staffId, 2026, 1, ['2026-01-06' => 'Eigen'], $empActor));
        $empRemarksHandler->handle(new UpdateEmployeeTimesheetRemarksCommand($facilityId, $staffId, 2026, 1, ['2026-01-06' => ''], $empActor));

        $afterEmpRemarks = $repo->load($facilityId, 2026);
        self::assertNotNull($afterEmpRemarks);
        $savedTueAfterEmp = $afterEmpRemarks->weeks[0]->employeeRows[0]->days[2] ?? null;
        self::assertNotNull($savedTueAfterEmp);
        self::assertTrue($savedTueAfterEmp->isFlextimeDay);
        self::assertSame('Homeoffice', $savedTueAfterEmp->flextimeLabel);

        // 3. AbsenceScheduleApplier::applyHourlyOvertimeReduction preserves flextime + autoGenerated
        $applier = new AbsenceScheduleApplier();
        $reducedSnapshot = $applier->applyHourlyOvertimeReduction(
            snapshot: $afterEmpRemarks,
            staffId: $staffId,
            workdays: [new WorkdaySlot('2026-01-07', 2026, 2, 3)],
            reductionWindow: new TimeRange(new TimeOfDay(14, 0), new TimeOfDay(16, 0)),
        );
        $reducedWed = $reducedSnapshot->weeks[0]->employeeRows[0]->days[3] ?? null;
        self::assertNotNull($reducedWed);
        self::assertTrue($reducedWed->isFlextimeDay);
        self::assertSame('Buero', $reducedWed->flextimeLabel);
        self::assertTrue($reducedWed->autoGenerated);
        self::assertSame(PlanningCellState::Auto, $reducedWed->planningState);
        self::assertSame('Mehrzeit 14:00-16:00', $reducedWed->dayNote);
    }

    public function testS215BoundaryDaysSatisfyBothMonthlyIdentitiesAcross2026W53And20270101(): void
    {
        $facilityId = FacilityId::fromString('019c0000-0000-7000-8000-000000000401');
        $staffId = StaffId::fromString('019c0000-0000-7000-8000-000000000402');
        $staff = $this->createStaff($staffId, 'Dora Grenze', weeklyHours: 40.0);

        // 2026-W53 runs Mon 2026-12-28 .. Fri 2027-01-01 .. Sun 2027-01-03!
        // On Fri 2027-01-01 (day 5 of 2026-W53), employee works 08:00-17:30 (9.5h gross - 45m break = 8h45m net vs 8h00m target => +45m delta!).
        $week53 = (new WeekScheduleRecord(
            weekNumber: 53,
            employeeRows: [
                new EmployeeWeekRecord($staffId, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)), // 8h00 net (0 delta)
                    2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)), // 8h00 net (0 delta)
                    3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)), // 8h00 net (0 delta)
                    4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)), // 8h00 net (0 delta)
                    5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 17, 30)), // 8h45 net (+45m delta on 2027-01-01!)
                ]),
            ],
        ))->markPublished(new \DateTimeImmutable('2026-12-20 08:00:00', new \DateTimeZone('UTC')));

        $snap2026 = $this->createSnapshot($facilityId, 2026, [$staff], [$week53]);
        $snap2027 = $this->createSnapshot($facilityId, 2027, [$staff->withOpeningBalances(0.0, 45, 0.0, 0.0)], []);
        $repo = $this->createRepo([
            $facilityId->toString().':2026' => $snap2026,
            $facilityId->toString().':2027' => $snap2027,
        ]);
        $directory = $this->createDirectory([new FacilitySummary($facilityId, 'Kita Grenze', FacilityType::Kita, 2026)]);
        $handler = new BuildEmployeeTimesheetHandler($directory, $repo, $this->createClock('2027-02-15 10:00:00'));
        $actor = $this->createActor(UserRole::Leitung, $facilityId, null);

        // Dec 2026: trailing 2027-01-01 (+45m) is explicitly exposed in tailBoundaryDeltaMinutes
        $dec2026 = $handler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2026, 12, $actor));
        self::assertSame(45, $dec2026->tailBoundaryDeltaMinutes);
        self::assertSame('+00:45', $dec2026->tailBoundaryDeltaFormatted);
        self::assertSame('2026-W53', $dec2026->tailBoundaryIsoWeekLabel);
        self::assertSame(
            $dec2026->closingOvertimeMinutes,
            $dec2026->carryoverFromPreviousMonthMinutes + $dec2026->totalDeltaMinutes + $dec2026->totalOvertimeCreditMinutes + $dec2026->tailBoundaryDeltaMinutes,
        );
        self::assertSame($dec2026->totalDeltaMinutes, $dec2026->totalNetMinutes - $dec2026->totalTargetMinutes);

        // Jan 2027: leading 2027-01-01 info day does NOT inflate totalNetMinutes, so Ist - Soll === Saldo!
        $jan2027 = $handler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2027, 1, $actor));
        self::assertTrue($jan2027->days[0]->isAdjacentPeriodBoundaryDay);
        self::assertSame(0, $jan2027->totalTargetMinutes);
        self::assertSame(0, $jan2027->totalNetMinutes);
        self::assertSame(0, $jan2027->totalDeltaMinutes);
        self::assertSame($jan2027->totalDeltaMinutes, $jan2027->totalNetMinutes - $jan2027->totalTargetMinutes);
        self::assertSame(45, $jan2027->closingOvertimeMinutes);
    }

    public function testS205OutgoingSecondmentAggregatesTargetFacilityShiftsAndTrackedHoursWithoutDoubleCounting(): void
    {
        $sourceFacId = FacilityId::fromString('019c0000-0000-7000-8000-000000000501');
        $targetFacId = FacilityId::fromString('019c0000-0000-7000-8000-000000000502');
        $staffId = StaffId::fromString('019c0000-0000-7000-8000-000000000503');

        $staff = $this->createStaff($staffId, 'Emil Abordnung', weeklyHours: 40.0);

        // KW 2 2026 (2026-01-05 .. 2026-01-09):
        // Mon & Tue in Home Facility (2 x 8h = 16h), Wed-Fri seconded to Target Facility (3 x 8h = 24h)
        $homeWeek = new WeekScheduleRecord(
            weekNumber: 2,
            employeeRows: [
                new EmployeeWeekRecord($staffId, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                    2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                ]),
            ],
        );
        $targetWeek = new WeekScheduleRecord(
            weekNumber: 2,
            employeeRows: [
                new EmployeeWeekRecord($staffId, [
                    3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                    4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                    5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 17, 30)), // 8h45 net (+45m overtime!)
                ]),
            ],
        );

        $homeSnap = $this->createSnapshot($sourceFacId, 2026, [$staff], [$homeWeek]);
        $targetSnap = $this->createSnapshot($targetFacId, 2026, [], [$targetWeek]);
        $repo = $this->createRepo([
            $sourceFacId->toString().':2026' => $homeSnap,
            $targetFacId->toString().':2026' => $targetSnap,
        ]);

        $secondment = new StaffSecondmentRecord(
            id: '019c0000-0000-7000-8000-000000000509',
            carrierId: '019c0000-0000-7000-8000-000000000599',
            staffId: $staffId->toString(),
            sourceFacilityId: $sourceFacId->toString(),
            targetFacilityId: $targetFacId->toString(),
            startDate: '2026-01-07',
            endDate: '2026-01-09',
            createdByUserId: '019c0000-0000-7000-8000-000000000598',
            createdAt: new \DateTimeImmutable('2026-01-01 08:00:00', new \DateTimeZone('UTC')),
        );

        $secondmentLookup = new readonly class([$secondment]) implements StaffSecondmentLookupInterface {
            /** @param list<StaffSecondmentRecord> $items */
            public function __construct(private array $items)
            {
            }

            public function findActiveForSourceFacilityInRange(FacilityId $sourceFacilityId, string $fromIso, string $toIso): array
            {
                return array_values(array_filter(
                    $this->items,
                    static fn (StaffSecondmentRecord $s): bool => $s->sourceFacilityId === $sourceFacilityId->toString() && $s->startDate <= $toIso && $s->endDate >= $fromIso,
                ));
            }

            public function findActiveForTargetFacilityInRange(FacilityId $targetFacilityId, string $fromIso, string $toIso): array
            {
                return [];
            }

            public function findActiveForStaffInRange(StaffId $staffId, string $fromIso, string $toIso): array
            {
                return [];
            }

            public function listForFacility(FacilityId $facilityId): array
            {
                return [];
            }
        };

        $projectionService = new AnnualWorkspaceProjectionService(
            secondmentLookup: $secondmentLookup,
            workspaceRepository: $repo,
        );

        $projection = $projectionService->project($homeSnap);
        $emp = $projection->allEmployees()[0];

        // Target = 40h (2400m), Actual = 16h home + 24h45m target = 40h45m (2445m) -> +45m (ZERO -24:00 phantom deficit!)
        self::assertSame(2400, $emp->totalTargetTime->toInt());
        self::assertSame(2445, $emp->totalNetTime->toInt());
        self::assertSame(45, $emp->endOvertimeBalance->toInt());

        // Target facility report does NOT double-count seconded-in staff (not in target staffMembers)
        $targetProjection = $projectionService->project($targetSnap);
        self::assertSame([], $targetProjection->allEmployees());
    }

    public function testS301AndS208RolloverPreservesAutomationConfigTemplatesAndFreshAzvRtEntitlement(): void
    {
        $facilityId = FacilityId::fromString('019c0000-0000-7000-8000-000000000601');
        $staffId = StaffId::fromString('019c0000-0000-7000-8000-000000000602');

        $staff = $this->createStaff($staffId, 'Frieda Wechsel', azvDays: 2.0, regenerationDays: 2.0);
        $automationConfig = AutomationConfigRecord::empty();
        $customCode = new ScheduleCodeDefinition(
            id: '019c0000-0000-7000-8000-000000000610',
            code: 'FB',
            fullName: 'Fortbildung',
            effect: ScheduleCodeEffect::PaidNeutralDay,
            counter: ScheduleCodeCounter::None,
            counterDelta: 0.0,
            absenceFraction: 1.0,
            isSensitive: false,
            textColorHex: '#1d4ed8',
            badgeBackgroundHex: '#dbeafe',
            origin: ScheduleCodeOrigin::Facility,
            sortOrder: 1,
            isActive: true,
        );

        $week1 = new WeekScheduleRecord(
            weekNumber: 1,
            employeeRows: [
                new EmployeeWeekRecord($staffId, [
                    1 => new DayEntryRecord(1, dayNote: 'AZV'), // remaining AZV = 1.0
                    2 => new DayEntryRecord(2, dayNote: 'RT'),  // remaining RT = 1.0
                ]),
            ],
        );

        $sourceSnap = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Rollover',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [$staff],
            weeks: [$week1],
            automationConfig: $automationConfig,
            scheduleCodeTemplates: [$customCode],
        );

        // Simulate DB adapter behavior: load(2027) returns a non-null EMPTY WorkspaceSnapshot with automationConfig: null!
        $emptyDbTarget2027 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Kita Rollover',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [],
            weeks: [],
            automationConfig: null,
            scheduleCodeTemplates: [],
        );

        $repo = $this->createRepo([
            $facilityId->toString().':2026' => $sourceSnap,
            $facilityId->toString().':2027' => $emptyDbTarget2027,
        ]);
        $directory = $this->createDirectory([new FacilitySummary($facilityId, 'Kita Rollover', FacilityType::Kita, 2026)]);
        $updater = new class implements FacilityPlanningYearUpdaterInterface {
            public function updatePlanningYear(FacilityId $facilityId, int $planningYear): void
            {
            }
        };

        $options = new YearRolloverOptions(
            carryOverAzv: true,
            carryOverRegeneration: true,
        );
        $actor = $this->createActor(UserRole::Leitung, $facilityId, null);

        $previewHandler = new PreviewYearRolloverHandler($directory, $repo);
        $preview = $previewHandler->handle(new PreviewYearRolloverQuery($facilityId, 2026, $options, $actor));
        self::assertSame(3.0, $preview->staffPreviews[0]->targetAzvDays);
        self::assertSame(3.0, $preview->staffPreviews[0]->targetRegenerationDays);

        $execHandler = new ExecuteYearRolloverHandler($directory, $repo, $updater);
        $result = $execHandler->handle(new ExecuteYearRolloverCommand($facilityId, 2026, $options, $actor));

        // S3-01: automationConfig & scheduleCodeTemplates MUST be preserved despite non-null empty DB target!
        self::assertNotNull($result->targetSnapshot->automationConfig);
        self::assertCount(1, $result->targetSnapshot->scheduleCodeTemplates);
        self::assertSame('FB', $result->targetSnapshot->scheduleCodeTemplates[0]->code);

        // S2-08: Fresh 2.0 entitlement + 1.0 remaining = 3.0!
        self::assertSame(3.0, $result->targetSnapshot->staffMembers[0]->azvDays);
        self::assertSame(3.0, $result->targetSnapshot->staffMembers[0]->regenerationDays);
    }

    public function testS207OpenPastPunchAndCompletedMonthPublishedOnlyParityAcrossAllReportingViews(): void
    {
        $facilityId = FacilityId::fromString('019c0000-0000-7000-8000-000000000701');
        $staffId = StaffId::fromString('019c0000-0000-7000-8000-000000000702');
        $staff = $this->createStaff($staffId, 'Greta Paritaet', weeklyHours: 40.0);

        // KW 2 2026 (Jan 2026, completed relative to today 2026-06-15):
        // Published snapshot has Mon 08:00-16:30 (8h00 net).
        // Later unpublished draft adds Tue 08:00-18:00 (must be ignored for completed Jan 2026!).
        // On Wed 2026-01-07 there is an OPEN past punch in tracked time!
        $publishedWeek = (new WeekScheduleRecord(
            weekNumber: 2,
            employeeRows: [
                new EmployeeWeekRecord($staffId, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                    3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                ]),
            ],
        ))->markPublished(new \DateTimeImmutable('2026-01-01 08:00:00', new \DateTimeZone('UTC')));

        // Add unpublished draft shift on Tue
        $weekWithDraftEdit = $publishedWeek->withDraftContent([], [
            new EmployeeWeekRecord($staffId, [
                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 18, 0)),
                3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
            ]),
        ]);

        $snap = $this->createSnapshot($facilityId, 2026, [$staff], [$weekWithDraftEdit]);
        $repo = $this->createRepo([$facilityId->toString().':2026' => $snap]);
        $facility = new FacilitySummary($facilityId, 'Kita Paritaet', FacilityType::Kita, 2026, timeTrackingEnabled: true);
        $directory = $this->createDirectory([$facility]);
        $clock = $this->createClock('2026-06-15 10:00:00');
        $actor = $this->createActor(UserRole::Leitung, $facilityId, null);

        $trackedProvider = new readonly class($staffId) implements TrackedWorkTimeProviderInterface {
            public function __construct(private StaffId $staffId)
            {
            }

            public function findConfirmedOrActiveInDateRange(FacilityId $facilityId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
            {
                return [
                    $this->staffId->toString() => [
                        '2026-01-05' => new TrackedDaySummary(
                            date: '2026-01-05',
                            staffId: $this->staffId,
                            checkInHour: 8,
                            checkInMinute: 0,
                            checkOutHour: 16,
                            checkOutMinute: 30,
                            recordedBreakMinutes: 30,
                            effectiveBreakMinutes: 30,
                            netMinutes: 480,
                            wasRetroactivelyEdited: false,
                            confirmationStatus: 'confirmed_by_employee',
                        ),
                    ],
                ];
            }

            public function findOpenBeforeDateForFacility(FacilityId $facilityId, \DateTimeImmutable $beforeDate, ?\DateTimeImmutable $now = null): array
            {
                return [
                    $this->staffId->toString() => [
                        '2026-01-07' => new OpenPastTimeRecordSummary(
                            recordId: '019c0000-0000-7000-8000-000000000750',
                            staffId: $this->staffId,
                            workDateIso: '2026-01-07',
                            workDateLabel: '07.01.2026',
                            status: DashboardPunchStatus::Working,
                            firstCheckInFormatted: '08:00',
                            openBlockStartFormatted: '08:00',
                        ),
                    ],
                ];
            }
        };

        $projectionService = new AnnualWorkspaceProjectionService(trackedWorkTimeProvider: $trackedProvider);

        $timesheetHandler = new BuildEmployeeTimesheetHandler($directory, $repo, $clock, $projectionService, trackedWorkTimeProvider: $trackedProvider);
        $tsView = $timesheetHandler->handle(new BuildEmployeeTimesheetQuery($facilityId, $staffId, 2026, 1, $actor));

        $annualHandler = new BuildAnnualSummaryHandler($directory, $repo, $projectionService, clock: $clock, trackedWorkTimeProvider: $trackedProvider);
        $annualView = $annualHandler->handle(new BuildAnnualSummaryQuery($facilityId, 2026, $actor));

        $previewHandler = new PreviewYearRolloverHandler($directory, $repo, $projectionService, clock: $clock, trackedWorkTimeProvider: $trackedProvider);
        $rolloverPreview = $previewHandler->handle(new PreviewYearRolloverQuery($facilityId, 2026, new YearRolloverOptions(), $actor));

        $catalog = new readonly class implements MultiYearWorkspaceCatalogInterface {
            public function listAvailableYears(FacilityId $facilityId): array
            {
                return [2026];
            }
        };
        $exportProvider = new AnnualSummaryExportProvider(
            $directory,
            $catalog,
            new MultiYearReportingWorkspaceResolver($repo, $catalog),
            $projectionService,
            $clock,
            $trackedProvider,
        );
        $exported = $exportProvider->buildAnnualSummaries($facilityId, [2026]);

        // ALL 4 reporting consumers MUST match EES closing balance identically!
        self::assertSame($tsView->closingOvertimeMinutes, $annualView->rows[0]->endOvertimeMinutes);
        self::assertSame($tsView->closingOvertimeMinutes, $rolloverPreview->staffPreviews[0]->sourceEndOvertimeMinutes);
        $exportedPeriod = array_values($exported)[0] ?? null;
        self::assertIsArray($exportedPeriod);
        /** @var list<array{end_overtime_balance_minutes: int}> $exportedEmployees */
        $exportedEmployees = $exportedPeriod['employees'];
        self::assertSame($tsView->closingOvertimeMinutes, $exportedEmployees[0]['end_overtime_balance_minutes']);
    }

    private function createStaff(
        StaffId $id,
        string $name,
        float $weeklyHours = 40.0,
        ?string $entryDate = null,
        int $overtimeCarryoverMinutes = 0,
        float $azvDays = 0.0,
        float $regenerationDays = 0.0,
    ): StaffMemberRecord {
        return new StaffMemberRecord(
            id: $id,
            displayName: $name,
            personnelNumber: null,
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: $weeklyHours,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: $overtimeCarryoverMinutes,
            azvDays: $azvDays,
            regenerationDays: $regenerationDays,
            sortOrder: 0,
            isActive: true,
            entryDate: $entryDate,
        );
    }

    /**
     * @param list<StaffMemberRecord>  $staff
     * @param list<WeekScheduleRecord> $weeks
     */
    private function createSnapshot(FacilityId $facilityId, int $year, array $staff, array $weeks = []): WorkspaceSnapshot
    {
        return new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: $year,
            facilityName: 'Kita Test',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: $staff,
            weeks: $weeks,
        );
    }

    /**
     * @param array<string, WorkspaceSnapshot> $initial
     */
    private function createRepo(array $initial): PlanningWorkspaceRepositoryInterface
    {
        return new class($initial) implements PlanningWorkspaceRepositoryInterface {
            /** @param array<string, WorkspaceSnapshot> $store */
            public function __construct(private array $store)
            {
            }

            public function load(FacilityId $facilityId, int $planningYear): ?WorkspaceSnapshot
            {
                return $this->store[$facilityId->toString().':'.$planningYear] ?? null;
            }

            public function save(WorkspaceSnapshot $snapshot): void
            {
                $this->store[$snapshot->facilityId->toString().':'.$snapshot->planningYear] = $snapshot;
            }

            public function delete(FacilityId $facilityId, int $planningYear): void
            {
                unset($this->store[$facilityId->toString().':'.$planningYear]);
            }

            public function hasWorkspace(FacilityId $facilityId, int $planningYear): bool
            {
                return isset($this->store[$facilityId->toString().':'.$planningYear]);
            }

            public function isDirty(FacilityId $facilityId, int $planningYear): bool
            {
                return false;
            }
        };
    }

    /**
     * @param list<FacilitySummary> $facilities
     */
    private function createDirectory(array $facilities): FacilityDirectoryInterface
    {
        return new readonly class($facilities) implements FacilityDirectoryInterface {
            /** @param list<FacilitySummary> $facilities */
            public function __construct(private array $facilities)
            {
            }

            public function findSummaryById(FacilityId $facilityId): ?FacilitySummary
            {
                foreach ($this->facilities as $f) {
                    if ($f->id->equals($facilityId)) {
                        return $f;
                    }
                }

                return null;
            }

            public function findByKioskCode(string $code): ?FacilitySummary
            {
                return null;
            }

            public function findAllSummaries(): array
            {
                return $this->facilities;
            }

            public function findSummariesByCarrierId(CarrierId $carrierId): array
            {
                return $this->facilities;
            }

            /** @return list<FacilityAreaSummary> */
            public function findAreasByFacilityId(FacilityId $facilityId): array
            {
                return [];
            }
        };
    }

    private function createClock(string $dateTime): ClockInterface
    {
        $dt = new \DateTimeImmutable($dateTime, new \DateTimeZone('UTC'));

        return new readonly class($dt) implements ClockInterface {
            public function __construct(private \DateTimeImmutable $dt)
            {
            }

            public function now(): \DateTimeImmutable
            {
                return $this->dt;
            }

            public function today(): \DateTimeImmutable
            {
                return $this->dt->setTime(0, 0, 0);
            }
        };
    }

    private function createActor(UserRole $role, FacilityId $facilityId, ?StaffId $linkedStaffId): AuthenticatedActorInterface
    {
        $permissions = RoleDefaultPermissions::forRole($role);

        return new readonly class($role, $facilityId, $linkedStaffId, $permissions) implements AuthenticatedActorInterface {
            /** @param list<Permission> $permissions */
            public function __construct(
                private UserRole $role,
                private FacilityId $facilityId,
                private ?StaffId $linkedStaffId,
                private array $permissions,
            ) {
            }

            public function getActorUserId(): UserId
            {
                return UserId::fromString('019c0000-0000-7000-8000-000000000999');
            }

            public function getEmail(): string
            {
                return 'test@example.test';
            }

            public function getDisplayName(): string
            {
                return 'Test Leitung';
            }

            public function getPrimaryRole(): UserRole
            {
                return $this->role;
            }

            public function highestRole(): UserRole
            {
                return $this->role;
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
                return $this->linkedStaffId;
            }

            /** @return list<AreaId> */
            public function getAllowedAreaIds(): array
            {
                return [];
            }

            public function effectivePermissions(): array
            {
                return $this->permissions;
            }

            public function hasEffectivePermission(Permission $permission): bool
            {
                return in_array($permission, $this->permissions, true);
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
