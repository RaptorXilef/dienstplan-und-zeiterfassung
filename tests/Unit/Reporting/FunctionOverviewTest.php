<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reporting;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\CarrierSummary;
use App\Contracts\Facility\CustomKitaRoleDefinition;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Identity\StaffAvatarEntry;
use App\Contracts\Identity\StaffAvatarLookupInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\RoleDefaultPermissions;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\InactivePeriodRecord;
use App\Contracts\Workspace\InactivePeriodType;
use App\Contracts\Workspace\KitaAdditionalRole;
use App\Contracts\Workspace\KitaRoleAssignmentRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\FunctionOverview\BuildFunctionOverviewHandler;
use App\Reporting\Application\FunctionOverview\BuildFunctionOverviewQuery;
use App\Reporting\Application\FunctionOverview\FunctionOverviewScope;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use PHPUnit\Framework\TestCase;

final class FunctionOverviewTest extends TestCase
{
    public function testGroupsActiveStaffFiltersByFunctionShowsExpiryAndRespectsPhotoPrivacy(): void
    {
        $carrierId = CarrierId::fromString('019b4000-0000-7000-8000-000000000001');
        $facilityId = FacilityId::fromString('019b4000-0000-7000-8000-000000000011');
        $areaA = AreaId::fromString('019b4000-0000-7000-8000-000000000021');

        $staffActive1 = new StaffMemberRecord(
            id: StaffId::fromString('019b4000-0000-7000-8000-000000000101'),
            displayName: 'Zoe Zentrum',
            personnelNumber: 'P-101',
            areaId: $areaA,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
            kitaRoles: [
                new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer, '2026-06-01'),
                KitaRoleAssignmentRecord::custom('sprachfachkraft', 'Sprachfachkraft', '2026-07-15'),
            ],
            remoteWorkAllowed: true,
            isKeyHolder: true,
        );

        $staffActive2 = new StaffMemberRecord(
            id: StaffId::fromString('019b4000-0000-7000-8000-000000000102'),
            displayName: 'Anna Ahorn',
            personnelNumber: 'P-102',
            areaId: $areaA,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 30.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 1,
            isActive: true,
            kitaRoles: [
                new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer, '2026-06-30'),
            ],
        );

        $staffInactiveFlag = new StaffMemberRecord(
            id: StaffId::fromString('019b4000-0000-7000-8000-000000000103'),
            displayName: 'Inaktiv Person',
            personnelNumber: 'P-103',
            areaId: $areaA,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 2,
            isActive: false,
            kitaRoles: [new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer)],
        );

        $staffExited = new StaffMemberRecord(
            id: StaffId::fromString('019b4000-0000-7000-8000-000000000104'),
            displayName: 'Ausgetreten Person',
            personnelNumber: 'P-104',
            areaId: $areaA,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 3,
            isActive: true,
            exitDate: '2026-06-10',
            kitaRoles: [new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer)],
        );

        $staffFutureEntry = new StaffMemberRecord(
            id: StaffId::fromString('019b4000-0000-7000-8000-000000000105'),
            displayName: 'Zukunft Person',
            personnelNumber: 'P-105',
            areaId: $areaA,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 4,
            isActive: true,
            entryDate: '2026-07-01',
            kitaRoles: [new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer)],
        );

        $staffOnLeavePeriod = new StaffMemberRecord(
            id: StaffId::fromString('019b4000-0000-7000-8000-000000000106'),
            displayName: 'Ruhend Person',
            personnelNumber: 'P-106',
            areaId: $areaA,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 5,
            isActive: true,
            inactivePeriods: [new InactivePeriodRecord(InactivePeriodType::Elternzeit, '2026-05-01', '2026-08-31')],
            kitaRoles: [new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer)],
        );

        $facility = new FacilitySummary(
            id: $facilityId,
            name: 'Kita Muster',
            type: FacilityType::Kita,
            planningYear: 2026,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            carrierId: $carrierId,
            customKitaRoles: [new CustomKitaRoleDefinition('sprachfachkraft', 'Sprachfachkraft')],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Muster',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                $staffActive1,
                $staffActive2,
                $staffInactiveFlag,
                $staffExited,
                $staffFutureEntry,
                $staffOnLeavePeriod,
            ],
            customKitaRoles: $facility->customKitaRoles,
        );

        $avatarLookup = new class($staffActive1->id->toString()) implements StaffAvatarLookupInterface {
            public int $calls = 0;

            public function __construct(private readonly string $staffIdWithAvatar)
            {
            }

            public function findByFacilityIds(array $facilityIds, bool $includeDataUri = false): array
            {
                ++$this->calls;

                return [
                    $this->staffIdWithAvatar => new StaffAvatarEntry(
                        userId: '019b4000-0000-7000-8000-000000000999',
                        avatarUrl: '/account/avatar/019b4000-0000-7000-8000-000000000999',
                        dataUri: $includeDataUri ? 'data:image/png;base64,AAA' : null,
                    ),
                ];
            }
        };

        $handler = $this->createHandler(
            facilities: [$facility],
            snapshots: [$facilityId->toString() => $snapshot],
            today: new \DateTimeImmutable('2026-06-15 10:00:00', new \DateTimeZone('UTC')),
            avatarLookup: $avatarLookup,
        );

        $actor = $this->makeActor(UserRole::Leitung, facilityId: $facilityId);

        // 1. Default query (no filter submitted, showPhotos=false)
        $defaultView = $handler->handle(new BuildFunctionOverviewQuery(
            scope: FunctionOverviewScope::Facility,
            actor: $actor,
            facilityId: $facilityId,
        ));

        self::assertSame(0, $avatarLookup->calls, 'Avatars must not be fetched when showPhotos=false.');
        self::assertFalse($defaultView->showsFacilityColumn);
        self::assertFalse($defaultView->showPhotos);
        self::assertCount(8, $defaultView->availableFunctions); // 5 built-in + 2 flags + 1 custom

        $groupsByCode = [];
        foreach ($defaultView->groups as $group) {
            $groupsByCode[$group->code] = $group;
        }

        self::assertArrayHasKey('ersthelfer', $groupsByCode);
        self::assertArrayHasKey('sprachfachkraft', $groupsByCode);
        self::assertArrayHasKey(BuildFunctionOverviewHandler::CODE_FLAG_HOMEOFFICE, $groupsByCode);
        self::assertArrayHasKey(BuildFunctionOverviewHandler::CODE_FLAG_KEY_HOLDER, $groupsByCode);

        $ersthelferMembers = $groupsByCode['ersthelfer']->members;
        self::assertCount(2, $ersthelferMembers, 'Inactive, exited, future-entry, and resting staff must be excluded.');
        self::assertSame('Anna Ahorn', $ersthelferMembers[0]->displayName);
        self::assertSame('AA', $ersthelferMembers[0]->initials);
        self::assertSame('30.06.2026', $ersthelferMembers[0]->validUntilGerman);
        self::assertFalse($ersthelferMembers[0]->isExpired);
        self::assertTrue($ersthelferMembers[0]->isExpiringSoon);
        self::assertNull($ersthelferMembers[0]->avatarUrl);

        self::assertSame('Zoe Zentrum', $ersthelferMembers[1]->displayName);
        self::assertSame('ZZ', $ersthelferMembers[1]->initials);
        self::assertSame('01.06.2026', $ersthelferMembers[1]->validUntilGerman);
        self::assertTrue($ersthelferMembers[1]->isExpired);
        self::assertFalse($ersthelferMembers[1]->isExpiringSoon);
        self::assertNull($ersthelferMembers[1]->avatarUrl);

        // 2. Explicit empty filter submission shows 0 groups
        $emptyView = $handler->handle(new BuildFunctionOverviewQuery(
            scope: FunctionOverviewScope::Facility,
            actor: $actor,
            facilityId: $facilityId,
            requestedFunctionCodes: [],
            filterSubmitted: true,
        ));
        self::assertSame([], $emptyView->groups);
        self::assertSame(0, $emptyView->totalMatchedAssignments);

        // 3. Explicit subset with showPhotos=true and includeAvatarDataUris=true
        $photoView = $handler->handle(new BuildFunctionOverviewQuery(
            scope: FunctionOverviewScope::Facility,
            actor: $actor,
            facilityId: $facilityId,
            requestedFunctionCodes: ['ersthelfer'],
            filterSubmitted: true,
            showPhotos: true,
            includeAvatarDataUris: true,
        ));
        self::assertSame(1, $avatarLookup->calls);
        self::assertCount(1, $photoView->groups);
        self::assertNull($photoView->groups[0]->members[0]->avatarUrl);
        self::assertNull($photoView->groups[0]->members[0]->avatarDataUri);
        self::assertSame('/account/avatar/019b4000-0000-7000-8000-000000000999', $photoView->groups[0]->members[1]->avatarUrl);
        self::assertSame('data:image/png;base64,AAA', $photoView->groups[0]->members[1]->avatarDataUri);
    }

    public function testAreaScopedPlanerSeesOnlyStaffInAllowedAreas(): void
    {
        $facilityId = FacilityId::fromString('019b4000-0000-7000-8000-000000000012');
        $areaAllowed = AreaId::fromString('019b4000-0000-7000-8000-000000000031');
        $areaOther = AreaId::fromString('019b4000-0000-7000-8000-000000000032');

        $facility = new FacilitySummary(
            id: $facilityId,
            name: 'Kita Bereich',
            type: FacilityType::Kita,
            planningYear: 2026,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Bereich',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord(
                    id: StaffId::fromString('019b4000-0000-7000-8000-000000000201'),
                    displayName: 'Krippe Kraft',
                    personnelNumber: 'K-1',
                    areaId: $areaAllowed,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 39.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                    kitaRoles: [new KitaRoleAssignmentRecord(KitaAdditionalRole::Brandschutzhelfer)],
                ),
                new StaffMemberRecord(
                    id: StaffId::fromString('019b4000-0000-7000-8000-000000000202'),
                    displayName: 'Elementar Kraft',
                    personnelNumber: 'E-1',
                    areaId: $areaOther,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 39.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 1,
                    isActive: true,
                    kitaRoles: [new KitaRoleAssignmentRecord(KitaAdditionalRole::Brandschutzhelfer)],
                ),
            ],
        );

        $handler = $this->createHandler(
            facilities: [$facility],
            snapshots: [$facilityId->toString() => $snapshot],
            today: new \DateTimeImmutable('2026-06-15 10:00:00', new \DateTimeZone('UTC')),
        );

        $planer = $this->makeActor(UserRole::Planer, facilityId: $facilityId, allowedAreaIds: [$areaAllowed]);

        $view = $handler->handle(new BuildFunctionOverviewQuery(
            scope: FunctionOverviewScope::Facility,
            actor: $planer,
            facilityId: $facilityId,
            requestedFunctionCodes: ['brandschutzhelfer'],
            filterSubmitted: true,
        ));

        self::assertTrue($view->isPlanerAreaScoped);
        self::assertCount(1, $view->groups);
        self::assertCount(1, $view->groups[0]->members);
        self::assertSame('Krippe Kraft', $view->groups[0]->members[0]->displayName);
    }

    public function testComputeInitialsHandlesMultiWordAndSingleWordNames(): void
    {
        self::assertSame('MM', BuildFunctionOverviewHandler::computeInitials('Mara Muster'));
        self::assertSame('AM', BuildFunctionOverviewHandler::computeInitials('Anna Maria Meier'));
        self::assertSame('AD', BuildFunctionOverviewHandler::computeInitials('Admin'));
        self::assertSame('?', BuildFunctionOverviewHandler::computeInitials('   '));
    }

    /**
     * @param list<FacilitySummary>            $facilities
     * @param array<string, WorkspaceSnapshot> $snapshots
     */
    private function createHandler(
        array $facilities,
        array $snapshots,
        \DateTimeImmutable $today,
        ?StaffAvatarLookupInterface $avatarLookup = null,
    ): BuildFunctionOverviewHandler {
        $facilityDir = new readonly class($facilities) implements FacilityDirectoryInterface {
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
                return array_values(array_filter(
                    $this->facilities,
                    static fn (FacilitySummary $f): bool => $f->carrierId !== null && $f->carrierId->equals($carrierId),
                ));
            }

            public function findAreasByFacilityId(FacilityId $facilityId): array
            {
                return [];
            }
        };

        $carrierDir = new readonly class implements CarrierDirectoryInterface {
            public function findById(CarrierId $carrierId): CarrierSummary
            {
                return new CarrierSummary($carrierId, 'Test Traeger');
            }

            public function findAllSummaries(): array
            {
                return [];
            }
        };

        $workspaceRepo = new readonly class($snapshots) implements PlanningWorkspaceRepositoryInterface {
            /** @param array<string, WorkspaceSnapshot> $snapshots */
            public function __construct(private array $snapshots)
            {
            }

            public function load(FacilityId $facilityId, int $planningYear): ?WorkspaceSnapshot
            {
                return $this->snapshots[$facilityId->toString()] ?? null;
            }

            public function save(WorkspaceSnapshot $snapshot): void
            {
            }

            public function delete(FacilityId $facilityId, int $planningYear): void
            {
            }

            public function hasWorkspace(FacilityId $facilityId, int $planningYear): bool
            {
                return isset($this->snapshots[$facilityId->toString()]);
            }

            public function isDirty(FacilityId $facilityId, int $planningYear): bool
            {
                return false;
            }
        };

        $clock = new readonly class($today) implements ClockInterface {
            public function __construct(private \DateTimeImmutable $now)
            {
            }

            public function now(): \DateTimeImmutable
            {
                return $this->now;
            }

            public function today(): \DateTimeImmutable
            {
                return $this->now;
            }
        };

        $regionalLookup = new readonly class implements RegionalLeadScopeLookupInterface {
            public function findAssignedFacilityIds(UserId $userId): array
            {
                return [];
            }

            public function isFacilityAssigned(UserId $userId, FacilityId $facilityId): bool
            {
                return false;
            }

            public function findAssignedFacilityIdsByUserIds(array $userIds): array
            {
                return [];
            }
        };

        $avatars = $avatarLookup ?? new readonly class implements StaffAvatarLookupInterface {
            public function findByFacilityIds(array $facilityIds, bool $includeDataUri = false): array
            {
                return [];
            }
        };

        return new BuildFunctionOverviewHandler(
            facilityDirectory: $facilityDir,
            carrierDirectory: $carrierDir,
            workspaceRepository: $workspaceRepo,
            clock: $clock,
            accessPolicy: new ReportingAccessPolicy($regionalLookup),
            regionalLeadScopeLookup: $regionalLookup,
            staffAvatarLookup: $avatars,
        );
    }

    /**
     * @param list<AreaId> $allowedAreaIds
     */
    private function makeActor(
        UserRole $role,
        ?FacilityId $facilityId = null,
        ?CarrierId $carrierId = null,
        array $allowedAreaIds = [],
    ): AuthenticatedActorInterface {
        $permissions = RoleDefaultPermissions::forRole($role);

        return new readonly class($role, $permissions, $facilityId, $carrierId, $allowedAreaIds) implements AuthenticatedActorInterface {
            /**
             * @param list<Permission> $permissions
             * @param list<AreaId>     $allowedAreaIds
             */
            public function __construct(
                private UserRole $role,
                private array $permissions,
                private ?FacilityId $facilityId,
                private ?CarrierId $carrierId,
                private array $allowedAreaIds,
            ) {
            }

            public function getActorUserId(): UserId
            {
                return UserId::fromString('019b4000-0000-7000-8000-000000000500');
            }

            public function getEmail(): string
            {
                return 'actor@example.test';
            }

            public function getDisplayName(): string
            {
                return 'Actor Test';
            }

            public function getPrimaryRole(): UserRole
            {
                return $this->role;
            }

            public function highestRole(): UserRole
            {
                return $this->role;
            }

            public function isSuperAdmin(): bool
            {
                return $this->role === UserRole::SuperAdmin;
            }

            public function isSystemAdmin(): bool
            {
                return in_array($this->role, [UserRole::Admin, UserRole::SuperAdmin], true);
            }

            public function getFacilityId(): ?FacilityId
            {
                return $this->facilityId;
            }

            public function carrierId(): ?CarrierId
            {
                return $this->carrierId;
            }

            public function getLinkedStaffId(): ?StaffId
            {
                return null;
            }

            public function getAllowedAreaIds(): array
            {
                return $this->allowedAreaIds;
            }

            public function isActive(): bool
            {
                return true;
            }

            public function effectivePermissions(): array
            {
                return $this->permissions;
            }

            public function hasEffectivePermission(Permission $permission): bool
            {
                return in_array($permission, $this->permissions, true);
            }

            public function getPreferredStartPage(): StartPagePreference
            {
                return StartPagePreference::FacilityDashboard;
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
