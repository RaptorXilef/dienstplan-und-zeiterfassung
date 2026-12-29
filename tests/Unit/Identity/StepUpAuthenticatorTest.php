<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Security\UserRole;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\SystemOperations\MaintenanceAction;
use App\Identity\Application\SystemOperations\StepUpAuthenticator;
use App\Identity\Application\SystemOperations\StepUpMethod;
use App\Identity\Domain\Security\StepUpAuthenticationException;
use App\Identity\Domain\Security\TotpService;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\SecurityAuditLogEntity;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Security\OpenSslSecretCipher;
use App\Identity\Infrastructure\SystemOperations\SessionStepUpProofStore;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;

final class StepUpAuthenticatorTest extends TestCase
{
    public function testRejectsNonSuperAdminAndLogsFailure(): void
    {
        $admin = $this->makeUser(UserRole::Admin);
        [$authenticator, $auditRepo, , , $totpService, $secret] = $this->buildHarness($admin);
        $validCode = $totpService->computeCode($secret);

        try {
            $authenticator->verify(
                actor: $admin,
                action: MaintenanceAction::ClearCache,
                currentPassword: 'ValidPassword123!',
                totpCode: $validCode,
            );
            self::fail('Expected StepUpAuthenticationException for non-SuperAdmin.');
        } catch (StepUpAuthenticationException) {
            self::addToAssertionCount(1);
        }

        self::assertCount(1, $auditRepo->entries);
        self::assertSame(SecurityAuditAction::SystemMaintenanceStepUpFailed->value, $auditRepo->entries[0]->getAction());
        self::assertSame('not_active_super_admin', $auditRepo->entries[0]->getMetadata()['reason'] ?? null);
    }

    public function testRejectsInactiveSuperAdmin(): void
    {
        $superAdmin = $this->makeUser(UserRole::SuperAdmin, active: false);
        [$authenticator, $auditRepo, , , $totpService, $secret] = $this->buildHarness($superAdmin);
        $validCode = $totpService->computeCode($secret);

        $this->expectException(StepUpAuthenticationException::class);
        try {
            $authenticator->verify(
                actor: $superAdmin,
                action: MaintenanceAction::RunMigrations,
                currentPassword: 'ValidPassword123!',
                totpCode: $validCode,
            );
        } finally {
            self::assertCount(1, $auditRepo->entries);
            self::assertSame('not_active_super_admin', $auditRepo->entries[0]->getMetadata()['reason'] ?? null);
        }
    }

    public function testRejectsWrongPasswordEvenWithValidTotpOrPasskey(): void
    {
        $superAdmin = $this->makeUser(UserRole::SuperAdmin);
        [$authenticator, $auditRepo, $proofStore, , $totpService, $secret] = $this->buildHarness($superAdmin);
        $validCode = $totpService->computeCode($secret);
        $proofToken = $proofStore->issueProof($superAdmin->getId(), MaintenanceAction::RotateEncryptionKey);

        try {
            $authenticator->verify(
                actor: $superAdmin,
                action: MaintenanceAction::RotateEncryptionKey,
                currentPassword: 'WrongPassword!',
                totpCode: $validCode,
                passkeyProofToken: $proofToken,
            );
            self::fail('Expected wrong password to be rejected.');
        } catch (StepUpAuthenticationException) {
            self::addToAssertionCount(1);
        }

        self::assertNull($superAdmin->getLastTotpTimeSlice());
        self::assertCount(1, $auditRepo->entries);
        self::assertSame('invalid_password', $auditRepo->entries[0]->getMetadata()['reason'] ?? null);
    }

    public function testRejectsValidPasswordWithoutSecondFactor(): void
    {
        $superAdmin = $this->makeUser(UserRole::SuperAdmin);
        [$authenticator, $auditRepo] = $this->buildHarness($superAdmin);

        try {
            $authenticator->verify(
                actor: $superAdmin,
                action: MaintenanceAction::ClearCache,
                currentPassword: 'ValidPassword123!',
                totpCode: null,
                passkeyProofToken: null,
            );
            self::fail('Expected missing second factor to be rejected.');
        } catch (StepUpAuthenticationException) {
            self::addToAssertionCount(1);
        }

        self::assertCount(1, $auditRepo->entries);
        self::assertSame('missing_second_factor', $auditRepo->entries[0]->getMetadata()['reason'] ?? null);
    }

    public function testSucceedsWithPasswordAndFreshTotpAndBlocksReplay(): void
    {
        $superAdmin = $this->makeUser(UserRole::SuperAdmin);
        [$authenticator, $auditRepo, , , $totpService, $secret] = $this->buildHarness($superAdmin);
        $validCode = $totpService->computeCode($secret);

        $method = $authenticator->verify(
            actor: $superAdmin,
            action: MaintenanceAction::RotateEncryptionKey,
            currentPassword: 'ValidPassword123!',
            totpCode: $validCode,
        );

        self::assertSame(StepUpMethod::Totp, $method);
        self::assertNotNull($superAdmin->getLastTotpTimeSlice());
        self::assertCount(0, $auditRepo->entries);

        // Replaying the exact same TOTP code must fail
        try {
            $authenticator->verify(
                actor: $superAdmin,
                action: MaintenanceAction::RotateEncryptionKey,
                currentPassword: 'ValidPassword123!',
                totpCode: $validCode,
            );
            self::fail('Expected replayed TOTP code to be rejected.');
        } catch (StepUpAuthenticationException) {
            self::addToAssertionCount(1);
        }

        self::assertCount(1, $auditRepo->entries);
        self::assertSame('invalid_totp_code', $auditRepo->entries[0]->getMetadata()['reason'] ?? null);
    }

    public function testRejectsInvalidTotpCode(): void
    {
        $superAdmin = $this->makeUser(UserRole::SuperAdmin);
        [$authenticator, $auditRepo] = $this->buildHarness($superAdmin);

        try {
            $authenticator->verify(
                actor: $superAdmin,
                action: MaintenanceAction::RunMigrations,
                currentPassword: 'ValidPassword123!',
                totpCode: '000000',
            );
            self::fail('Expected invalid TOTP code to be rejected.');
        } catch (StepUpAuthenticationException) {
            self::addToAssertionCount(1);
        }

        self::assertCount(1, $auditRepo->entries);
        self::assertSame('invalid_totp_code', $auditRepo->entries[0]->getMetadata()['reason'] ?? null);
    }

    public function testSucceedsWithPasswordAndFreshActionBoundPasskeyProofAndConsumesToken(): void
    {
        $superAdmin = $this->makeUser(UserRole::SuperAdmin);
        [$authenticator, $auditRepo, $proofStore] = $this->buildHarness($superAdmin);

        $proofToken = $proofStore->issueProof($superAdmin->getId(), MaintenanceAction::EmergencyBreachReset);

        $method = $authenticator->verify(
            actor: $superAdmin,
            action: MaintenanceAction::EmergencyBreachReset,
            currentPassword: 'ValidPassword123!',
            passkeyProofToken: $proofToken,
        );

        self::assertSame(StepUpMethod::Passkey, $method);
        self::assertCount(0, $auditRepo->entries);

        // Consumed token cannot be reused
        try {
            $authenticator->verify(
                actor: $superAdmin,
                action: MaintenanceAction::EmergencyBreachReset,
                currentPassword: 'ValidPassword123!',
                passkeyProofToken: $proofToken,
            );
            self::fail('Expected already-consumed Passkey proof token to be rejected.');
        } catch (StepUpAuthenticationException) {
            self::addToAssertionCount(1);
        }

        self::assertCount(1, $auditRepo->entries);
        self::assertSame('invalid_passkey_proof', $auditRepo->entries[0]->getMetadata()['reason'] ?? null);
    }

    public function testRejectsExpiredOrWrongActionPasskeyProof(): void
    {
        $superAdmin = $this->makeUser(UserRole::SuperAdmin);
        [$authenticator, $auditRepo, $proofStore, $clock] = $this->buildHarness($superAdmin);

        // Wrong action binding
        $migrationsProof = $proofStore->issueProof($superAdmin->getId(), MaintenanceAction::RunMigrations);
        try {
            $authenticator->verify(
                actor: $superAdmin,
                action: MaintenanceAction::EmergencyBreachReset,
                currentPassword: 'ValidPassword123!',
                passkeyProofToken: $migrationsProof,
            );
            self::fail('Expected wrong-action Passkey proof to be rejected.');
        } catch (StepUpAuthenticationException) {
            self::addToAssertionCount(1);
        }

        // Expired proof (> 120 seconds)
        $expiringProof = $proofStore->issueProof($superAdmin->getId(), MaintenanceAction::ClearCache, 120);
        $clock->advanceSeconds(121);

        try {
            $authenticator->verify(
                actor: $superAdmin,
                action: MaintenanceAction::ClearCache,
                currentPassword: 'ValidPassword123!',
                passkeyProofToken: $expiringProof,
            );
            self::fail('Expected expired Passkey proof to be rejected.');
        } catch (StepUpAuthenticationException) {
            self::addToAssertionCount(1);
        }

        self::assertCount(2, $auditRepo->entries);
        self::assertSame('invalid_passkey_proof', $auditRepo->entries[0]->getMetadata()['reason'] ?? null);
        self::assertSame('invalid_passkey_proof', $auditRepo->entries[1]->getMetadata()['reason'] ?? null);
    }

    private function makeUser(UserRole $role, bool $active = true): UserEntity
    {
        return new UserEntity(
            id: UserId::fromString('0195a000-0000-7000-8000-000000000099'),
            email: 'stepup-actor@example.test',
            displayName: 'StepUp Actor',
            passwordHash: 'hashed:ValidPassword123!',
            role: $role,
            isActive: $active,
        );
    }

    /**
     * @return array{0: StepUpAuthenticator, 1: InMemoryStepUpAuditRepository, 2: SessionStepUpProofStore, 3: MutableStepUpClock, 4: TotpService, 5: string}
     */
    private function buildHarness(UserEntity $user): array
    {
        $clock = new MutableStepUpClock(new \DateTimeImmutable('2026-12-13T12:00:00+00:00'));
        $cipher = new OpenSslSecretCipher('unit-test-app-secret', 'unit-test-encryption-key-0123456789');
        $totpService = new TotpService($clock);
        $secret = $totpService->generateSecret();
        $user->enableTotp($cipher->encrypt($secret), []);

        $request = Request::create('https://localhost/admin/system');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requestStack = new RequestStack([$request]);

        $proofStore = new SessionStepUpProofStore($requestStack, $clock);
        $auditRepo = new InMemoryStepUpAuditRepository();
        $auditLogger = new SecurityAuditLogger($auditRepo, new StubStepUpIdGenerator());
        $userRepo = new InMemoryStepUpUserRepository($user);

        $passwordHasher = new class implements UserPasswordHasherInterface {
            public function hashPassword(PasswordAuthenticatedUserInterface $user, string $plainPassword): string
            {
                return 'hashed:'.$plainPassword;
            }

            public function isPasswordValid(PasswordAuthenticatedUserInterface $user, string $plainPassword): bool
            {
                return $user->getPassword() === 'hashed:'.$plainPassword;
            }

            public function needsRehash(PasswordAuthenticatedUserInterface $user): bool
            {
                return false;
            }
        };

        $authenticator = new StepUpAuthenticator(
            passwordHasher: $passwordHasher,
            totpService: $totpService,
            secretCipher: $cipher,
            userRepository: $userRepo,
            proofStore: $proofStore,
            auditLogger: $auditLogger,
        );

        return [$authenticator, $auditRepo, $proofStore, $clock, $totpService, $secret];
    }
}

final class MutableStepUpClock implements ClockInterface
{
    public function __construct(
        private \DateTimeImmutable $now,
    ) {
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function today(): \DateTimeImmutable
    {
        return $this->now->setTime(0, 0);
    }

    public function advanceSeconds(int $seconds): void
    {
        $this->now = $this->now->modify(sprintf('+%d seconds', $seconds));
    }
}

final class StubStepUpIdGenerator implements IdGeneratorInterface
{
    private int $counter = 1;

    public function generateUuidV7(): string
    {
        return sprintf('0195a000-0000-7000-8000-%012d', $this->counter++);
    }

    public function generateFacilityId(): FacilityId
    {
        return FacilityId::fromString($this->generateUuidV7());
    }

    public function generateCarrierId(): CarrierId
    {
        return CarrierId::fromString($this->generateUuidV7());
    }

    public function generateAreaId(): AreaId
    {
        return AreaId::fromString($this->generateUuidV7());
    }

    public function generateStaffId(): StaffId
    {
        return StaffId::fromString($this->generateUuidV7());
    }

    public function generateUserId(): UserId
    {
        return UserId::fromString($this->generateUuidV7());
    }
}

final class InMemoryStepUpAuditRepository implements SecurityAuditLogRepositoryInterface
{
    /** @var list<SecurityAuditLogEntity> */
    public array $entries = [];

    public function save(SecurityAuditLogEntity $entry): void
    {
        $this->entries[] = $entry;
    }

    public function findLatest(
        int $limit = 200,
        ?string $actionFilter = null,
        ?array $actionFilters = null,
        ?string $search = null,
        ?\DateTimeImmutable $from = null,
        ?\DateTimeImmutable $to = null,
        int $offset = 0,
    ): array {
        return $this->entries;
    }

    public function countFiltered(
        ?string $actionFilter = null,
        ?array $actionFilters = null,
        ?string $search = null,
        ?\DateTimeImmutable $from = null,
        ?\DateTimeImmutable $to = null,
    ): int {
        return count($this->entries);
    }
}

final class InMemoryStepUpUserRepository implements UserRepositoryInterface
{
    public function __construct(
        private UserEntity $user,
    ) {
    }

    public function findById(UserId $id): ?UserEntity
    {
        return $this->user->getId()->equals($id) ? $this->user : null;
    }

    public function findByEmail(string $email): ?UserEntity
    {
        return $this->user->getEmail() === strtolower(trim($email)) ? $this->user : null;
    }

    public function findByPendingEmailTokenHash(string $tokenHash): ?UserEntity
    {
        return $this->user->getPendingEmailTokenHash() === trim($tokenHash) ? $this->user : null;
    }

    public function findActiveByPendingEmail(string $email, \DateTimeImmutable $now): ?UserEntity
    {
        return $this->user->getPendingEmail() === strtolower(trim($email))
            && $this->user->getPendingEmailExpiresAt() !== null
            && $this->user->getPendingEmailExpiresAt() > $now
            ? $this->user
            : null;
    }

    public function findByFacilityId(FacilityId $facilityId): array
    {
        return [];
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
        return [$this->user];
    }

    public function findAllWithEncryptedTotpSecret(): array
    {
        return $this->user->getTotpSecretEncrypted() !== null ? [$this->user] : [];
    }

    public function countActiveSuperAdmins(): int
    {
        return $this->user->isActive() && $this->user->isSuperAdmin() ? 1 : 0;
    }

    public function clearPermissionGroup(string $permissionGroupId): void
    {
    }

    public function save(UserEntity $user): void
    {
        $this->user = $user;
    }

    public function delete(UserEntity $user): void
    {
    }
}
