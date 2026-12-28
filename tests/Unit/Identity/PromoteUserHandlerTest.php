<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\CarrierSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\LeadApproverManagerInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\RegionalLeadScopeManagerInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\PromoteUser\PromoteUserCommand;
use App\Identity\Application\PromoteUser\PromoteUserHandler;
use App\Identity\Domain\PrivilegeEscalationException;
use App\Identity\Domain\UserManagementPolicy;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\ThemePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use PHPUnit\Framework\TestCase;

final class PromoteUserHandlerTest extends TestCase
{
    public function testRegionalLeadPromotesEmployeeToLeitungPreservingMfaAndTheme(): void
    {
        $carrierId = CarrierId::fromString('00000000-0000-4000-8000-0000000000a1');
        $facA = new FacilitySummary(
            id: FacilityId::fromString('00000000-0000-4000-8000-000000000101'),
            name: 'Kita Nord',
            type: FacilityType::Kita,
            planningYear: 2026,
            carrierId: $carrierId,
        );
        $staffId = StaffId::fromString('00000000-0000-4000-8000-000000000501');
        $targetUserId = UserId::fromString('00000000-0000-4000-8000-000000000601');

        $targetUser = new UserEntity(
            id: $targetUserId,
            email: 'ma.nord@example.test',
            displayName: 'Erika Muster',
            passwordHash: 'hashed-pw-secret',
            role: UserRole::Planer,
            facilityId: $facA->id,
            linkedStaffId: $staffId,
            allowedAreaIds: [AreaId::fromString('00000000-0000-4000-8000-000000000701')],
            isFictionalEmail: true,
        );
        $targetUser->setThemePreference(ThemePreference::Dark);
        $targetUser->enableTotp('encrypted-totp-secret', ['hash1', 'hash2']);

        $scopeLookup = $this->createStub(RegionalLeadScopeLookupInterface::class);
        $scopeLookup->method('isFacilityAssigned')->willReturn(true);

        $userRepo = $this->createMock(UserRepositoryInterface::class);
        $userRepo->method('findById')->willReturn($targetUser);
        $userRepo->method('countActiveSuperAdmins')->willReturn(1);
        $userRepo->expects(self::once())->method('save')->with($targetUser);

        $facDir = $this->createStub(FacilityDirectoryInterface::class);
        $facDir->method('findSummaryById')->willReturn($facA);

        $carrierDir = $this->createStub(CarrierDirectoryInterface::class);

        $handler = $this->buildHandler($userRepo, $facDir, $carrierDir, $scopeLookup);

        $regionalActor = $this->actor(
            UserRole::RegionalLead,
            [Permission::AccountManageLeitung, Permission::AccountManageFacilityUsers],
            carrierId: $carrierId,
        );

        $promoted = $handler->handle(new PromoteUserCommand(
            targetUserId: $targetUserId,
            actor: $regionalActor,
            targetRole: UserRole::Leitung,
            targetFacilityId: $facA->id,
            staffLinkMode: PromoteUserCommand::STAFF_LINK_KEEP,
        ));

        self::assertSame(UserRole::Leitung, $promoted->highestRole());
        self::assertSame($facA->id->toString(), $promoted->getFacilityIdString());
        self::assertSame($staffId->toString(), $promoted->getLinkedStaffIdString());
        self::assertSame([], $promoted->getAllowedAreaIdStrings());
        self::assertSame('ma.nord@example.test', $promoted->getEmail());
        self::assertSame('hashed-pw-secret', $promoted->getPassword());
        self::assertTrue($promoted->isTotpEnabled());
        self::assertSame('encrypted-totp-secret', $promoted->getTotpSecretEncrypted());
        self::assertSame(ThemePreference::Dark, $promoted->getThemePreference());
        self::assertTrue($promoted->isFictionalEmail());
    }

    public function testRegionalLeadCannotPromoteToRegionalLead(): void
    {
        $carrierId = CarrierId::fromString('00000000-0000-4000-8000-0000000000a1');
        $facA = new FacilitySummary(
            id: FacilityId::fromString('00000000-0000-4000-8000-000000000101'),
            name: 'Kita Nord',
            type: FacilityType::Kita,
            planningYear: 2026,
            carrierId: $carrierId,
        );
        $targetUserId = UserId::fromString('00000000-0000-4000-8000-000000000602');
        $targetUser = new UserEntity(
            id: $targetUserId,
            email: 'leitung@example.test',
            displayName: 'Leitung Nord',
            passwordHash: 'pw',
            role: UserRole::Leitung,
            facilityId: $facA->id,
        );

        $scopeLookup = $this->createStub(RegionalLeadScopeLookupInterface::class);
        $scopeLookup->method('isFacilityAssigned')->willReturn(true);

        $userRepo = $this->createStub(UserRepositoryInterface::class);
        $userRepo->method('findById')->willReturn($targetUser);
        $facDir = $this->createStub(FacilityDirectoryInterface::class);
        $facDir->method('findSummaryById')->willReturn($facA);
        $carrierDir = $this->createStub(CarrierDirectoryInterface::class);

        $handler = $this->buildHandler($userRepo, $facDir, $carrierDir, $scopeLookup);
        $regionalActor = $this->actor(UserRole::RegionalLead, [Permission::AccountManageLeitung], carrierId: $carrierId);

        $this->expectException(PrivilegeEscalationException::class);
        $handler->handle(new PromoteUserCommand(
            targetUserId: $targetUserId,
            actor: $regionalActor,
            targetRole: UserRole::RegionalLead,
            targetCarrierId: $carrierId,
            regionalFacilityIds: [$facA->id],
        ));
    }

    public function testCarrierPromotesLeitungToRegionalLeadAndPreservesStaffLinkByDefault(): void
    {
        $carrierId = CarrierId::fromString('00000000-0000-4000-8000-0000000000a1');
        $facA = new FacilitySummary(
            id: FacilityId::fromString('00000000-0000-4000-8000-000000000101'),
            name: 'Kita Nord',
            type: FacilityType::Kita,
            planningYear: 2026,
            carrierId: $carrierId,
        );
        $facB = new FacilitySummary(
            id: FacilityId::fromString('00000000-0000-4000-8000-000000000102'),
            name: 'Hort Nord',
            type: FacilityType::Hort,
            planningYear: 2026,
            carrierId: $carrierId,
        );
        $linkedStaffId = StaffId::fromString('00000000-0000-4000-8000-000000000501');
        $targetUserId = UserId::fromString('00000000-0000-4000-8000-000000000603');
        $targetUser = new UserEntity(
            id: $targetUserId,
            email: 'leitung@example.test',
            displayName: 'Leitung Nord',
            passwordHash: 'pw-hash',
            role: UserRole::Leitung,
            facilityId: $facA->id,
            linkedStaffId: $linkedStaffId,
        );

        $userRepo = $this->createMock(UserRepositoryInterface::class);
        $userRepo->method('findById')->willReturn($targetUser);
        $userRepo->method('countActiveSuperAdmins')->willReturn(1);
        $userRepo->expects(self::once())->method('save');

        $facDir = $this->createStub(FacilityDirectoryInterface::class);
        $facDir->method('findSummaryById')->willReturnCallback(
            static fn (FacilityId $id): ?FacilitySummary => $id->equals($facA->id) ? $facA : ($id->equals($facB->id) ? $facB : null),
        );

        $carrierDir = $this->createStub(CarrierDirectoryInterface::class);
        $carrierDir->method('findById')->willReturn(new CarrierSummary($carrierId, 'Traeger Nord'));

        $regionalScopeManager = $this->createMock(RegionalLeadScopeManagerInterface::class);
        $regionalScopeManager->expects(self::once())
            ->method('replaceAssignedFacilities')
            ->with($targetUserId, [$facA->id, $facB->id]);

        $leadApproverManager = $this->createMock(LeadApproverManagerInterface::class);
        $leadApproverManager->expects(self::once())
            ->method('clearForUserExceptFacilities')
            ->with($targetUserId, [$facA->id, $facB->id]);

        $handler = $this->buildHandler($userRepo, $facDir, $carrierDir, null, $regionalScopeManager, $leadApproverManager);
        $carrierActor = $this->actor(UserRole::Carrier, [Permission::AccountManageLeitung], carrierId: $carrierId);

        $promoted = $handler->handle(new PromoteUserCommand(
            targetUserId: $targetUserId,
            actor: $carrierActor,
            targetRole: UserRole::RegionalLead,
            regionalFacilityIds: [$facA->id, $facB->id],
        ));

        self::assertSame(UserRole::RegionalLead, $promoted->highestRole());
        self::assertNull($promoted->getFacilityId());
        self::assertSame($linkedStaffId->toString(), $promoted->getLinkedStaffIdString());
        self::assertSame($carrierId->toString(), $promoted->getCarrierIdString());
        self::assertSame('pw-hash', $promoted->getPassword());
    }

    public function testLeitungIsAlwaysBlockedFromPromoting(): void
    {
        $carrierId = CarrierId::fromString('00000000-0000-4000-8000-0000000000a1');
        $facA = new FacilitySummary(
            id: FacilityId::fromString('00000000-0000-4000-8000-000000000101'),
            name: 'Kita Nord',
            type: FacilityType::Kita,
            planningYear: 2026,
            carrierId: $carrierId,
        );
        $targetUserId = UserId::fromString('00000000-0000-4000-8000-000000000604');
        $targetUser = new UserEntity(
            id: $targetUserId,
            email: 'ma@example.test',
            displayName: 'Mitarbeiter',
            passwordHash: 'pw',
            role: UserRole::Mitarbeiter,
            facilityId: $facA->id,
        );

        $userRepo = $this->createStub(UserRepositoryInterface::class);
        $userRepo->method('findById')->willReturn($targetUser);
        $facDir = $this->createStub(FacilityDirectoryInterface::class);
        $facDir->method('findSummaryById')->willReturn($facA);
        $carrierDir = $this->createStub(CarrierDirectoryInterface::class);

        $handler = $this->buildHandler($userRepo, $facDir, $carrierDir);
        $leitungActor = $this->actor(UserRole::Leitung, [Permission::AccountManageFacilityUsers], facilityId: $facA->id);

        self::assertSame([], $handler->promotableTargetRolesFor($leitungActor, $targetUser, $facA));

        $this->expectException(PrivilegeEscalationException::class);
        $handler->handle(new PromoteUserCommand(
            targetUserId: $targetUserId,
            actor: $leitungActor,
            targetRole: UserRole::Leitung,
            targetFacilityId: $facA->id,
        ));
    }

    private function buildHandler(
        UserRepositoryInterface $userRepo,
        FacilityDirectoryInterface $facDir,
        CarrierDirectoryInterface $carrierDir,
        ?RegionalLeadScopeLookupInterface $scopeLookup = null,
        ?RegionalLeadScopeManagerInterface $regionalScopeManager = null,
        ?LeadApproverManagerInterface $leadApproverManager = null,
    ): PromoteUserHandler {
        $auditRepo = $this->createStub(SecurityAuditLogRepositoryInterface::class);
        $idGen = $this->createStub(IdGeneratorInterface::class);
        $idGen->method('generateUuidV7')->willReturn('00000000-0000-4000-8000-00000000aaaa');
        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new \DateTimeImmutable('2026-01-15 10:00:00', new \DateTimeZone('UTC')));

        return new PromoteUserHandler(
            userRepository: $userRepo,
            facilityDirectory: $facDir,
            carrierDirectory: $carrierDir,
            auditLogger: new SecurityAuditLogger($auditRepo, $idGen, $clock),
            userManagementPolicy: new UserManagementPolicy($scopeLookup),
            regionalLeadScopeManager: $regionalScopeManager,
            leadApproverManager: $leadApproverManager,
        );
    }

    /**
     * @param list<Permission> $permissions
     */
    private function actor(
        UserRole $role,
        array $permissions,
        ?FacilityId $facilityId = null,
        ?CarrierId $carrierId = null,
    ): AuthenticatedActorInterface {
        $actorId = UserId::fromString('00000000-0000-4000-8000-000000009999');

        return new readonly class($actorId, $role, $permissions, $facilityId, $carrierId) implements AuthenticatedActorInterface {
            /**
             * @param list<Permission> $permissions
             */
            public function __construct(
                private UserId $id,
                private UserRole $role,
                private array $permissions,
                private ?FacilityId $facilityId,
                private ?CarrierId $carrierId,
            ) {
            }

            public function getActorUserId(): UserId
            {
                return $this->id;
            }

            public function getEmail(): string
            {
                return 'actor@example.test';
            }

            public function getDisplayName(): string
            {
                return 'Actor';
            }

            public function isActive(): bool
            {
                return true;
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
                return [];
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

            public function hasEffectivePermission(Permission $permission): bool
            {
                return in_array($permission, $this->permissions, true);
            }

            public function effectivePermissions(): array
            {
                return $this->permissions;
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
