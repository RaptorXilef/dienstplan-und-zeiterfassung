<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\LeadApproverManagerInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\RoleDefaultPermissions;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Security\DoctrineLeadApprovalPolicy;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use PHPUnit\Framework\TestCase;

final class DoctrineLeadApprovalPolicyTest extends TestCase
{
    public function testStandaloneFacilityAlwaysDisablesLeadApprovalAndConfiguration(): void
    {
        $facilityId = FacilityId::fromString('00000000-0000-7000-8000-000000000101');
        $summary = new FacilitySummary(
            id: $facilityId,
            name: 'Standalone Kita',
            type: FacilityType::Kita,
            planningYear: 2026,
            carrierId: null,
            leadApprovalRequired: true, // even if true in DTO, standalone invariant forces false
        );

        $policy = $this->createPolicy([$summary], [], []);
        $admin = $this->createActor(UserRole::Admin);

        self::assertFalse($policy->isLeadApprovalRequiredForFacility($facilityId));
        self::assertFalse($policy->canConfigureFacilityLeadApproval($admin, $facilityId));
        self::assertFalse($policy->canActorApproveFacilityLeadRequest($admin, $facilityId));
    }

    public function testAuthorizationSemanticsForApproversPeersAndEmergencyAdmin(): void
    {
        $carrierId = CarrierId::fromString('00000000-0000-7000-8000-000000000201');
        $otherCarrierId = CarrierId::fromString('00000000-0000-7000-8000-000000000202');
        $facilityId = FacilityId::fromString('00000000-0000-7000-8000-000000000102');
        $leadStaffId = StaffId::fromString('00000000-0000-7000-8000-000000000301');
        $employeeStaffId = StaffId::fromString('00000000-0000-7000-8000-000000000302');

        $assignedRlId = UserId::fromString('00000000-0000-7000-8000-000000000401');
        $assignedCarrierId = UserId::fromString('00000000-0000-7000-8000-000000000402');
        $unassignedCarrierId = UserId::fromString('00000000-0000-7000-8000-000000000403');
        $unassignedRlId = UserId::fromString('00000000-0000-7000-8000-000000000404');
        $leadUserId = UserId::fromString('00000000-0000-7000-8000-000000000405');

        $leadUser = new UserEntity(
            id: $leadUserId,
            email: 'lead@example.test',
            displayName: 'Leitung Eins',
            passwordHash: 'hash',
            role: UserRole::Leitung,
            facilityId: $facilityId,
            linkedStaffId: $leadStaffId,
        );

        $summary = new FacilitySummary(
            id: $facilityId,
            name: 'Kita Traeger',
            type: FacilityType::Kita,
            planningYear: 2026,
            carrierId: $carrierId,
            leadApprovalRequired: true,
        );

        $policy = $this->createPolicy(
            facilities: [$summary],
            users: [$leadUser],
            activeApproversByFacility: [
                $facilityId->toString() => [
                    ['id' => $assignedRlId->toString(), 'displayName' => 'RL Assigned', 'roleValue' => UserRole::RegionalLead->value, 'roleLabel' => 'Regionalleitung'],
                    ['id' => $assignedCarrierId->toString(), 'displayName' => 'Carrier Assigned', 'roleValue' => UserRole::Carrier->value, 'roleLabel' => 'Traeger'],
                ],
            ],
            regionalAssignedByUser: [$assignedRlId->toString() => [$facilityId]],
        );

        self::assertTrue($policy->isLeadApprovalRequiredForFacility($facilityId));
        self::assertTrue($policy->requiresLeadApprovalForStaff($facilityId, $leadStaffId));
        self::assertFalse($policy->requiresLeadApprovalForStaff($facilityId, $employeeStaffId));
        self::assertFalse($policy->isEmergencyFallbackActive($facilityId));

        // Approval rights
        self::assertTrue($policy->canActorApproveFacilityLeadRequest($this->createActor(UserRole::RegionalLead, $assignedRlId, carrierId: $carrierId), $facilityId));
        self::assertTrue($policy->canActorApproveFacilityLeadRequest($this->createActor(UserRole::Carrier, $assignedCarrierId, carrierId: $carrierId), $facilityId));
        self::assertTrue($policy->canActorApproveFacilityLeadRequest($this->createActor(UserRole::Admin), $facilityId));
        self::assertTrue($policy->canActorApproveFacilityLeadRequest($this->createActor(UserRole::SuperAdmin), $facilityId));

        // Strictly denied for self/peer Leitung, Planer, Mitarbeiter, unassigned Carrier & unassigned RegionalLead
        self::assertFalse($policy->canActorApproveFacilityLeadRequest($this->createActor(UserRole::Leitung, $leadUserId, facilityId: $facilityId, linkedStaffId: $leadStaffId), $facilityId));
        self::assertFalse($policy->canActorApproveFacilityLeadRequest($this->createActor(UserRole::Leitung, facilityId: $facilityId), $facilityId));
        self::assertFalse($policy->canActorApproveFacilityLeadRequest($this->createActor(UserRole::Planer, facilityId: $facilityId), $facilityId));
        self::assertFalse($policy->canActorApproveFacilityLeadRequest($this->createActor(UserRole::Mitarbeiter, facilityId: $facilityId), $facilityId));
        self::assertFalse($policy->canActorApproveFacilityLeadRequest($this->createActor(UserRole::Carrier, $unassignedCarrierId, carrierId: $carrierId), $facilityId));
        self::assertFalse($policy->canActorApproveFacilityLeadRequest($this->createActor(UserRole::RegionalLead, $unassignedRlId, carrierId: $carrierId), $facilityId));

        // Configuration rights
        self::assertTrue($policy->canConfigureFacilityLeadApproval($this->createActor(UserRole::Carrier, $assignedCarrierId, carrierId: $carrierId), $facilityId));
        self::assertTrue($policy->canConfigureFacilityLeadApproval($this->createActor(UserRole::RegionalLead, $assignedRlId, carrierId: $carrierId), $facilityId));
        self::assertTrue($policy->canConfigureFacilityLeadApproval($this->createActor(UserRole::Admin), $facilityId));
        self::assertTrue($policy->canConfigureFacilityLeadApproval($this->createActor(UserRole::SuperAdmin), $facilityId));
        self::assertFalse($policy->canConfigureFacilityLeadApproval($this->createActor(UserRole::Carrier, carrierId: $otherCarrierId), $facilityId));
        self::assertFalse($policy->canConfigureFacilityLeadApproval($this->createActor(UserRole::RegionalLead, $unassignedRlId, carrierId: $carrierId), $facilityId));
        self::assertFalse($policy->canConfigureFacilityLeadApproval($this->createActor(UserRole::Leitung, $leadUserId, facilityId: $facilityId), $facilityId));
        self::assertFalse($policy->canConfigureFacilityLeadApproval($this->createActor(UserRole::Planer, facilityId: $facilityId), $facilityId));
        self::assertFalse($policy->canConfigureFacilityLeadApproval($this->createActor(UserRole::Mitarbeiter, facilityId: $facilityId), $facilityId));
    }

    public function testEmergencyFallbackActiveWhenZeroActiveApproversRemain(): void
    {
        $carrierId = CarrierId::fromString('00000000-0000-7000-8000-000000000203');
        $facilityId = FacilityId::fromString('00000000-0000-7000-8000-000000000103');
        $adminUser = new UserEntity(
            id: UserId::fromString('00000000-0000-7000-8000-000000000499'),
            email: 'admin@example.test',
            displayName: 'Sys Admin',
            passwordHash: 'hash',
            role: UserRole::Admin,
        );

        $summary = new FacilitySummary(
            id: $facilityId,
            name: 'Kita Fallback',
            type: FacilityType::Kita,
            planningYear: 2026,
            carrierId: $carrierId,
            leadApprovalRequired: true,
        );

        $policy = $this->createPolicy(
            facilities: [$summary],
            users: [$adminUser],
            activeApproversByFacility: [$facilityId->toString() => []],
        );

        self::assertTrue($policy->isEmergencyFallbackActive($facilityId));
        self::assertSame([$adminUser->getId()->toString()], array_map(
            static fn (UserId $id): string => $id->toString(),
            $policy->emergencyFallbackAdminUserIds(),
        ));
    }

    public function testRequestScopedMemoizationAvoidsRepeatedQueriesAndClearsOnReset(): void
    {
        $carrierId = CarrierId::fromString('00000000-0000-7000-8000-000000000250');
        $facilityId = FacilityId::fromString('00000000-0000-7000-8000-000000000150');
        $leadStaffId = StaffId::fromString('00000000-0000-7000-8000-000000000350');
        $otherStaffId1 = StaffId::fromString('00000000-0000-7000-8000-000000000351');
        $otherStaffId2 = StaffId::fromString('00000000-0000-7000-8000-000000000352');
        $approverId = UserId::fromString('00000000-0000-7000-8000-000000000450');

        $leadUser = new UserEntity(
            id: UserId::fromString('00000000-0000-7000-8000-000000000451'),
            email: 'lead-memo@example.test',
            displayName: 'Leitung Memo',
            passwordHash: 'hash',
            role: UserRole::Leitung,
            facilityId: $facilityId,
            linkedStaffId: $leadStaffId,
        );

        $facilityDir = new class($facilityId, $carrierId) implements FacilityDirectoryInterface {
            public int $findSummaryByIdCalls = 0;
            public bool $leadApprovalRequired = true;

            public function __construct(
                private readonly FacilityId $facilityId,
                private readonly CarrierId $carrierId,
            ) {
            }

            public function findSummaryById(FacilityId $facilityId): ?FacilitySummary
            {
                ++$this->findSummaryByIdCalls;
                if (!$facilityId->equals($this->facilityId)) {
                    return null;
                }

                return new FacilitySummary(
                    id: $this->facilityId,
                    name: 'Kita Memo',
                    type: FacilityType::Kita,
                    planningYear: 2026,
                    carrierId: $this->carrierId,
                    leadApprovalRequired: $this->leadApprovalRequired,
                );
            }

            public function findByKioskCode(string $code): ?FacilitySummary
            {
                return null;
            }

            public function findAllSummaries(): array
            {
                return [];
            }

            public function findSummariesByCarrierId(CarrierId $carrierId): array
            {
                return [];
            }

            public function findAreasByFacilityId(FacilityId $facilityId): array
            {
                return [];
            }
        };

        $userRepo = new class([$leadUser]) implements UserRepositoryInterface {
            public int $findByFacilityIdCalls = 0;

            /** @param list<UserEntity> $users */
            public function __construct(private readonly array $users)
            {
            }

            public function findById(UserId $id): ?UserEntity
            {
                return null;
            }

            public function findByEmail(string $email): ?UserEntity
            {
                return null;
            }

            public function findByPendingEmailTokenHash(string $tokenHash): ?UserEntity
            {
                return null;
            }

            public function findActiveByPendingEmail(string $email, \DateTimeImmutable $now): ?UserEntity
            {
                return null;
            }

            public function findByFacilityId(FacilityId $facilityId): array
            {
                ++$this->findByFacilityIdCalls;

                return $this->users;
            }

            public function findByFacilityIds(array $facilityIds): array
            {
                return [];
            }

            public function findByFacilityAndLinkedStaffIds(FacilityId $facilityId, array $staffIds): array
            {
                return [];
            }

            public function findByCarrierId(CarrierId $carrierId): array
            {
                return [];
            }

            public function findAllOrdered(): array
            {
                return $this->users;
            }

            public function findAllWithEncryptedTotpSecret(): array
            {
                return [];
            }

            public function countActiveSuperAdmins(): int
            {
                return 1;
            }

            public function clearPermissionGroup(string $permissionGroupId): void
            {
            }

            public function save(UserEntity $user): void
            {
            }

            public function delete(UserEntity $user): void
            {
            }
        };

        $manager = new class($facilityId, $approverId) implements LeadApproverManagerInterface {
            public int $findActiveApproverSummariesCalls = 0;

            public function __construct(
                private readonly FacilityId $facilityId,
                private readonly UserId $approverId,
            ) {
            }

            public function findPersistedApproverUserIds(FacilityId $facilityId): array
            {
                return [];
            }

            public function findEligibleApproverCandidates(FacilityId $facilityId): array
            {
                return [];
            }

            public function findActiveApproverSummaries(FacilityId $facilityId): array
            {
                ++$this->findActiveApproverSummariesCalls;

                return $facilityId->equals($this->facilityId)
                    ? [['id' => $this->approverId->toString(), 'displayName' => 'Carrier Approver', 'roleValue' => UserRole::Carrier->value, 'roleLabel' => 'Traeger']]
                    : [];
            }

            public function findActiveApproverFacilityIdsForUser(UserId $userId, array $facilityIds): array
            {
                return [];
            }

            public function replaceApprovers(FacilityId $facilityId, array $userIds): void
            {
            }

            public function clearForFacility(FacilityId $facilityId): int
            {
                return 0;
            }

            public function clearForUser(UserId $userId): int
            {
                return 0;
            }

            public function clearForUserExceptFacilities(UserId $userId, array $retainedFacilityIds): int
            {
                return 0;
            }
        };

        $policy = new DoctrineLeadApprovalPolicy($facilityDir, $userRepo, $manager);
        $approverActor = $this->createActor(UserRole::Carrier, $approverId, carrierId: $carrierId);

        // Multiple calls across different staff members & approver checks hit each backend ONCE (O(1))
        self::assertTrue($policy->requiresLeadApprovalForStaff($facilityId, $leadStaffId));
        self::assertFalse($policy->requiresLeadApprovalForStaff($facilityId, $otherStaffId1));
        self::assertFalse($policy->requiresLeadApprovalForStaff($facilityId, $otherStaffId2));
        self::assertTrue($policy->canActorApproveFacilityLeadRequest($approverActor, $facilityId));
        self::assertTrue($policy->canActorApproveFacilityLeadRequest($approverActor, $facilityId));
        self::assertFalse($policy->isEmergencyFallbackActive($facilityId));

        self::assertSame(1, $facilityDir->findSummaryByIdCalls);
        self::assertSame(1, $userRepo->findByFacilityIdCalls);
        self::assertSame(1, $manager->findActiveApproverSummariesCalls);

        // Mutating underlying state is still cached until reset() is called
        $facilityDir->leadApprovalRequired = false;
        self::assertTrue($policy->isLeadApprovalRequiredForFacility($facilityId));
        self::assertSame(1, $facilityDir->findSummaryByIdCalls);

        // ResetInterface::reset() clears all request-scoped caches cleanly
        $policy->reset();
        self::assertFalse($policy->isLeadApprovalRequiredForFacility($facilityId));
        self::assertSame(2, $facilityDir->findSummaryByIdCalls);
    }

    /**
     * @param list<FacilitySummary>                                                                             $facilities
     * @param list<UserEntity>                                                                                  $users
     * @param array<string, list<array{id: string, displayName: string, roleValue: string, roleLabel: string}>> $activeApproversByFacility
     * @param array<string, list<FacilityId>>                                                                   $regionalAssignedByUser
     */
    private function createPolicy(
        array $facilities,
        array $users,
        array $activeApproversByFacility,
        array $regionalAssignedByUser = [],
    ): DoctrineLeadApprovalPolicy {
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
                return [];
            }

            public function findAreasByFacilityId(FacilityId $facilityId): array
            {
                return [];
            }
        };

        $userRepo = new readonly class($users) implements UserRepositoryInterface {
            /** @param list<UserEntity> $users */
            public function __construct(private array $users)
            {
            }

            public function findById(UserId $id): ?UserEntity
            {
                foreach ($this->users as $u) {
                    if ($u->getId()->equals($id)) {
                        return $u;
                    }
                }

                return null;
            }

            public function findByEmail(string $email): ?UserEntity
            {
                return null;
            }

            public function findByPendingEmailTokenHash(string $tokenHash): ?UserEntity
            {
                return null;
            }

            public function findActiveByPendingEmail(string $email, \DateTimeImmutable $now): ?UserEntity
            {
                return null;
            }

            public function findByFacilityId(FacilityId $facilityId): array
            {
                return array_values(array_filter(
                    $this->users,
                    static fn (UserEntity $u): bool => $u->getFacilityId()?->equals($facilityId) === true,
                ));
            }

            public function findByFacilityIds(array $facilityIds): array
            {
                return [];
            }

            public function findByFacilityAndLinkedStaffIds(FacilityId $facilityId, array $staffIds): array
            {
                return [];
            }

            public function findByCarrierId(CarrierId $carrierId): array
            {
                return [];
            }

            public function findAllOrdered(): array
            {
                return $this->users;
            }

            public function findAllWithEncryptedTotpSecret(): array
            {
                return [];
            }

            public function countActiveSuperAdmins(): int
            {
                return 1;
            }

            public function clearPermissionGroup(string $permissionGroupId): void
            {
            }

            public function save(UserEntity $user): void
            {
            }

            public function delete(UserEntity $user): void
            {
            }
        };

        $manager = new readonly class($activeApproversByFacility) implements LeadApproverManagerInterface {
            /** @param array<string, list<array{id: string, displayName: string, roleValue: string, roleLabel: string}>> $active */
            public function __construct(private array $active)
            {
            }

            public function findPersistedApproverUserIds(FacilityId $facilityId): array
            {
                return [];
            }

            public function findEligibleApproverCandidates(FacilityId $facilityId): array
            {
                return [];
            }

            public function findActiveApproverSummaries(FacilityId $facilityId): array
            {
                return $this->active[$facilityId->toString()] ?? [];
            }

            public function findActiveApproverFacilityIdsForUser(UserId $userId, array $facilityIds): array
            {
                $matched = [];
                foreach ($facilityIds as $facilityId) {
                    $fid = $facilityId->toString();
                    foreach ($this->active[$fid] ?? [] as $summary) {
                        if ($summary['id'] === $userId->toString()) {
                            $matched[] = $fid;
                            break;
                        }
                    }
                }

                return $matched;
            }

            public function replaceApprovers(FacilityId $facilityId, array $userIds): void
            {
            }

            public function clearForFacility(FacilityId $facilityId): int
            {
                return 0;
            }

            public function clearForUser(UserId $userId): int
            {
                return 0;
            }

            public function clearForUserExceptFacilities(UserId $userId, array $retainedFacilityIds): int
            {
                return 0;
            }
        };

        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-06-15 10:00:00', new \DateTimeZone('UTC'));
            }

            public function today(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-06-15 00:00:00', new \DateTimeZone('UTC'));
            }
        };

        $regionalLookup = new readonly class($regionalAssignedByUser) implements RegionalLeadScopeLookupInterface {
            /** @param array<string, list<FacilityId>> $assignedByUser */
            public function __construct(private array $assignedByUser)
            {
            }

            public function findAssignedFacilityIds(UserId $userId): array
            {
                return $this->assignedByUser[$userId->toString()] ?? [];
            }

            public function isFacilityAssigned(UserId $userId, FacilityId $facilityId): bool
            {
                foreach ($this->findAssignedFacilityIds($userId) as $assigned) {
                    if ($assigned->equals($facilityId)) {
                        return true;
                    }
                }

                return false;
            }

            public function findAssignedFacilityIdsByUserIds(array $userIds): array
            {
                $out = [];
                foreach ($userIds as $userId) {
                    $out[$userId->toString()] = $this->findAssignedFacilityIds($userId);
                }

                return $out;
            }
        };

        return new DoctrineLeadApprovalPolicy($facilityDir, $userRepo, $manager, $clock, $regionalLookup);
    }

    private function createActor(
        UserRole $role,
        ?UserId $userId = null,
        ?FacilityId $facilityId = null,
        ?CarrierId $carrierId = null,
        ?StaffId $linkedStaffId = null,
    ): AuthenticatedActorInterface {
        $resolvedUserId = $userId ?? UserId::fromString('00000000-0000-7000-8000-000000000999');
        $perms = RoleDefaultPermissions::forRole($role);

        return new readonly class($resolvedUserId, $role, $facilityId, $carrierId, $linkedStaffId, $perms) implements AuthenticatedActorInterface {
            /** @param list<Permission> $perms */
            public function __construct(
                private UserId $userId,
                private UserRole $role,
                private ?FacilityId $facilityId,
                private ?CarrierId $carrierId,
                private ?StaffId $linkedStaffId,
                private array $perms,
            ) {
            }

            public function getActorUserId(): UserId
            {
                return $this->userId;
            }

            public function getEmail(): string
            {
                return 'actor@example.test';
            }

            public function getDisplayName(): string
            {
                return 'Actor';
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
                return $this->carrierId;
            }

            public function getLinkedStaffId(): ?StaffId
            {
                return $this->linkedStaffId;
            }

            public function getAllowedAreaIds(): array
            {
                return [];
            }

            public function effectivePermissions(): array
            {
                return $this->perms;
            }

            public function hasEffectivePermission(Permission $permission): bool
            {
                return in_array($permission, $this->perms, true);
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
                return in_array($this->role, [UserRole::Admin, UserRole::SuperAdmin], true);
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
