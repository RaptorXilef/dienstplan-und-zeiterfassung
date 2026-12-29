<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reporting;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityPlanningYearUpdaterInterface;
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
use App\Reporting\Application\YearRollover\ExecuteYearRolloverCommand;
use App\Reporting\Application\YearRollover\ExecuteYearRolloverHandler;
use App\Reporting\Application\YearRollover\YearRolloverOptions;
use App\Reporting\Application\YearRolloverConflictException;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use PHPUnit\Framework\TestCase;

final class ExecuteYearRolloverHandlerTest extends TestCase
{
    public function testCarriesOverEndingLeaveAndOvertimeExcludesInactiveAndResetsAzvRtByDefault(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000040');
        $activeId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000401');
        $inactiveId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000402');

        $sourceSnapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Jahreswechsel',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord(
                    id: $activeId,
                    displayName: 'Eva Aktiv',
                    personnelNumber: 'A-1',
                    areaId: null,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 2.0, // start leave = 32.0
                    overtimeCarryoverMinutes: 45,
                    azvDays: 2.0,
                    regenerationDays: 2.0,
                    sortOrder: 0,
                    isActive: true,
                ),
                new StaffMemberRecord(
                    id: $inactiveId,
                    displayName: 'Ina Inaktiv',
                    personnelNumber: 'A-2',
                    areaId: null,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 2.0,
                    regenerationDays: 1.0,
                    sortOrder: 1,
                    isActive: false,
                ),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 1,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $activeId,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 30)), // 9h gross, 30m break = 8h30m (+30m? Wait: 9h30m gross => >9h => 45m break => 8h45m = 525m vs 480m => +45m!)
                                2 => new DayEntryRecord(2, dayNote: 'Urlaub'), // -1.0 leave -> 31.0
                                3 => new DayEntryRecord(3, dayNote: 'Urlaub 0,5', block1: new ShiftBlockRecord(8, 0, 12, 0)), // -0.5 leave -> 30.5
                                4 => new DayEntryRecord(4, dayNote: 'AZV'), // -1.0 AZV -> 1.0 remaining
                                5 => new DayEntryRecord(5, dayNote: 'RT'), // -1.0 RT -> 1.0 remaining
                            ],
                        ),
                    ],
                ),
            ],
        );

        $repo = $this->createInMemoryRepo([2026 => $sourceSnapshot]);
        $updater = new class implements FacilityPlanningYearUpdaterInterface {
            public ?int $updatedYear = null;

            public function updatePlanningYear(FacilityId $facilityId, int $planningYear): void
            {
                $this->updatedYear = $planningYear;
            }
        };

        $handler = new ExecuteYearRolloverHandler(
            $this->createDirectory($facilityId),
            $repo,
            $updater,
        );

        $result = $handler->handle(new ExecuteYearRolloverCommand(
            facilityId: $facilityId,
            sourceYear: 2026,
            options: new YearRolloverOptions(
                includeInactiveStaff: false,
                carryOverLeave: true,
                carryOverOvertime: true,
                carryOverAzv: false,
                carryOverRegeneration: false,
                updateFacilityPlanningYear: true,
            ),
            actor: $this->createActor(UserRole::Leitung, $facilityId),
        ));

        self::assertSame(2027, $result->targetYear);
        self::assertSame(1, $result->transferredStaffCount);
        self::assertSame(1, $result->skippedInactiveCount);
        self::assertTrue($result->planningYearUpdated);
        self::assertSame(2027, $updater->updatedYear);

        $savedTarget = $repo->load($facilityId, 2027);
        self::assertNotNull($savedTarget);
        self::assertCount(1, $savedTarget->staffMembers);
        self::assertSame([], $savedTarget->weeks);

        $nextEva = $savedTarget->staffMembers[0];
        self::assertTrue($nextEva->id->equals($activeId));
        self::assertSame(30.0, $nextEva->annualLeaveDays);
        self::assertSame(30.5, $nextEva->carryoverLeaveDays);
        self::assertSame(90, $nextEva->overtimeCarryoverMinutes); // 45 start + 45 KW1 = 90
        self::assertSame(2.0, $nextEva->azvDays); // reset to contract default
        self::assertSame(2.0, $nextEva->regenerationDays); // reset to contract default

        // Running again without confirmOverwrite throws conflict exception
        try {
            $handler->handle(new ExecuteYearRolloverCommand(
                facilityId: $facilityId,
                sourceYear: 2026,
                options: new YearRolloverOptions(confirmOverwrite: false),
                actor: $this->createActor(UserRole::Leitung, $facilityId),
            ));
            self::fail('Expected YearRolloverConflictException when target year already has data.');
        } catch (YearRolloverConflictException) {
            self::addToAssertionCount(1);
        }

        // Running with confirmOverwrite=true, includeInactiveStaff=true, carryOverAzv=true, carryOverRegeneration=true, carryOverOvertime=false
        $overwriteResult = $handler->handle(new ExecuteYearRolloverCommand(
            facilityId: $facilityId,
            sourceYear: 2026,
            options: new YearRolloverOptions(
                includeInactiveStaff: true,
                carryOverLeave: false,
                carryOverOvertime: false,
                carryOverAzv: true,
                carryOverRegeneration: true,
                updateFacilityPlanningYear: false,
                confirmOverwrite: true,
            ),
            actor: $this->createActor(UserRole::Leitung, $facilityId),
        ));

        self::assertSame(2, $overwriteResult->transferredStaffCount);
        self::assertSame(0, $overwriteResult->skippedInactiveCount);
        $overwrittenEva = $overwriteResult->targetSnapshot->staffMembers[0];
        self::assertSame(0.0, $overwrittenEva->carryoverLeaveDays);
        self::assertSame(0, $overwrittenEva->overtimeCarryoverMinutes);
        self::assertSame(3.0, $overwrittenEva->azvDays); // 2.0 contract + 1.0 remaining AZV
        self::assertSame(3.0, $overwrittenEva->regenerationDays); // 2.0 contract + 1.0 remaining RT
    }

    private function createDirectory(FacilityId $facilityId): FacilityDirectoryInterface
    {
        $summary = new FacilitySummary($facilityId, 'Kita Jahreswechsel', FacilityType::Kita, 2026);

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

    private function createActor(UserRole $role, FacilityId $facilityId): AuthenticatedActorInterface
    {
        return new readonly class($role, $facilityId) implements AuthenticatedActorInterface {
            public function __construct(private UserRole $role, private FacilityId $facilityId)
            {
            }

            public function getActorUserId(): UserId
            {
                return UserId::fromString('0195b6a0-0000-7000-8000-000000009996');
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
                return null;
            }

            public function getAllowedAreaIds(): array
            {
                return [];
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
