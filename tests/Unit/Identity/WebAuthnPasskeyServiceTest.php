<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Security\UserRole;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\Security\PasskeyVerificationException;
use App\Identity\Infrastructure\Persistence\Entity\SecurityAuditLogEntity;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Persistence\Entity\UserPasskeyEntity;
use App\Identity\Infrastructure\Security\ActiveUserChecker;
use App\Identity\Infrastructure\Security\MfaSessionState;
use App\Identity\Infrastructure\Security\WebAuthnPasskeyService;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use App\Tests\Support\SoftwareWebAuthnAuthenticator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;

final class WebAuthnPasskeyServiceTest extends TestCase
{
    public function testCryptographicRegistrationAndAssertionLifecycle(): void
    {
        $superAdmin = new UserEntity(
            id: UserId::fromString('0195a000-0000-7000-8000-000000000010'),
            email: 'super-passkey@example.test',
            displayName: 'Super Passkey',
            passwordHash: 'hash',
            role: UserRole::SuperAdmin,
        );

        [$service, $request] = $this->buildHarness([$superAdmin]);
        $authenticator = new SoftwareWebAuthnAuthenticator();

        // 1. Register Passkey
        $regOptions = $service->createRegistrationOptions($superAdmin, [], $request);
        self::assertIsString($regOptions['challenge']);
        $regCred = $authenticator->createAttestationCredential(
            challengeBase64Url: $regOptions['challenge'],
            rpId: 'dienstplan.example.test',
            origin: 'https://dienstplan.example.test',
            signCount: 1,
            userPresent: true,
            userVerified: true,
        );

        $savedPasskey = $service->verifyAndStoreRegistration(
            $superAdmin,
            json_encode($regCred, JSON_THROW_ON_ERROR),
            'YubiKey Test',
            $request,
        );

        self::assertSame('YubiKey Test', $savedPasskey->getLabel());
        self::assertSame(1, $savedPasskey->getSignCount());

        // 2. Valid assertion with UV=true and incremented signCount=2 succeeds
        $authOptions = $service->createAuthenticationOptions(null, $request, 'login');
        self::assertIsString($authOptions['challenge']);
        $assertion = $authenticator->createAssertionCredential(
            challengeBase64Url: $authOptions['challenge'],
            rpId: 'dienstplan.example.test',
            origin: 'https://dienstplan.example.test',
            userHandle: $superAdmin->getIdString(),
            signCount: 2,
            userPresent: true,
            userVerified: true,
        );

        $result = $service->verifyAuthentication(
            json_encode($assertion, JSON_THROW_ON_ERROR),
            $request,
            'login',
            null,
        );

        self::assertSame($superAdmin->getIdString(), $result->user->getIdString());
        self::assertTrue($result->userVerified);
        self::assertSame(2, $result->passkey->getSignCount());
        self::assertNotNull($result->passkey->getLastUsedAt());

        // 3. SignCount downgrade (signCount=2 <= stored 2) is rejected
        $authOptions2 = $service->createAuthenticationOptions(null, $request, 'login');
        self::assertIsString($authOptions2['challenge']);
        $downgradeAssertion = $authenticator->createAssertionCredential(
            challengeBase64Url: $authOptions2['challenge'],
            rpId: 'dienstplan.example.test',
            origin: 'https://dienstplan.example.test',
            userHandle: $superAdmin->getIdString(),
            signCount: 2,
            userPresent: true,
            userVerified: true,
        );

        try {
            $service->verifyAuthentication(json_encode($downgradeAssertion, JSON_THROW_ON_ERROR), $request, 'login', null);
            self::fail('Expected signCount downgrade to be rejected.');
        } catch (PasskeyVerificationException) {
            self::addToAssertionCount(1);
        }

        // 4. Wrong origin is rejected
        $authOptions3 = $service->createAuthenticationOptions(null, $request, 'login');
        self::assertIsString($authOptions3['challenge']);
        $wrongOriginAssertion = $authenticator->createAssertionCredential(
            challengeBase64Url: $authOptions3['challenge'],
            rpId: 'dienstplan.example.test',
            origin: 'https://evil.example.test',
            userHandle: $superAdmin->getIdString(),
            signCount: 3,
            userPresent: true,
            userVerified: true,
        );

        try {
            $service->verifyAuthentication(json_encode($wrongOriginAssertion, JSON_THROW_ON_ERROR), $request, 'login', null);
            self::fail('Expected wrong origin to be rejected.');
        } catch (PasskeyVerificationException) {
            self::addToAssertionCount(1);
        }

        // 5. Wrong challenge is rejected
        $service->createAuthenticationOptions(null, $request, 'login');
        $wrongChallengeAssertion = $authenticator->createAssertionCredential(
            challengeBase64Url: WebAuthnPasskeyService::base64UrlEncode(random_bytes(32)),
            rpId: 'dienstplan.example.test',
            origin: 'https://dienstplan.example.test',
            userHandle: $superAdmin->getIdString(),
            signCount: 4,
            userPresent: true,
            userVerified: true,
        );

        try {
            $service->verifyAuthentication(json_encode($wrongChallengeAssertion, JSON_THROW_ON_ERROR), $request, 'login', null);
            self::fail('Expected wrong challenge to be rejected.');
        } catch (PasskeyVerificationException) {
            self::addToAssertionCount(1);
        }

        // 6. userVerified = false MUST be rejected for ROLE_SUPER_ADMIN
        $authOptions5 = $service->createAuthenticationOptions(null, $request, 'login');
        self::assertIsString($authOptions5['challenge']);
        $unverifiedAssertion = $authenticator->createAssertionCredential(
            challengeBase64Url: $authOptions5['challenge'],
            rpId: 'dienstplan.example.test',
            origin: 'https://dienstplan.example.test',
            userHandle: $superAdmin->getIdString(),
            signCount: 5,
            userPresent: true,
            userVerified: false,
        );

        try {
            $service->verifyAuthentication(json_encode($unverifiedAssertion, JSON_THROW_ON_ERROR), $request, 'login', null);
            self::fail('Expected UV=false to be rejected for ROLE_SUPER_ADMIN.');
        } catch (PasskeyVerificationException $exception) {
            self::assertStringContainsString('biometrische', $exception->getMessage());
        }

        // 7. Deactivated user is rejected via ActiveUserChecker
        $superAdmin->deactivate();
        $authOptions6 = $service->createAuthenticationOptions(null, $request, 'login');
        self::assertIsString($authOptions6['challenge']);
        $inactiveAssertion = $authenticator->createAssertionCredential(
            challengeBase64Url: $authOptions6['challenge'],
            rpId: 'dienstplan.example.test',
            origin: 'https://dienstplan.example.test',
            userHandle: $superAdmin->getIdString(),
            signCount: 6,
            userPresent: true,
            userVerified: true,
        );

        $this->expectException(CustomUserMessageAccountStatusException::class);
        $service->verifyAuthentication(json_encode($inactiveAssertion, JSON_THROW_ON_ERROR), $request, 'login', null);
    }

    public function testAdminRoleAlsoRejectsUnverifiedPasskeyAssertion(): void
    {
        $admin = new UserEntity(
            id: UserId::fromString('0195a000-0000-7000-8000-000000000011'),
            email: 'admin-passkey@example.test',
            displayName: 'Admin Passkey',
            passwordHash: 'hash',
            role: UserRole::Admin,
        );

        [$service, $request] = $this->buildHarness([$admin]);
        $authenticator = new SoftwareWebAuthnAuthenticator();

        $regOptions = $service->createRegistrationOptions($admin, [], $request);
        self::assertIsString($regOptions['challenge']);
        $regCred = $authenticator->createAttestationCredential(
            challengeBase64Url: $regOptions['challenge'],
            rpId: 'dienstplan.example.test',
            origin: 'https://dienstplan.example.test',
        );
        $service->verifyAndStoreRegistration($admin, json_encode($regCred, JSON_THROW_ON_ERROR), 'Admin Key', $request);

        $authOptions = $service->createAuthenticationOptions(null, $request, 'login');
        self::assertIsString($authOptions['challenge']);
        $unverified = $authenticator->createAssertionCredential(
            challengeBase64Url: $authOptions['challenge'],
            rpId: 'dienstplan.example.test',
            origin: 'https://dienstplan.example.test',
            userHandle: $admin->getIdString(),
            signCount: 2,
            userPresent: true,
            userVerified: false,
        );

        $this->expectException(PasskeyVerificationException::class);
        $service->verifyAuthentication(json_encode($unverified, JSON_THROW_ON_ERROR), $request, 'login', null);
    }

    /**
     * @param list<UserEntity> $users
     *
     * @return array{WebAuthnPasskeyService, Request}
     */
    private function buildHarness(array $users): array
    {
        $session = new Session(new MockArraySessionStorage());
        $request = Request::create('https://dienstplan.example.test/login/passkey/verify', 'POST');
        $request->setSession($session);

        $requestStack = new RequestStack([$request]);

        $mfaSessionState = new MfaSessionState($requestStack);

        $passkeyRepo = new class implements UserPasskeyRepositoryInterface {
            /** @var array<string, UserPasskeyEntity> */
            private array $items = [];

            public function findById(string $id): ?UserPasskeyEntity
            {
                return $this->items[$id] ?? null;
            }

            public function findByUserId(UserId $userId): array
            {
                return array_values(array_filter(
                    $this->items,
                    static fn (UserPasskeyEntity $p): bool => $p->getUserId()->equals($userId),
                ));
            }

            public function countByUserId(UserId $userId): int
            {
                return count($this->findByUserId($userId));
            }

            public function countGroupedByUserId(): array
            {
                /** @var array<string, int> $counts */
                $counts = [];
                foreach ($this->items as $item) {
                    $key = $item->getUserId()->toString();
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                }

                return $counts;
            }

            public function findByCredentialIdHash(string $credentialIdHash): ?UserPasskeyEntity
            {
                foreach ($this->items as $item) {
                    if ($item->getCredentialIdHash() === $credentialIdHash) {
                        return $item;
                    }
                }

                return null;
            }

            public function save(UserPasskeyEntity $passkey): void
            {
                $this->items[$passkey->getId()] = $passkey;
            }

            public function delete(UserPasskeyEntity $passkey): void
            {
                unset($this->items[$passkey->getId()]);
            }

            public function deleteAllForUser(UserId $userId): int
            {
                $deleted = 0;
                foreach ($this->items as $id => $item) {
                    if ($item->getUserId()->equals($userId)) {
                        unset($this->items[$id]);
                        ++$deleted;
                    }
                }

                return $deleted;
            }
        };

        $userRepo = new class($users) implements UserRepositoryInterface {
            /** @var array<string, UserEntity> */
            private array $byId = [];

            /** @param list<UserEntity> $users */
            public function __construct(array $users)
            {
                foreach ($users as $user) {
                    $this->byId[$user->getIdString()] = $user;
                }
            }

            public function findById(UserId $id): ?UserEntity
            {
                return $this->byId[$id->toString()] ?? null;
            }

            public function findByEmail(string $email): ?UserEntity
            {
                $normalized = UserEntity::normalizeEmail($email);
                foreach ($this->byId as $user) {
                    if ($user->getEmail() === $normalized) {
                        return $user;
                    }
                }

                return null;
            }

            public function findByPendingEmailTokenHash(string $tokenHash): ?UserEntity
            {
                foreach ($this->byId as $user) {
                    if ($user->getPendingEmailTokenHash() === trim($tokenHash)) {
                        return $user;
                    }
                }

                return null;
            }

            public function findActiveByPendingEmail(string $email, \DateTimeImmutable $now): ?UserEntity
            {
                $normalized = strtolower(trim($email));
                foreach ($this->byId as $user) {
                    if (
                        $user->getPendingEmail() === $normalized
                        && $user->getPendingEmailExpiresAt() !== null
                        && $user->getPendingEmailExpiresAt() > $now
                    ) {
                        return $user;
                    }
                }

                return null;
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
                return array_values($this->byId);
            }

            public function findAllWithEncryptedTotpSecret(): array
            {
                return array_values(array_filter(
                    $this->byId,
                    static fn (UserEntity $user): bool => $user->getTotpSecretEncrypted() !== null,
                ));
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
                $this->byId[$user->getIdString()] = $user;
            }

            public function delete(UserEntity $user): void
            {
                unset($this->byId[$user->getIdString()]);
            }
        };

        $idGenerator = new class implements IdGeneratorInterface {
            private int $seq = 1;

            public function generateUuidV7(): string
            {
                return sprintf('0195a000-0000-7000-8000-%012d', $this->seq++);
            }

            public function generateFacilityId(): FacilityId
            {
                return FacilityId::fromString($this->generateUuidV7());
            }

            public function generateCarrierId(): CarrierId
            {
                return CarrierId::fromString($this->generateUuidV7());
            }

            public function generateUserId(): UserId
            {
                return UserId::fromString($this->generateUuidV7());
            }

            public function generateAreaId(): AreaId
            {
                return AreaId::fromString($this->generateUuidV7());
            }

            public function generateStaffId(): StaffId
            {
                return StaffId::fromString($this->generateUuidV7());
            }
        };

        $clock = new class implements ClockInterface {
            public function today(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-13 00:00:00', new \DateTimeZone('UTC'));
            }

            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-13 12:00:00', new \DateTimeZone('UTC'));
            }
        };

        $auditRepo = new class implements SecurityAuditLogRepositoryInterface {
            /** @var list<SecurityAuditLogEntity> */
            public array $entries = [];

            public function save(SecurityAuditLogEntity $entry): void
            {
                $this->entries[] = $entry;
            }

            public function findLatest(
                int $limit = 100,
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
        };

        $service = new WebAuthnPasskeyService(
            passkeyRepository: $passkeyRepo,
            userRepository: $userRepo,
            idGenerator: $idGenerator,
            clock: $clock,
            activeUserChecker: new ActiveUserChecker(),
            mfaSessionState: $mfaSessionState,
            auditLogger: new SecurityAuditLogger($auditRepo, $idGenerator),
            configuredRpName: 'Dienstplan & Zeiterfassung',
            configuredRpId: '',
        );

        return [$service, $request];
    }
}
