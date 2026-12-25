<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reporting;

use App\Contracts\AbsenceRequests\AbsenceRequestsDashboardProviderInterface;
use App\Contracts\AbsenceRequests\AbsenceRequestsDashboardSummary;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RoleDefaultPermissions;
use App\Contracts\Security\UserRole;
use App\Contracts\ShiftPlanning\ShiftChangeDashboardProviderInterface;
use App\Contracts\ShiftPlanning\ShiftChangeDashboardSummary;
use App\Contracts\TimeTracking\DashboardPunchStatus;
use App\Contracts\TimeTracking\TimeTrackingDashboardProviderInterface;
use App\Contracts\TimeTracking\TimeTrackingDashboardSummary;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\KitaAdditionalRole;
use App\Contracts\Workspace\KitaRoleAssignmentRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\Dashboard\BuildFacilityDashboardHandler;
use App\Reporting\Application\Dashboard\BuildFacilityDashboardQuery;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use PHPUnit\Framework\TestCase;

final class BuildFacilityDashboardHandlerTest extends TestCase
{
    public function testEmployeeReceivesOwnShiftEventsAndCalloutsWithZeroManagementMetrics(): void
    {
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-000000000101');
        $areaId = AreaId::fromString('01950000-0000-7000-8000-000000000201');
        $staffId = StaffId::fromString('01950000-0000-7000-8000-000000000301');
        $otherStaffId = StaffId::fromString('01950000-0000-7000-8000-000000000302');

        $today = new \DateTimeImmutable('2026-06-15 09:00:00'); // Monday KW 25
        $isoWeek = IsoWeek::fromDate($today);

        $facility = $this->createFacilitySummary($facilityId, timeTrackingEnabled: true);
        $area = new FacilityAreaSummary($areaId, $facilityId, 'Krippe', 1);

        $ownStaff = $this->createStaff($staffId, 'Mitarbeiter Eins', $areaId, [
            new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer, '2026-06-30'),
        ]);
        $otherStaff = $this->createStaff($otherStaffId, 'Mitarbeiter Zwei', $areaId);

        $todayEvent = new DayEventRecord(
            id: 'evt-1',
            templateId: 'tpl-1',
            code: 'EG',
            title: 'Elterngespraech',
            startHour: 10,
            startMinute: 0,
            endHour: 10,
            endMinute: 45,
            countsInGroupCoverage: false,
            targetAreaId: null,
            note: 'Raum 2',
            privateNote: 'Eigene vertrauliche Notiz A',
            enteredByEmployee: true,
        );

        $weekRecord = new WeekScheduleRecord(
            weekNumber: $isoWeek->week,
            facilityDayNotices: [1 => 'Sommerfest'],
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $staffId,
                    days: [
                        1 => new DayEntryRecord(
                            dayOfWeek: 1,
                            block1: new ShiftBlockRecord(7, 30, 13, 0),
                            block2: new ShiftBlockRecord(14, 0, 16, 0),
                            dayNote: 'Fruehdienst',
                            dayEvents: [$todayEvent],
                        ),
                        2 => new DayEntryRecord(
                            dayOfWeek: 2,
                            block1: new ShiftBlockRecord(8, 0, 15, 0),
                            block2: null,
                            dayNote: null,
                        ),
                    ],
                ),
                new EmployeeWeekRecord(
                    staffId: $otherStaffId,
                    days: [
                        1 => new DayEntryRecord(
                            dayOfWeek: 1,
                            block1: null,
                            block2: null,
                            dayNote: 'Krank mit Attest',
                        ),
                    ],
                ),
            ],
        );
        $weekRecord = $weekRecord->markPublished(new \DateTimeImmutable('2026-06-01 08:00:00', new \DateTimeZone('UTC')));

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            areas: [$area],
            staffMembers: [$ownStaff, $otherStaff],
            weeks: [$weekRecord],
        );

        $ttProvider = $this->createSpyTimeTrackingProvider(new TimeTrackingDashboardSummary(
            employeeTodayStatus: DashboardPunchStatus::Working,
            employeePendingEditConfirmationsCount: 2,
            employeeDisputedEditsCount: 1,
            activeManagementAlertsCount: 9,
            pendingEmployeeConfirmationsTotal: 7,
            disputedEditsTotal: 4,
        ));
        $arProvider = $this->createSpyAbsenceRequestsProvider(new AbsenceRequestsDashboardSummary(
            employeePendingAbsenceRequestsCount: 1,
            employeePendingTimeCorrectionRequestsCount: 2,
            managementPendingAbsenceRequestsCount: 8,
            managementPendingTimeCorrectionRequestsCount: 5,
        ));
        $scProvider = $this->createSpyShiftChangeProvider(new ShiftChangeDashboardSummary(
            employeeIncomingSwapsAwaitingConsentCount: 3,
            employeeOpenOwnProposalsCount: 1,
            managementPendingProposalsCount: 6,
        ));

        $handler = new BuildFacilityDashboardHandler(
            facilityDirectory: $this->createFacilityDirectory($facility, [$area]),
            workspaceRepository: $this->createWorkspaceRepository($snapshot),
            timeTrackingDashboardProvider: $ttProvider,
            absenceRequestsDashboardProvider: $arProvider,
            shiftChangeDashboardProvider: $scProvider,
            clock: $this->createClock($today),
        );

        $actor = $this->createActor(UserRole::Mitarbeiter, $facilityId, $staffId);
        $view = $handler->handle(new BuildFacilityDashboardQuery($facilityId, $actor));

        // Management section must be strictly null for Mitarbeiter and providers must never request management metrics
        self::assertNull($view->managementSection);
        self::assertFalse($ttProvider->lastIncludeManagementMetrics);
        self::assertFalse($arProvider->lastIncludeManagementMetrics);
        self::assertFalse($scProvider->lastIncludeManagementMetrics);

        self::assertNotNull($view->employeeSection);
        self::assertSame('Mitarbeiter Eins', $view->employeeSection->staffDisplayName);
        self::assertSame('Krippe', $view->employeeSection->areaName);
        self::assertSame(DashboardPunchStatus::Working, $view->employeeSection->todayPunchStatus);
        self::assertSame(2, $view->employeeSection->pendingEditConfirmationsCount);
        self::assertSame(1, $view->employeeSection->disputedEditsCount);
        self::assertSame(3, $view->employeeSection->incomingSwapsAwaitingConsentCount);
        self::assertSame(1, $view->employeeSection->openOwnSwapProposalsCount);
        self::assertSame(1, $view->employeeSection->pendingAbsenceRequestsCount);
        self::assertSame(2, $view->employeeSection->pendingTimeCorrectionRequestsCount);
        self::assertTrue($view->employeeSection->hasPersonalActionCallouts());

        self::assertNotNull($view->employeeSection->todayShift);
        self::assertSame('07:30 - 13:00', $view->employeeSection->todayShift->block1Formatted);
        self::assertSame('14:00 - 16:00', $view->employeeSection->todayShift->block2Formatted);
        self::assertSame('Fruehdienst', $view->employeeSection->todayShift->dayNote);
        self::assertSame('Sommerfest', $view->employeeSection->todayShift->facilityDayNotice);
        self::assertCount(1, $view->employeeSection->todayShift->dayEvents);
        self::assertSame('Eigene vertrauliche Notiz A', $view->employeeSection->todayShift->dayEvents[0]->privateNote);

        // Next 5 workdays preview
        self::assertCount(5, $view->employeeSection->upcomingShifts);
        self::assertSame('2026-06-16', $view->employeeSection->upcomingShifts[0]->dateIso);
        self::assertSame('08:00 - 15:00', $view->employeeSection->upcomingShifts[0]->block1Formatted);
        self::assertSame('2026-06-22', $view->employeeSection->upcomingShifts[4]->dateIso);
    }

    public function testLeitungReceivesQuickStartOnEmptyFacilityAndFullManagementTasksAndExpiringCerts(): void
    {
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-000000000102');
        $areaId = AreaId::fromString('01950000-0000-7000-8000-000000000202');
        $today = new \DateTimeImmutable('2026-06-15 09:00:00');
        $isoWeek = IsoWeek::fromDate($today);

        $facility = $this->createFacilitySummary($facilityId, timeTrackingEnabled: true);
        $actor = $this->createActor(UserRole::Leitung, $facilityId, null);

        // 1. Empty facility -> Guided Quick-Start Checklist shows 0 / 4
        $emptySnapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            areas: [],
            staffMembers: [],
            weeks: [],
        );

        $handlerEmpty = new BuildFacilityDashboardHandler(
            facilityDirectory: $this->createFacilityDirectory($facility, []),
            workspaceRepository: $this->createWorkspaceRepository($emptySnapshot),
            timeTrackingDashboardProvider: $this->createSpyTimeTrackingProvider(TimeTrackingDashboardSummary::empty()),
            absenceRequestsDashboardProvider: $this->createSpyAbsenceRequestsProvider(AbsenceRequestsDashboardSummary::empty()),
            shiftChangeDashboardProvider: $this->createSpyShiftChangeProvider(ShiftChangeDashboardSummary::empty()),
            clock: $this->createClock($today),
        );

        $emptyView = $handlerEmpty->handle(new BuildFacilityDashboardQuery($facilityId, $actor));
        self::assertNotNull($emptyView->managementSection);
        self::assertNotNull($emptyView->managementSection->quickStart);
        self::assertSame(0, $emptyView->managementSection->quickStart->completedCount);
        self::assertSame(4, $emptyView->managementSection->quickStart->totalCount);

        // 2. Complete facility -> Quick-Start hidden, all management task counts and expiring certs (<= 60 days) populated
        $area = new FacilityAreaSummary($areaId, $facilityId, 'Elementar', 1);
        $staff1 = $this->createStaff(
            StaffId::fromString('01950000-0000-7000-8000-000000000311'),
            'Fachkraft A',
            $areaId,
            [
                new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer, '2026-06-01'), // expired
                new KitaRoleAssignmentRecord(KitaAdditionalRole::Brandschutzhelfer, '2026-07-20'), // within 60 days
                new KitaRoleAssignmentRecord(KitaAdditionalRole::Praxisanleiter, '2026-12-31'), // > 60 days (ignored)
            ],
        );
        $staff2 = $this->createStaff(
            StaffId::fromString('01950000-0000-7000-8000-000000000312'),
            'Fachkraft B',
            $areaId,
        );

        $rule = new StaffingRuleRecord(
            id: 'rule-1',
            name: 'Kernzeit',
            areaId: $areaId,
            weekdays: [1, 2, 3, 4, 5],
            shiftTypeId: null,
            startHour: 8,
            startMinute: 0,
            endHour: 14,
            endMinute: 0,
            minStaff: 2,
        );

        $completeSnapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            areas: [$area],
            staffMembers: [$staff1, $staff2],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: $isoWeek->week,
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord($staff1->id, [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0), null, null),
                        ]),
                        new EmployeeWeekRecord($staff2->id, [
                            1 => new DayEntryRecord(1, null, null, 'Krank'),
                        ]),
                    ],
                ),
            ],
            automationConfig: new AutomationConfigRecord(staffingRules: [$rule]),
        );

        $handlerComplete = new BuildFacilityDashboardHandler(
            facilityDirectory: $this->createFacilityDirectory($facility, [$area]),
            workspaceRepository: $this->createWorkspaceRepository($completeSnapshot),
            timeTrackingDashboardProvider: $this->createSpyTimeTrackingProvider(new TimeTrackingDashboardSummary(
                activeManagementAlertsCount: 2,
                pendingEmployeeConfirmationsTotal: 3,
                disputedEditsTotal: 1,
            )),
            absenceRequestsDashboardProvider: $this->createSpyAbsenceRequestsProvider(new AbsenceRequestsDashboardSummary(
                managementPendingAbsenceRequestsCount: 4,
                managementPendingTimeCorrectionRequestsCount: 2,
            )),
            shiftChangeDashboardProvider: $this->createSpyShiftChangeProvider(new ShiftChangeDashboardSummary(
                managementPendingProposalsCount: 3,
            )),
            clock: $this->createClock($today),
        );

        $completeView = $handlerComplete->handle(new BuildFacilityDashboardQuery($facilityId, $actor));
        $mgmt = $completeView->managementSection;
        self::assertNotNull($mgmt);
        self::assertNull($mgmt->quickStart);

        self::assertTrue($mgmt->canManageRequests);
        self::assertSame(4, $mgmt->pendingAbsenceRequestsCount);
        self::assertSame(2, $mgmt->pendingTimeCorrectionRequestsCount);
        self::assertSame(6, $mgmt->totalPendingRequestApprovals());

        self::assertTrue($mgmt->canManageShiftChanges);
        self::assertSame(3, $mgmt->pendingShiftChangesCount);

        self::assertTrue($mgmt->canViewTimeTrackingAlerts);
        self::assertSame(2, $mgmt->activeTimeTrackingAlertsCount);
        self::assertSame(3, $mgmt->pendingTimeEditConfirmationsTotal);
        self::assertSame(1, $mgmt->disputedTimeEditsTotal);

        self::assertTrue($mgmt->canViewExpiringCertificates);
        self::assertCount(2, $mgmt->expiringCertificates);
        self::assertSame('Ersthelfer', $mgmt->expiringCertificates[0]->roleLabel);
        self::assertTrue($mgmt->expiringCertificates[0]->isExpired);
        self::assertSame('Brandschutzhelfer', $mgmt->expiringCertificates[1]->roleLabel);
        self::assertFalse($mgmt->expiringCertificates[1]->isExpired);

        self::assertNotNull($mgmt->teamToday);
        self::assertSame(2, $mgmt->teamToday->totalActiveStaffCount);
        self::assertSame(1, $mgmt->teamToday->scheduledOnDutyCount);
        self::assertSame(1, $mgmt->teamToday->absentCount);
        self::assertFalse($mgmt->teamToday->isAreaScoped);
    }

    public function testLeitungUnloadedWorkspaceHandledCleanly(): void
    {
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-000000000103');
        $today = new \DateTimeImmutable('2026-06-15 09:00:00');
        $facility = $this->createFacilitySummary(
            $facilityId,
            timeTrackingEnabled: false,
        );
        $actor = $this->createActor(UserRole::Leitung, $facilityId, null);

        $handler = new BuildFacilityDashboardHandler(
            facilityDirectory: $this->createFacilityDirectory($facility, []),
            workspaceRepository: $this->createWorkspaceRepository(null, isDirty: false),
            timeTrackingDashboardProvider: $this->createSpyTimeTrackingProvider(TimeTrackingDashboardSummary::empty()),
            absenceRequestsDashboardProvider: $this->createSpyAbsenceRequestsProvider(AbsenceRequestsDashboardSummary::empty()),
            shiftChangeDashboardProvider: $this->createSpyShiftChangeProvider(ShiftChangeDashboardSummary::empty()),
            clock: $this->createClock($today),
        );

        $view = $handler->handle(new BuildFacilityDashboardQuery($facilityId, $actor));

        self::assertFalse($view->workspaceLoaded);
        self::assertFalse($view->isDirty);
        self::assertNull($view->employeeSection);
        self::assertNotNull($view->managementSection);
        self::assertNull($view->managementSection->quickStart);
        self::assertNull($view->managementSection->teamToday);
        self::assertSame([], $view->managementSection->expiringCertificates);
    }

    public function testAreaScopedPlanerSeesOnlyAllowedAreaSwapsAndTeamWithZeroSensitiveHrData(): void
    {
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-000000000104');
        $areaA = AreaId::fromString('01950000-0000-7000-8000-000000000211');
        $areaB = AreaId::fromString('01950000-0000-7000-8000-000000000212');
        $today = new \DateTimeImmutable('2026-06-15 09:00:00');
        $isoWeek = IsoWeek::fromDate($today);

        $facility = $this->createFacilitySummary($facilityId, timeTrackingEnabled: true);
        $staffInAreaA = $this->createStaff(
            StaffId::fromString('01950000-0000-7000-8000-000000000321'),
            'Team A Person',
            $areaA,
            [new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer, '2026-05-01')],
        );
        $staffInAreaB = $this->createStaff(
            StaffId::fromString('01950000-0000-7000-8000-000000000322'),
            'Team B Person',
            $areaB,
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            areas: [
                new FacilityAreaSummary($areaA, $facilityId, 'Bereich A', 1),
                new FacilityAreaSummary($areaB, $facilityId, 'Bereich B', 2),
            ],
            staffMembers: [$staffInAreaA, $staffInAreaB],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: $isoWeek->week,
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord($staffInAreaA->id, [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 15, 0), null, null),
                        ]),
                        new EmployeeWeekRecord($staffInAreaB->id, [
                            1 => new DayEntryRecord(1, null, null, 'Krank'),
                        ]),
                    ],
                ),
            ],
        );

        $scProvider = $this->createSpyShiftChangeProvider(new ShiftChangeDashboardSummary(
            managementPendingProposalsCount: 2,
        ));

        $handler = new BuildFacilityDashboardHandler(
            facilityDirectory: $this->createFacilityDirectory($facility, $snapshot->areas),
            workspaceRepository: $this->createWorkspaceRepository($snapshot),
            timeTrackingDashboardProvider: $this->createSpyTimeTrackingProvider(TimeTrackingDashboardSummary::empty()),
            absenceRequestsDashboardProvider: $this->createSpyAbsenceRequestsProvider(AbsenceRequestsDashboardSummary::empty()),
            shiftChangeDashboardProvider: $scProvider,
            clock: $this->createClock($today),
        );

        $planerActor = $this->createActor(UserRole::Planer, $facilityId, null, [$areaA]);
        $view = $handler->handle(new BuildFacilityDashboardQuery($facilityId, $planerActor));

        $mgmt = $view->managementSection;
        self::assertNotNull($mgmt);
        self::assertTrue($mgmt->canManageShiftChanges);
        self::assertSame(2, $mgmt->pendingShiftChangesCount);
        self::assertCount(1, $scProvider->lastAllowedAreaIds);
        self::assertTrue($scProvider->lastAllowedAreaIds[0]->equals($areaA));

        // Zero sensitive HR / cert alerts or absence management for default Planer
        self::assertFalse($mgmt->canManageRequests);
        self::assertFalse($mgmt->canViewExpiringCertificates);
        self::assertSame([], $mgmt->expiringCertificates);

        // Today team snapshot is strictly scoped to Bereich A
        self::assertNotNull($mgmt->teamToday);
        self::assertTrue($mgmt->teamToday->isAreaScoped);
        self::assertSame(1, $mgmt->teamToday->totalActiveStaffCount);
        self::assertSame(1, $mgmt->teamToday->scheduledOnDutyCount);
        self::assertSame(0, $mgmt->teamToday->absentCount);
    }

    private function createFacilitySummary(
        FacilityId $facilityId,
        bool $timeTrackingEnabled = false,
    ): FacilitySummary {
        return new FacilitySummary(
            id: $facilityId,
            name: 'Kita Musterhaus',
            type: FacilityType::Kita,
            planningYear: 2026,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            defaultViewDetailLevel: 3,
            keywordColorGroups: [],
            timeTrackingEnabled: $timeTrackingEnabled,
        );
    }

    /**
     * @param list<KitaRoleAssignmentRecord> $kitaRoles
     */
    private function createStaff(
        StaffId $staffId,
        string $name,
        ?AreaId $areaId,
        array $kitaRoles = [],
    ): StaffMemberRecord {
        return new StaffMemberRecord(
            id: $staffId,
            displayName: $name,
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 38.5,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 1,
            isActive: true,
            kitaRoles: $kitaRoles,
        );
    }

    /**
     * @param list<FacilityAreaSummary> $areas
     */
    private function createFacilityDirectory(FacilitySummary $facility, array $areas): FacilityDirectoryInterface
    {
        return new readonly class($facility, $areas) implements FacilityDirectoryInterface {
            /**
             * @param list<FacilityAreaSummary> $areas
             */
            public function __construct(
                private FacilitySummary $facility,
                private array $areas,
            ) {
            }

            public function findSummaryById(FacilityId $facilityId): ?FacilitySummary
            {
                return $this->facility->id->equals($facilityId) ? $this->facility : null;
            }

            public function findByKioskCode(string $code): ?FacilitySummary
            {
                return $this->facility->kioskCode === strtolower(trim($code)) ? $this->facility : null;
            }

            public function findAllSummaries(): array
            {
                return [$this->facility];
            }

            public function findSummariesByCarrierId(CarrierId $carrierId): array
            {
                return [];
            }

            public function findAreasByFacilityId(FacilityId $facilityId): array
            {
                return $this->facility->id->equals($facilityId) ? $this->areas : [];
            }
        };
    }

    private function createWorkspaceRepository(?WorkspaceSnapshot $snapshot, bool $isDirty = false): PlanningWorkspaceRepositoryInterface
    {
        return new readonly class($snapshot, $isDirty) implements PlanningWorkspaceRepositoryInterface {
            public function __construct(
                private ?WorkspaceSnapshot $snapshot,
                private bool $isDirty,
            ) {
            }

            public function load(FacilityId $facilityId, int $planningYear): ?WorkspaceSnapshot
            {
                if ($this->snapshot === null) {
                    return null;
                }

                return $this->snapshot->facilityId->equals($facilityId)
                    && $this->snapshot->planningYear === $planningYear
                    ? $this->snapshot
                    : null;
            }

            public function save(WorkspaceSnapshot $snapshot): void
            {
            }

            public function delete(FacilityId $facilityId, int $planningYear): void
            {
            }

            public function hasWorkspace(FacilityId $facilityId, int $planningYear): bool
            {
                return $this->load($facilityId, $planningYear) !== null;
            }

            public function isDirty(FacilityId $facilityId, int $planningYear): bool
            {
                return $this->isDirty;
            }
        };
    }

    private function createClock(\DateTimeImmutable $today): ClockInterface
    {
        return new readonly class($today) implements ClockInterface {
            public function __construct(private \DateTimeImmutable $today)
            {
            }

            public function today(): \DateTimeImmutable
            {
                return $this->today;
            }

            public function now(): \DateTimeImmutable
            {
                return $this->today;
            }
        };
    }

    /**
     * @param list<AreaId> $allowedAreaIds
     */
    private function createActor(
        UserRole $role,
        ?FacilityId $facilityId,
        ?StaffId $linkedStaffId,
        array $allowedAreaIds = [],
    ): AuthenticatedActorInterface {
        $permissions = RoleDefaultPermissions::forRole($role);

        return new readonly class($role, $facilityId, $linkedStaffId, $allowedAreaIds, $permissions) implements AuthenticatedActorInterface {
            /**
             * @param list<AreaId>     $allowedAreaIds
             * @param list<Permission> $permissions
             */
            public function __construct(
                private UserRole $role,
                private ?FacilityId $facilityId,
                private ?StaffId $linkedStaffId,
                private array $allowedAreaIds,
                private array $permissions,
            ) {
            }

            public function getActorUserId(): UserId
            {
                return UserId::fromString('01950000-0000-7000-8000-000000000999');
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

            public function getAllowedAreaIds(): array
            {
                return $this->allowedAreaIds;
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

    /**
     * @return TimeTrackingDashboardProviderInterface&object{lastIncludeManagementMetrics: bool}
     */
    private function createSpyTimeTrackingProvider(TimeTrackingDashboardSummary $summary): TimeTrackingDashboardProviderInterface
    {
        return new class($summary) implements TimeTrackingDashboardProviderInterface {
            public bool $lastIncludeManagementMetrics = false;

            public function __construct(private readonly TimeTrackingDashboardSummary $summary)
            {
            }

            public function summarizeForFacility(
                FacilityId $facilityId,
                \DateTimeImmutable $today,
                ?StaffId $forEmployeeStaffId,
                bool $includeManagementMetrics,
            ): TimeTrackingDashboardSummary {
                $this->lastIncludeManagementMetrics = $includeManagementMetrics;

                return $this->summary;
            }
        };
    }

    /**
     * @return AbsenceRequestsDashboardProviderInterface&object{lastIncludeManagementMetrics: bool}
     */
    private function createSpyAbsenceRequestsProvider(AbsenceRequestsDashboardSummary $summary): AbsenceRequestsDashboardProviderInterface
    {
        return new class($summary) implements AbsenceRequestsDashboardProviderInterface {
            public bool $lastIncludeManagementMetrics = false;

            public function __construct(private readonly AbsenceRequestsDashboardSummary $summary)
            {
            }

            public function summarizeForFacility(
                FacilityId $facilityId,
                ?StaffId $forEmployeeStaffId,
                bool $includeManagementMetrics,
            ): AbsenceRequestsDashboardSummary {
                $this->lastIncludeManagementMetrics = $includeManagementMetrics;

                return $this->summary;
            }
        };
    }

    /**
     * @return ShiftChangeDashboardProviderInterface&object{lastIncludeManagementMetrics: bool, lastAllowedAreaIds: list<AreaId>}
     */
    private function createSpyShiftChangeProvider(ShiftChangeDashboardSummary $summary): ShiftChangeDashboardProviderInterface
    {
        return new class($summary) implements ShiftChangeDashboardProviderInterface {
            public bool $lastIncludeManagementMetrics = false;

            /** @var list<AreaId> */
            public array $lastAllowedAreaIds = [];

            public function __construct(private readonly ShiftChangeDashboardSummary $summary)
            {
            }

            public function summarizeForFacility(
                FacilityId $facilityId,
                ?StaffId $forEmployeeStaffId,
                array $allowedAreaIds,
                bool $includeManagementMetrics,
            ): ShiftChangeDashboardSummary {
                $this->lastIncludeManagementMetrics = $includeManagementMetrics;
                $this->lastAllowedAreaIds = $allowedAreaIds;

                return $this->summary;
            }
        };
    }
}
