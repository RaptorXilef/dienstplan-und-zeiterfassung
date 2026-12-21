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
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\AnnualSummary\BuildAnnualSummaryHandler;
use App\Reporting\Application\AnnualSummary\BuildAnnualSummaryQuery;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use PHPUnit\Framework\TestCase;

final class BuildAnnualSummaryHandlerTest extends TestCase
{
    public function testAggregatesFullYearBalancesRollingAccountsAndAllFiveAnnualCounters(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000030');
        $staffA = StaffId::fromString('0195b6a0-0000-7000-8000-000000000301');
        $staffB = StaffId::fromString('0195b6a0-0000-7000-8000-000000000302');

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Jahresbericht',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffA,
                    displayName: 'Clara Eins',
                    personnelNumber: 'E-1',
                    areaId: null,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 2.0,
                    overtimeCarryoverMinutes: 60, // +01:00
                    azvDays: 2.0,
                    regenerationDays: 2.0,
                    sortOrder: 0,
                    isActive: true,
                ),
                new StaffMemberRecord(
                    id: $staffB,
                    displayName: 'Dario Zwei',
                    personnelNumber: 'E-2',
                    areaId: null,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 28.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: -30, // -00:30
                    azvDays: 1.0,
                    regenerationDays: 1.0,
                    sortOrder: 1,
                    isActive: true,
                ),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 1,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffA,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 0)), // 8h30 net (+30m)
                                2 => new DayEntryRecord(2, dayNote: 'Urlaub'), // -1.0 leave
                                3 => new DayEntryRecord(3, dayNote: 'AZV 0,5', block1: new ShiftBlockRecord(8, 0, 12, 0)), // -0.5 AZV, 4h + 4h = 8h
                                4 => new DayEntryRecord(4, dayNote: 'RT'), // -1.0 RT
                                5 => new DayEntryRecord(5, dayNote: 'BU'), // +1 BU
                            ],
                        ),
                        new EmployeeWeekRecord(
                            staffId: $staffB,
                            days: [
                                1 => new DayEntryRecord(1, dayNote: 'K'), // +1 K
                                2 => new DayEntryRecord(2, dayNote: 'KK'), // +1 KK
                                3 => new DayEntryRecord(3, dayNote: 'KA'), // +1 KA
                                4 => new DayEntryRecord(4, dayNote: 'KO'), // +1 KO
                                5 => new DayEntryRecord(5, dayNote: 'Krank Kind'), // +1 KK (total 2 KK)
                            ],
                        ),
                    ],
                ),
            ],
        );

        $handler = new BuildAnnualSummaryHandler(
            $this->createDirectory($facilityId),
            $this->createRepo($snapshot),
        );

        $view = $handler->handle(new BuildAnnualSummaryQuery(
            $facilityId,
            2026,
            $this->createActor(UserRole::Leitung, $facilityId),
        ));

        self::assertTrue($view->workspaceLoaded);
        self::assertSame(2027, $view->targetRolloverYear);
        self::assertCount(2, $view->rows);

        $rowA = $view->rows[0];
        self::assertSame(60, $rowA->startOvertimeMinutes);
        self::assertSame(90, $rowA->endOvertimeMinutes);
        self::assertSame('+01:30', $rowA->endOvertimeFormatted);
        self::assertSame(32.0, $rowA->startLeaveDays);
        self::assertSame(31.0, $rowA->endLeaveDays);
        self::assertSame(2.0, $rowA->startAzvDays);
        self::assertSame(1.5, $rowA->endAzvDays);
        self::assertSame(2.0, $rowA->startRegenerationDays);
        self::assertSame(1.0, $rowA->endRegenerationDays);
        self::assertSame(1, $rowA->buCount);

        $rowB = $view->rows[1];
        self::assertSame(-30, $rowB->endOvertimeMinutes);
        self::assertSame(1, $rowB->kCount);
        self::assertSame(2, $rowB->kkCount);
        self::assertSame(1, $rowB->kaCount);
        self::assertSame(1, $rowB->koCount);

        // Totals row
        self::assertSame(2, $view->totals->staffCount);
        self::assertSame(60, $view->totals->totalEndOvertimeMinutes);
        self::assertSame('+01:00', $view->totals->totalEndOvertimeFormatted);
        self::assertSame(1, $view->totals->totalBuCount);
        self::assertSame(1, $view->totals->totalKCount);
        self::assertSame(2, $view->totals->totalKkCount);
        self::assertSame(1, $view->totals->totalKaCount);
        self::assertSame(1, $view->totals->totalKoCount);
    }

    public function testPlanerAndMitarbeiterAreDeniedAnnualSummary(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000031');
        $handler = new BuildAnnualSummaryHandler(
            $this->createDirectory($facilityId),
            $this->createRepo(null),
        );

        try {
            $handler->handle(new BuildAnnualSummaryQuery($facilityId, 2026, $this->createActor(UserRole::Planer, $facilityId)));
            self::fail('Expected Planer to be denied.');
        } catch (ReportingAccessDeniedException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(ReportingAccessDeniedException::class);
        $handler->handle(new BuildAnnualSummaryQuery($facilityId, 2026, $this->createActor(UserRole::Mitarbeiter, $facilityId)));
    }

    private function createDirectory(FacilityId $facilityId): FacilityDirectoryInterface
    {
        $summary = new FacilitySummary($facilityId, 'Kita Jahresbericht', FacilityType::Kita, 2026);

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

    private function createRepo(?WorkspaceSnapshot $snapshot): PlanningWorkspaceRepositoryInterface
    {
        return new readonly class($snapshot) implements PlanningWorkspaceRepositoryInterface {
            public function __construct(private ?WorkspaceSnapshot $snapshot)
            {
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

    private function createActor(UserRole $role, FacilityId $facilityId): AuthenticatedActorInterface
    {
        return new readonly class($role, $facilityId) implements AuthenticatedActorInterface {
            public function __construct(private UserRole $role, private FacilityId $facilityId)
            {
            }

            public function getActorUserId(): UserId
            {
                return UserId::fromString('0195b6a0-0000-7000-8000-000000009997');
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
