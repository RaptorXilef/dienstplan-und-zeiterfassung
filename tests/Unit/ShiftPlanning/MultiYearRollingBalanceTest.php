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
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Application\LoadWeekSchedule\LoadWeekScheduleHandler;
use App\ShiftPlanning\Application\LoadWeekSchedule\LoadWeekScheduleQuery;
use PHPUnit\Framework\TestCase;

final class MultiYearRollingBalanceTest extends TestCase
{
    public function testCrossYearIsoWeekNavigationHandles52And53WeekYearsAccurately(): void
    {
        // 2025 has 52 ISO weeks: KW 52/2025 -> KW 01/2026 and back
        $kw52_2025 = new IsoWeek(2025, 52);
        self::assertSame(52, IsoWeek::weeksInYear(2025));
        self::assertSame('2026-W01', $kw52_2025->next()->format());
        self::assertSame('2025-W52', (new IsoWeek(2026, 1))->previous()->format());

        // 2026 has 53 ISO weeks: KW 52/2026 -> KW 53/2026 -> KW 01/2027 and back
        $kw52_2026 = new IsoWeek(2026, 52);
        self::assertSame(53, IsoWeek::weeksInYear(2026));
        self::assertSame('2026-W53', $kw52_2026->next()->format());
        self::assertSame('2027-W01', $kw52_2026->next()->next()->format());
        self::assertSame('2026-W53', (new IsoWeek(2027, 1))->previous()->format());
    }

    public function testRollingBalancesCarryAcrossDecemberIntoJanuaryInsideKitaJahrWithoutResetting(): void
    {
        $facilityId = FacilityId::fromString('019c12a0-0000-7000-8000-000000000001');
        $staffId = StaffId::fromString('019c12a0-0000-7000-8000-000000000101');

        $facility = new FacilitySummary(
            id: $facilityId,
            name: 'Kita Jahrgang',
            type: FacilityType::Kita,
            planningYear: 2026,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            annualSummaryCutoffDate: AnnualCutoffDate::kitaYear(), // 31.07. => 01.08. - 31.07.
        );

        $staff = new StaffMemberRecord(
            id: $staffId,
            displayName: 'Maja KitaJahr',
            personnelNumber: 'KJ-1',
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 2.0, // start leave = 32.0
            overtimeCarryoverMinutes: 60, // start overtime = +01:00
            azvDays: 2.0,
            regenerationDays: 2.0,
            sortOrder: 0,
            isActive: true,
        );

        // KW 52/2025 (Dec 2025, inside Kita-Jahr 2025/2026): Mon +30m overtime, Tue Urlaub (-1.0), Wed AZV (-1.0), Thu RT (-1.0), Fri Krank (+1 K)
        $snapshot2025 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2025,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            staffMembers: [$staff],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 52,
                    employeeRows: [
                        new EmployeeWeekRecord($staffId, [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 0)), // 8h30 net (+30m)
                            2 => new DayEntryRecord(2, dayNote: 'Urlaub'), // -1.0 leave
                            3 => new DayEntryRecord(3, dayNote: 'AZV'), // -1.0 AZV
                            4 => new DayEntryRecord(4, dayNote: 'RT'), // -1.0 RT
                            5 => new DayEntryRecord(5, dayNote: 'K'), // +1 K
                        ]),
                    ],
                ),
            ],
        );

        // KW 01/2026 (Jan 2026, STILL inside Kita-Jahr 2025/2026): Mon +30m overtime, Tue-Fri 8h net
        // KW 32/2026 (Aug 2026, FIRST week of Kita-Jahr 2026/2027): Mon +30m overtime, Tue-Fri 8h net
        $snapshot2026 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            staffMembers: [$staff],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 1,
                    employeeRows: [
                        new EmployeeWeekRecord($staffId, [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 0)), // +30m
                            2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                            3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                            4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                            5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
                        ]),
                    ],
                ),
                new WeekScheduleRecord(
                    weekNumber: 32,
                    employeeRows: [
                        new EmployeeWeekRecord($staffId, [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 0)), // +30m
                            2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                            3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                            4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                            5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
                        ]),
                    ],
                ),
            ],
        );

        $repo = $this->createMultiYearRepo([
            2025 => $snapshot2025,
            2026 => $snapshot2026,
        ]);

        $handler = new LoadWeekScheduleHandler(
            facilityDirectory: $this->createDirectory($facility),
            workspaceRepository: $repo,
            workspaceCatalog: $repo,
        );

        $leitung = $this->createLeitung($facilityId);

        // View KW 01/2026: MUST include KW 52/2025 rolling changes without resetting at Jan 1!
        $viewKw01_2026 = $handler->handle(new LoadWeekScheduleQuery($facilityId, 2026, 1, $leitung, null, 6));
        self::assertTrue($viewKw01_2026->workspaceLoaded);
        self::assertSame('2025/2026 (01.08.2025 - 31.07.2026)', $viewKw01_2026->activePeriodLabel);
        self::assertCount(1, $viewKw01_2026->rows);

        $rowJan = $viewKw01_2026->rows[0];
        // Start +60m + KW52/2025 (+30m) + KW01/2026 (+30m) = +120m (+02:00)
        self::assertSame(120, $rowJan->overtimeBalanceMinutes);
        self::assertSame('+02:00', $rowJan->overtimeBalanceFormatted);
        self::assertSame(31.0, $rowJan->remainingLeaveDays);
        self::assertSame(1.0, $rowJan->remainingAzvDays);
        self::assertSame(1.0, $rowJan->remainingRegenerationDays);
        self::assertNotNull($rowJan->annualCounters);
        self::assertSame(1, $rowJan->annualCounters->krank);

        // View KW 32/2026 (Aug 2026 = start of new Kita-Jahr 2026/2027): starts new period cleanly!
        $viewKw32_2026 = $handler->handle(new LoadWeekScheduleQuery($facilityId, 2026, 32, $leitung, null, 6));
        self::assertSame('2026/2027 (01.08.2026 - 31.07.2027)', $viewKw32_2026->activePeriodLabel);
        $rowAug = $viewKw32_2026->rows[0];
        // New period starts fresh from 2026/2027 opening (+60m from fallback staff) + KW32 (+30m) = +90m; K counter resets to 0
        self::assertSame(90, $rowAug->overtimeBalanceMinutes);
        self::assertSame(32.0, $rowAug->remainingLeaveDays);
        self::assertNotNull($rowAug->annualCounters);
        self::assertSame(0, $rowAug->annualCounters->krank);
    }

    public function testNavigatingIntoFutureYearCarriesForwardRosterWithoutSettingChange(): void
    {
        $facilityId = FacilityId::fromString('019c12a0-0000-7000-8000-000000000002');
        $staffId = StaffId::fromString('019c12a0-0000-7000-8000-000000000201');

        $facility = new FacilitySummary(
            id: $facilityId,
            name: 'Kita Fortlaufend',
            type: FacilityType::Kita,
            planningYear: 2026,
        );

        $snapshot2026 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Nora Nahtlos',
                    personnelNumber: 'N-1',
                    areaId: null,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 39.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 4.0,
                    overtimeCarryoverMinutes: 120,
                    azvDays: 2.0,
                    regenerationDays: 1.0,
                    sortOrder: 0,
                    isActive: true,
                ),
            ],
        );

        // 2027 has an empty DB snapshot (zero staff rows persisted yet)
        $empty2027 = WorkspaceSnapshot::emptyForFacility($facility, [], 2027);
        $repo = $this->createMultiYearRepo([
            2026 => $snapshot2026,
            2027 => $empty2027,
        ]);

        $handler = new LoadWeekScheduleHandler(
            facilityDirectory: $this->createDirectory($facility),
            workspaceRepository: $repo,
            workspaceCatalog: $repo,
        );

        $view2027 = $handler->handle(new LoadWeekScheduleQuery($facilityId, 2027, 1, $this->createLeitung($facilityId), null, 6));
        self::assertTrue($view2027->workspaceLoaded);
        self::assertSame(2027, $view2027->year);
        self::assertSame(2026, $view2027->previousYear);
        self::assertSame(53, $view2027->previousWeek);
        self::assertCount(1, $view2027->rows);
        self::assertSame('Nora Nahtlos', $view2027->rows[0]->displayName);
        // Bootstrapped into a new calendar year before rollover -> carryover balances start at 0
        self::assertSame(0, $view2027->rows[0]->overtimeBalanceMinutes);
        self::assertSame(30.0, $view2027->rows[0]->remainingLeaveDays);
    }

    private function createDirectory(FacilitySummary $facility): FacilityDirectoryInterface
    {
        return new readonly class($facility) implements FacilityDirectoryInterface {
            public function __construct(private FacilitySummary $facility)
            {
            }

            public function findSummaryById(FacilityId $facilityId): ?FacilitySummary
            {
                return $this->facility->id->equals($facilityId) ? $this->facility : null;
            }

            public function findByKioskCode(string $code): ?FacilitySummary
            {
                return null;
            }

            public function findAllSummaries(): array
            {
                return [$this->facility];
            }

            public function findSummariesByCarrierId(CarrierId $carrierId): array
            {
                return [];
            }

            /** @return list<FacilityAreaSummary> */
            public function findAreasByFacilityId(FacilityId $facilityId): array
            {
                return [];
            }
        };
    }

    /**
     * @param array<int, WorkspaceSnapshot> $snapshotsByYear
     */
    private function createMultiYearRepo(array $snapshotsByYear): PlanningWorkspaceRepositoryInterface&MultiYearWorkspaceCatalogInterface
    {
        return new class($snapshotsByYear) implements PlanningWorkspaceRepositoryInterface, MultiYearWorkspaceCatalogInterface {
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

            public function listAvailableYears(FacilityId $facilityId): array
            {
                $years = [];
                foreach ($this->snapshots as $year => $snapshot) {
                    if ($snapshot->staffMembers !== [] || $snapshot->weeks !== []) {
                        $years[] = $year;
                    }
                }
                sort($years);

                return $years;
            }

            public function hasPersistedData(FacilityId $facilityId, int $planningYear): bool
            {
                $snapshot = $this->snapshots[$planningYear] ?? null;

                return $snapshot !== null && ($snapshot->staffMembers !== [] || $snapshot->weeks !== []);
            }
        };
    }

    private function createLeitung(FacilityId $facilityId): AuthenticatedActorInterface
    {
        return new readonly class($facilityId) implements AuthenticatedActorInterface {
            public function __construct(private FacilityId $facilityId)
            {
            }

            public function getActorUserId(): UserId
            {
                return UserId::fromString('019c12a0-0000-7000-8000-000000009999');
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
