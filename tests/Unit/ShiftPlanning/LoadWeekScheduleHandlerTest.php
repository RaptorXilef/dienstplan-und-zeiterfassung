<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning;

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
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Application\LoadWeekSchedule\LoadWeekScheduleHandler;
use App\ShiftPlanning\Application\LoadWeekSchedule\LoadWeekScheduleQuery;
use PHPUnit\Framework\TestCase;

final class LoadWeekScheduleHandlerTest extends TestCase
{
    public function testRollingCalculationsCarryOverAcrossMultipleWeeks(): void
    {
        $facilityId = FacilityId::fromString('01955c60-0000-7000-8000-000000000001');
        $areaA = AreaId::fromString('01955c60-0000-7000-8000-000000000011');
        $staffId = StaffId::fromString('01955c60-0000-7000-8000-000000000101');

        $facility = $this->createFacilitySummary($facilityId);
        $areas = [new FacilityAreaSummary($areaA, $facilityId, 'EG / Krippe', 0)];

        $staff = new StaffMemberRecord(
            id: $staffId,
            displayName: 'Alex Muster',
            personnelNumber: 'MA-001',
            areaId: $areaA,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 2.0,
            overtimeCarryoverMinutes: 60, // +01:00
            azvDays: 3.0,
            regenerationDays: 2.0,
            sortOrder: 0,
            isActive: true,
        );

        // KW 1: Mon-Fri 08:00-16:30 (8:00 net each after 30m ArbZG break = 40:00, except Mon 08:00-17:30 = 9:00 net -> +1:00 delta)
        // Wait: 08:00-17:30 is 9h30m gross -> >9h -> 45m break -> 8h45m net (+45m vs 8h)
        // Let's use Mon 08:00-17:00 (9h gross -> 30m break = 8h30m net -> +30m delta), Tue-Thu 08:00-16:30 (8h net), Fri "Urlaub" (8h net, -1.0 leave)
        $kw1 = new WeekScheduleRecord(
            weekNumber: 1,
            facilityDayNotices: [],
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $staffId,
                    days: [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 0)),
                        2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                        3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                        4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                        5 => new DayEntryRecord(5, dayNote: 'Urlaub'),
                    ],
                ),
            ],
        );

        // KW 2: Mon "Krank", Tue "Kindkrank", Wed "AZV", Thu "RT", Fri 08:00-16:30 (all 8h net -> 0 delta)
        $kw2 = new WeekScheduleRecord(
            weekNumber: 2,
            facilityDayNotices: [],
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $staffId,
                    days: [
                        1 => new DayEntryRecord(1, dayNote: 'Krank'),
                        2 => new DayEntryRecord(2, dayNote: 'Krank Kind'),
                        3 => new DayEntryRecord(3, dayNote: 'AZV'),
                        4 => new DayEntryRecord(4, dayNote: 'RT'),
                        5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
                    ],
                ),
            ],
        );

        // KW 3: Mon "Krank mit Attest", Tue "Karenztag", Wed "BU", Thu 08:00-16:30, Fri 08:00-17:00 (+30m delta)
        $kw3 = new WeekScheduleRecord(
            weekNumber: 3,
            facilityDayNotices: [],
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $staffId,
                    days: [
                        1 => new DayEntryRecord(1, dayNote: 'Krank mit Attest'),
                        2 => new DayEntryRecord(2, dayNote: 'Karenztag'),
                        3 => new DayEntryRecord(3, dayNote: 'BU'),
                        4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                        5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 17, 0)),
                    ],
                ),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            areas: $areas,
            staffMembers: [$staff],
            weeks: [$kw1, $kw2, $kw3],
        );

        $handler = new LoadWeekScheduleHandler(
            $this->createFacilityDirectory($facility, $areas),
            $this->createWorkspaceRepository($snapshot),
        );

        $leitung = $this->createActor(UserRole::Leitung, $facilityId);
        $viewKw3 = $handler->handle(new LoadWeekScheduleQuery($facilityId, 2026, 3, $leitung, null, 6));

        self::assertTrue($viewKw3->workspaceLoaded);
        self::assertSame(6, $viewKw3->detailLevel);
        self::assertCount(1, $viewKw3->rows);

        $row = $viewKw3->rows[0];
        // Start +60m + KW1 (+30m) + KW2 (0m) + KW3 (+30m) = +120m (+02:00)
        self::assertSame(120, $row->overtimeBalanceMinutes);
        self::assertSame('+02:00', $row->overtimeBalanceFormatted);
        // Leave: 30 + 2 - 1 = 31.0; AZV: 3 - 1 = 2.0; RT: 2 - 1 = 1.0
        self::assertSame(31.0, $row->remainingLeaveDays);
        self::assertSame(2.0, $row->remainingAzvDays);
        self::assertSame(1.0, $row->remainingRegenerationDays);
        // Annual counters accumulated across KW 1..3
        self::assertNotNull($row->annualCounters);
        self::assertSame(1, $row->annualCounters->bildungsurlaub);
        self::assertSame(1, $row->annualCounters->krank);
        self::assertSame(1, $row->annualCounters->kindkrank);
        self::assertSame(1, $row->annualCounters->krankMitAttest);
        self::assertSame(1, $row->annualCounters->karenztag);
    }

    public function testRoleBasedPrivacyAndDetailLevelClamping(): void
    {
        $facilityId = FacilityId::fromString('01955c60-0000-7000-8000-000000000002');
        $areaA = AreaId::fromString('01955c60-0000-7000-8000-000000000021');
        $areaB = AreaId::fromString('01955c60-0000-7000-8000-000000000022');
        $staffOwnId = StaffId::fromString('01955c60-0000-7000-8000-000000000201');
        $staffOtherId = StaffId::fromString('01955c60-0000-7000-8000-000000000202');

        $facility = $this->createFacilitySummary($facilityId);
        $areas = [
            new FacilityAreaSummary($areaA, $facilityId, 'Etage A', 0),
            new FacilityAreaSummary($areaB, $facilityId, 'Etage B', 1),
        ];

        $staffOwn = new StaffMemberRecord(
            id: $staffOwnId,
            displayName: 'Samira Eigene',
            personnelNumber: null,
            areaId: $areaA,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 120,
            azvDays: 2.0,
            regenerationDays: 2.0,
            sortOrder: 0,
            isActive: true,
        );

        $staffOther = new StaffMemberRecord(
            id: $staffOtherId,
            displayName: 'Timo Kollege',
            personnelNumber: null,
            areaId: $areaB,
            isMinor: true,
            weeklyWorkDays: 5,
            weeklyHours: 38.0,
            annualLeaveDays: 28.0,
            carryoverLeaveDays: 4.5,
            overtimeCarryoverMinutes: 450,
            azvDays: 1.5,
            regenerationDays: 1.0,
            sortOrder: 1,
            isActive: true,
        );

        $kw1 = (new WeekScheduleRecord(
            weekNumber: 1,
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $staffOwnId,
                    days: [
                        1 => new DayEntryRecord(1, dayNote: 'Krank mit Attest'),
                        2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                    ],
                ),
                new EmployeeWeekRecord(
                    staffId: $staffOtherId,
                    days: [
                        1 => new DayEntryRecord(1, dayNote: 'Krank mit Attest'),
                        2 => new DayEntryRecord(2, dayNote: 'Fehlt unentschuldigt'),
                        3 => new DayEntryRecord(3, dayNote: 'Fortbildung'),
                        4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 0), manualOvertimeCorrectionDecimal: 1.5),
                    ],
                ),
            ],
        ))->markPublished(new \DateTimeImmutable('2026-01-01 08:00:00', new \DateTimeZone('UTC')));

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            areas: $areas,
            staffMembers: [$staffOwn, $staffOther],
            weeks: [$kw1],
        );

        $handler = new LoadWeekScheduleHandler(
            $this->createFacilityDirectory($facility, $areas),
            $this->createWorkspaceRepository($snapshot),
        );

        // 1. ROLE_MITARBEITER requests detail level 6 -> clamped to 1
        $mitarbeiter = $this->createActor(UserRole::Mitarbeiter, $facilityId, $staffOwnId);
        $maView = $handler->handle(new LoadWeekScheduleQuery($facilityId, 2026, 1, $mitarbeiter, null, 6));

        self::assertSame(1, $maView->detailLevel);
        self::assertSame(1, $maView->maxDetailLevel);
        self::assertFalse($maView->canEditAny);
        self::assertCount(2, $maView->rows);

        $ownRow = $maView->rows[0];
        $otherRow = $maView->rows[1];

        // Own row: unmasked note + own balances visible
        self::assertTrue($ownRow->isOwnRow);
        self::assertFalse($ownRow->canEdit);
        self::assertSame('Krank mit Attest', $ownRow->days[1]->dayNote);
        self::assertSame(30, $ownRow->days[2]->totalBreakMinutes);
        self::assertNotNull($ownRow->overtimeBalanceMinutes);
        self::assertSame(30.0, $ownRow->remainingLeaveDays);

        // Foreign row: all absence notes uniformly masked to "Abwesend" (prevents S1-03 side-channel), colorHex null, balances strictly null
        self::assertFalse($otherRow->isOwnRow);
        self::assertFalse($otherRow->canEdit);
        self::assertSame('Abwesend', $otherRow->days[1]->dayNote);
        self::assertNull($otherRow->days[1]->colorHex);
        self::assertSame('Abwesend', $otherRow->days[2]->dayNote);
        self::assertSame('Abwesend', $otherRow->days[3]->dayNote);
        self::assertNull($otherRow->days[3]->colorHex);
        self::assertSame('08:00', $otherRow->days[4]->block1?->start);
        self::assertSame('16:00', $otherRow->days[4]->block1->end);
        self::assertNull($otherRow->days[4]->totalBreakMinutes);
        self::assertNull($otherRow->days[4]->netMinutes);
        self::assertNull($otherRow->days[4]->manualOvertimeCorrectionDecimal);
        self::assertNull($otherRow->overtimeBalanceMinutes);
        self::assertNull($otherRow->remainingLeaveDays);
        self::assertNull($otherRow->remainingAzvDays);
        self::assertNull($otherRow->remainingRegenerationDays);
        self::assertNull($otherRow->annualCounters);

        // 2. ROLE_PLANER restricted to Area A requests detail level 6 -> clamped to 3
        $planer = $this->createActor(UserRole::Planer, $facilityId, null, [$areaA]);
        $planerView = $handler->handle(new LoadWeekScheduleQuery($facilityId, 2026, 1, $planer, null, 6));

        self::assertSame(3, $planerView->detailLevel);
        self::assertSame(3, $planerView->maxDetailLevel);
        self::assertFalse($planerView->canEditFacilityNotices);
        self::assertTrue($planerView->rows[0]->canEdit); // Area A
        self::assertFalse($planerView->rows[1]->canEdit); // Area B
        // Planer sees planning metrics, NOT sensitive HR balances
        self::assertNotNull($planerView->rows[0]->weeklyActualMinutes);
        self::assertNull($planerView->rows[0]->overtimeBalanceMinutes);
        self::assertNull($planerView->rows[0]->remainingLeaveDays);
        self::assertNull($planerView->rows[0]->annualCounters);

        // 3. Area filter restricts rows to Area B only
        $filteredView = $handler->handle(new LoadWeekScheduleQuery($facilityId, 2026, 1, $this->createActor(UserRole::Leitung, $facilityId), $areaB, 6));
        self::assertCount(1, $filteredView->rows);
        self::assertSame($staffOtherId->toString(), $filteredView->rows[0]->staffId);
    }

    public function testUnloadedWorkspaceReturnsCleanUnloadedState(): void
    {
        $facilityId = FacilityId::fromString('01955c60-0000-7000-8000-000000000003');
        $facility = $this->createFacilitySummary($facilityId);

        $handler = new LoadWeekScheduleHandler(
            $this->createFacilityDirectory($facility, []),
            $this->createWorkspaceRepository(null),
        );

        $view = $handler->handle(new LoadWeekScheduleQuery($facilityId, 2026, 1, $this->createActor(UserRole::Leitung, $facilityId)));

        self::assertFalse($view->workspaceLoaded);
        self::assertSame([], $view->rows);
    }

    private function createFacilitySummary(
        FacilityId $facilityId,
    ): FacilitySummary {
        return new FacilitySummary(
            id: $facilityId,
            name: 'Kita Test',
            type: FacilityType::Kita,
            planningYear: 2026,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            defaultViewDetailLevel: 3,
            keywordColorGroups: [
                ['key' => 'sickness', 'label' => 'Krankheit', 'color' => '#fee2e2', 'keywords' => ['K', 'KK', 'KA', 'KO']],
                ['key' => 'vacation', 'label' => 'Urlaub', 'color' => '#dcfce7', 'keywords' => ['U', 'AZV', 'RT']],
            ],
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
                return $this->facility->carrierId !== null && $this->facility->carrierId->equals($carrierId) ? [$this->facility] : [];
            }

            public function findAreasByFacilityId(FacilityId $facilityId): array
            {
                return $this->facility->id->equals($facilityId) ? $this->areas : [];
            }
        };
    }

    private function createWorkspaceRepository(?WorkspaceSnapshot $snapshot): PlanningWorkspaceRepositoryInterface
    {
        return new readonly class($snapshot) implements PlanningWorkspaceRepositoryInterface {
            public function __construct(
                private ?WorkspaceSnapshot $snapshot,
            ) {
            }

            public function load(FacilityId $facilityId, int $planningYear): ?WorkspaceSnapshot
            {
                return $this->snapshot;
            }

            public function save(WorkspaceSnapshot $snapshot): void
            {
            }

            public function delete(FacilityId $facilityId, int $planningYear): void
            {
            }

            public function hasWorkspace(FacilityId $facilityId, int $planningYear): bool
            {
                return $this->snapshot !== null;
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
            /**
             * @param list<AreaId> $allowedAreaIds
             */
            public function __construct(
                private UserRole $role,
                private FacilityId $facilityId,
                private ?StaffId $linkedStaffId,
                private array $allowedAreaIds,
            ) {
            }

            public function getActorUserId(): UserId
            {
                return UserId::fromString('01955c60-0000-7000-8000-000000009999');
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
