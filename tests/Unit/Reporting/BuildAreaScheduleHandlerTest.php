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
use App\Reporting\Application\AreaSchedule\BuildAreaScheduleHandler;
use App\Reporting\Application\AreaSchedule\BuildAreaScheduleQuery;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use PHPUnit\Framework\TestCase;

final class BuildAreaScheduleHandlerTest extends TestCase
{
    public function testAreaGroupingCoverageCalculationAndSensitiveMaskingForMitarbeiter(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000010');
        $areaEg = AreaId::fromString('0195b6a0-0000-7000-8000-000000000020');
        $areaOg = AreaId::fromString('0195b6a0-0000-7000-8000-000000000021');

        $staff1 = StaffId::fromString('0195b6a0-0000-7000-8000-000000000101');
        $staff2 = StaffId::fromString('0195b6a0-0000-7000-8000-000000000102');
        $staff3 = StaffId::fromString('0195b6a0-0000-7000-8000-000000000103');

        $areas = [
            new FacilityAreaSummary($areaEg, $facilityId, 'EG / Krippe', 0),
            new FacilityAreaSummary($areaOg, $facilityId, 'OG / Elementar', 1),
        ];

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Bereiche',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: $areas,
            staffMembers: [
                $this->createStaff($staff1, 'Anna Frueh', $areaEg, 0),
                $this->createStaff($staff2, 'Berta Spaet', $areaEg, 1),
                $this->createStaff($staff3, 'Chris Springer', null, 2),
            ],
            weeks: [
                (new WeekScheduleRecord(
                    weekNumber: 2,
                    facilityDayNotices: [5 => 'Konzeptionstag'],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staff1,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 15, 13, 0)),
                                2 => new DayEntryRecord(2, dayNote: 'KA'), // sensitive sick note
                            ],
                        ),
                        new EmployeeWeekRecord(
                            staffId: $staff2,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 0, 12, 0), new ShiftBlockRecord(13, 30, 17, 15)),
                                2 => new DayEntryRecord(2, dayNote: 'U'), // non-sensitive vacation
                            ],
                        ),
                        new EmployeeWeekRecord(
                            staffId: $staff3,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0)),
                            ],
                        ),
                    ],
                ))->markPublished(new \DateTimeImmutable('2026-01-01 08:00:00', new \DateTimeZone('UTC'))),
            ],
        );

        $handler = new BuildAreaScheduleHandler(
            $this->createDirectory($facilityId, $areas),
            $this->createRepo($snapshot),
        );

        // 1. Leitung sees full notes (including "Krank mit Attest") and all groups including "Ohne Bereich"
        $leitungView = $handler->handle(new BuildAreaScheduleQuery(
            $facilityId,
            2026,
            2,
            null,
            $this->createActor(UserRole::Leitung, $facilityId),
        ));

        self::assertFalse($leitungView->isPublicMaskedView);
        self::assertCount(3, $leitungView->areaGroups);
        self::assertSame('EG / Krippe', $leitungView->areaGroups[0]->areaName);
        self::assertSame('OG / Elementar', $leitungView->areaGroups[1]->areaName);
        self::assertSame('Ohne Bereich', $leitungView->areaGroups[2]->areaName);

        // EG Mon coverage: 2 on duty, earliest 07:15, latest 17:15
        $egMonCov = $leitungView->areaGroups[0]->dailyCoverage[1];
        self::assertSame(2, $egMonCov->staffOnDutyCount);
        self::assertSame('07:15', $egMonCov->earliestArrival);
        self::assertSame('17:15', $egMonCov->latestDeparture);

        // EG Tue coverage: 0 on duty
        $egTueCov = $leitungView->areaGroups[0]->dailyCoverage[2];
        self::assertSame(0, $egTueCov->staffOnDutyCount);
        self::assertNull($egTueCov->earliestArrival);
        self::assertNull($egTueCov->latestDeparture);

        // Leitung sees expanded "Krank mit Attest" on Tue for staff1
        self::assertSame('Krank mit Attest', $leitungView->areaGroups[0]->staffEntries[0]->days[2]->displayNote);

        // 2. Mitarbeiter (linked to staff2) gets public masked view: staff1's KA -> "Abwesend", own U -> "Urlaub"
        $mitarbeiterView = $handler->handle(new BuildAreaScheduleQuery(
            $facilityId,
            2026,
            2,
            null,
            $this->createActor(UserRole::Mitarbeiter, $facilityId, $staff2),
        ));

        self::assertTrue($mitarbeiterView->isPublicMaskedView);
        self::assertSame('Abwesend', $mitarbeiterView->areaGroups[0]->staffEntries[0]->days[2]->displayNote);
        self::assertSame('Urlaub', $mitarbeiterView->areaGroups[0]->staffEntries[1]->days[2]->displayNote);

        // 3. Planer restricted to areaEg sees only areaEg and gets 403 when filtering areaOg
        $planer = $this->createActor(UserRole::Planer, $facilityId, null, [$areaEg]);
        $planerView = $handler->handle(new BuildAreaScheduleQuery($facilityId, 2026, 2, null, $planer));
        self::assertCount(1, $planerView->areaGroups);
        self::assertSame('EG / Krippe', $planerView->areaGroups[0]->areaName);

        $this->expectException(ReportingAccessDeniedException::class);
        $handler->handle(new BuildAreaScheduleQuery($facilityId, 2026, 2, $areaOg, $planer));
    }

    private function createStaff(StaffId $id, string $name, ?AreaId $areaId, int $sortOrder): StaffMemberRecord
    {
        return new StaffMemberRecord(
            id: $id,
            displayName: $name,
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: $sortOrder,
            isActive: true,
        );
    }

    /**
     * @param list<FacilityAreaSummary> $areas
     */
    private function createDirectory(FacilityId $facilityId, array $areas): FacilityDirectoryInterface
    {
        $summary = new FacilitySummary($facilityId, 'Kita Bereiche', FacilityType::Kita, 2026);

        return new readonly class($summary, $areas) implements FacilityDirectoryInterface {
            /** @param list<FacilityAreaSummary> $areas */
            public function __construct(private FacilitySummary $summary, private array $areas)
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
                return $this->summary->id->equals($facilityId) ? $this->areas : [];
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
                return true;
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
                return UserId::fromString('0195b6a0-0000-7000-8000-000000009998');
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
