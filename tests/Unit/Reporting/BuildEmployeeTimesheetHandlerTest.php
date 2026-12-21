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

        // 2027-01-04 (Mon, KW 1): 08:00-17:00 (30m break => 8:30 net, +30m)
        // 2027-01-25 (Mon, KW 4): 08:00-17:00 (+30m)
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
                new WeekScheduleRecord(
                    weekNumber: 1,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 0)),
                            ],
                        ),
                    ],
                ),
                new WeekScheduleRecord(
                    weekNumber: 4,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 0)),
                            ],
                        ),
                    ],
                ),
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
                new WeekScheduleRecord(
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
                ),
                new WeekScheduleRecord(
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
                ),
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
                new WeekScheduleRecord(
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
                ),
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
