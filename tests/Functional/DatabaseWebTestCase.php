<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Facility\Application\CreateFacility\CreateFacilityCommand;
use App\Facility\Application\CreateFacility\CreateFacilityHandler;
use App\Facility\Application\ManageCarriers\CreateCarrierCommand;
use App\Facility\Application\ManageCarriers\CreateCarrierHandler;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Identity\Application\CreateUser\CreateUserCommand;
use App\Identity\Application\CreateUser\CreateUserHandler;
use App\Identity\Application\Port\SecretCipherInterface;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\Security\MfaEnforcementPolicy;
use App\Identity\Domain\Security\RecoveryCodeGenerator;
use App\Identity\Domain\Security\TotpService;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Security\SessionIdleTimeoutSubscriber;
use App\Notifications\Application\Mail\MailOutboxProcessor;
use App\Notifications\Application\Mail\MailOutboxRunSummary;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Support\MutableIdleTimeoutClock;
use App\Tests\Support\TestDatabaseCleaner;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;

abstract class DatabaseWebTestCase extends WebTestCase
{
    /** @var array<string, string> */
    private static array $sqliteTemplatePaths = [];

    private static ?string $sqliteSchemaHash = null;

    protected KernelBrowser $client;
    protected EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager = $entityManager;

        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $this->resetDatabase($this->entityManager->getConnection(), $metadata);

        $cachePool = static::getContainer()->get('cache.app');
        if ($cachePool instanceof CacheItemPoolInterface) {
            $cachePool->clear();
        }

        if (static::getContainer()->has(MutableIdleTimeoutClock::class)) {
            /** @var MutableIdleTimeoutClock $idleClock */
            $idleClock = static::getContainer()->get(MutableIdleTimeoutClock::class);
            $idleClock->reset();
        }
    }

    protected function createCarrier(string $name): CarrierEntity
    {
        /** @var CreateCarrierHandler $handler */
        $handler = static::getContainer()->get(CreateCarrierHandler::class);

        return $handler->handle(new CreateCarrierCommand($name));
    }

    protected function createFacility(
        string $name,
        FacilityType|string $type = FacilityType::Kita,
        int $planningYear = 2026,
        ?CarrierId $carrierId = null,
    ): FacilityEntity {
        /** @var CreateFacilityHandler $handler */
        $handler = static::getContainer()->get(CreateFacilityHandler::class);

        return $handler->handle(new CreateFacilityCommand(
            name: $name,
            type: $type,
            planningYear: $planningYear,
            carrierId: $carrierId,
        ));
    }

    /**
     * @param list<AreaId>     $allowedAreaIds
     * @param list<Permission> $delegatedPermissions
     * @param list<FacilityId> $regionalFacilityIds
     */
    protected function createUser(
        string $email,
        string $displayName,
        string $plainPassword,
        UserRole $role,
        ?FacilityId $facilityId = null,
        ?StaffId $linkedStaffId = null,
        array $allowedAreaIds = [],
        bool $isActive = true,
        ?CarrierId $carrierId = null,
        ?string $permissionGroupId = null,
        array $delegatedPermissions = [],
        array $regionalFacilityIds = [],
    ): UserEntity {
        /** @var CreateUserHandler $handler */
        $handler = static::getContainer()->get(CreateUserHandler::class);

        return $handler->handle(new CreateUserCommand(
            email: $email,
            displayName: $displayName,
            plainPassword: $plainPassword,
            role: $role,
            facilityId: $facilityId,
            linkedStaffId: $linkedStaffId,
            allowedAreaIds: $allowedAreaIds,
            isActive: $isActive,
            carrierId: $carrierId,
            permissionGroupId: $permissionGroupId,
            delegatedPermissions: $delegatedPermissions,
            regionalFacilityIds: $regionalFacilityIds,
        ));
    }

    protected function submitLoginForm(string $email, string $password): void
    {
        $crawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Anmelden')->form([
            '_username' => $email,
            '_password' => $password,
        ]);

        $this->client->submit($form);
    }

    /**
     * Seeds TOTP MFA on a user fixture and returns the plaintext Base32 secret.
     */
    protected function enrollTotpForUser(UserEntity $user, ?string $plainSecret = null): string
    {
        /** @var TotpService $totpService */
        $totpService = static::getContainer()->get(TotpService::class);
        /** @var SecretCipherInterface $cipher */
        $cipher = static::getContainer()->get(SecretCipherInterface::class);
        /** @var RecoveryCodeGenerator $recoveryGenerator */
        $recoveryGenerator = static::getContainer()->get(RecoveryCodeGenerator::class);
        /** @var UserRepositoryInterface $userRepository */
        $userRepository = static::getContainer()->get(UserRepositoryInterface::class);

        $managed = $userRepository->findById($user->getId()) ?? $user;
        $secret = $plainSecret ?? $totpService->generateSecret();
        $recoveryHashes = $recoveryGenerator->hashCodes($recoveryGenerator->generateSet());

        $managed->enableTotp($cipher->encrypt($secret), $recoveryHashes);
        $userRepository->save($managed);

        return $secret;
    }

    /**
     * Logs in a user fixture for non-MFA feature tests, enrolling TOTP if the role requires MFA
     * and marking the test browser session as MFA-verified.
     */
    protected function loginUserWithMfa(UserEntity $user): void
    {
        $policy = new MfaEnforcementPolicy();
        /** @var UserRepositoryInterface $userRepository */
        $userRepository = static::getContainer()->get(UserRepositoryInterface::class);
        /** @var UserPasskeyRepositoryInterface $passkeyRepository */
        $passkeyRepository = static::getContainer()->get(UserPasskeyRepositoryInterface::class);

        $managed = $userRepository->findById($user->getId()) ?? $user;
        $hasMfa = $managed->isTotpEnabled() || $passkeyRepository->countByUserId($managed->getId()) > 0;

        if ($policy->isMfaMandatory($managed->highestRole()) && !$hasMfa) {
            $this->enrollTotpForUser($managed);
            $managed = $userRepository->findById($managed->getId()) ?? $managed;
        }

        $this->client->loginUser($managed);

        /** @var SessionFactoryInterface $sessionFactory */
        $sessionFactory = static::getContainer()->get('session.factory');
        $session = $sessionFactory->createSession();
        $cookie = $this->client->getCookieJar()->get($session->getName());
        if ($cookie !== null) {
            $session->setId($cookie->getValue());
        }
        $session->start();
        $session->set('_identity_mfa.verified_user_id', $managed->getIdString());
        $session->set('_identity_mfa.setup_required', false);
        $session->remove(SessionIdleTimeoutSubscriber::SESSION_KEY);
        $session->save();
    }

    protected function drainMailOutbox(?string $configId = null): MailOutboxRunSummary
    {
        /** @var MailOutboxProcessor $processor */
        $processor = static::getContainer()->get(MailOutboxProcessor::class);

        return $configId !== null
            ? $processor->processConfig($configId)
            : $processor->processGlobal(purge: false);
    }

    /**
     * @param list<ClassMetadata<object>> $metadata
     */
    private function resetDatabase(Connection $connection, array $metadata): void
    {
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $sqliteDbPath = $this->resolveFileBackedSqlitePath($connection);
            if ($sqliteDbPath !== null) {
                $this->resetSqliteFromTemplate($connection, $metadata, $sqliteDbPath);

                return;
            }
        }

        TestDatabaseCleaner::dropAllTables($connection);
        (new SchemaTool($this->entityManager))->createSchema($metadata);
    }

    private function resolveFileBackedSqlitePath(Connection $connection): ?string
    {
        $rows = $connection->fetchAllAssociative('PRAGMA database_list');
        foreach ($rows as $row) {
            if (($row['name'] ?? null) !== 'main') {
                continue;
            }

            $file = $row['file'] ?? null;
            if (is_string($file) && $file !== '' && $file !== ':memory:') {
                return $file;
            }
        }

        return null;
    }

    /**
     * @param list<ClassMetadata<object>> $metadata
     */
    private function resetSqliteFromTemplate(Connection $connection, array $metadata, string $dbPath): void
    {
        $templatePath = self::$sqliteTemplatePaths[$dbPath] ?? null;
        if ($templatePath === null) {
            $schemaHash = self::$sqliteSchemaHash ??= $this->computeSchemaHash($metadata);
            $templatePath = sprintf('%s.%s.template.db', $dbPath, substr($schemaHash, 0, 16));
            self::$sqliteTemplatePaths[$dbPath] = $templatePath;
        }

        if (!$this->isUsableFile($templatePath)) {
            $this->buildSqliteTemplate($connection, $metadata, $dbPath, $templatePath);
            $this->applySqliteTestPragmas($connection);

            return;
        }

        $connection->close();
        $this->removeSqliteSidecarFiles($dbPath);

        if (!copy($templatePath, $dbPath)) {
            throw new \RuntimeException(sprintf('Could not copy SQLite template "%s" to "%s".', $templatePath, $dbPath));
        }

        clearstatcache(true, $dbPath);
        $this->applySqliteTestPragmas($connection);
    }

    /**
     * @param list<ClassMetadata<object>> $metadata
     */
    private function computeSchemaHash(array $metadata): string
    {
        $schemaSql = (new SchemaTool($this->entityManager))->getCreateSchemaSql($metadata);

        return hash('sha256', implode(";\n", $schemaSql));
    }

    /**
     * @param list<ClassMetadata<object>> $metadata
     */
    private function buildSqliteTemplate(
        Connection $connection,
        array $metadata,
        string $dbPath,
        string $templatePath,
    ): void {
        $connection->executeQuery('PRAGMA journal_mode = DELETE')->free();
        TestDatabaseCleaner::dropAllTables($connection);
        (new SchemaTool($this->entityManager))->createSchema($metadata);
        $connection->close();
        $this->removeSqliteSidecarFiles($dbPath);

        $tmpTemplatePath = $templatePath.'.'.getmypid().'.tmp';
        if (!copy($dbPath, $tmpTemplatePath)) {
            throw new \RuntimeException(sprintf('Could not copy SQLite schema "%s" to temp template "%s".', $dbPath, $tmpTemplatePath));
        }

        if (!@rename($tmpTemplatePath, $templatePath)) {
            @unlink($tmpTemplatePath);
            if (!$this->isUsableFile($templatePath)) {
                throw new \RuntimeException(sprintf('Could not promote temp SQLite template to "%s".', $templatePath));
            }
        }

        clearstatcache(true, $dbPath);
        clearstatcache(true, $templatePath);
    }

    private function isUsableFile(string $path): bool
    {
        if (!is_file($path)) {
            return false;
        }

        $size = filesize($path);

        return $size !== false && $size > 0;
    }

    private function removeSqliteSidecarFiles(string $dbPath): void
    {
        foreach (['-wal', '-shm', '-journal'] as $suffix) {
            $sidecar = $dbPath.$suffix;
            if (is_file($sidecar)) {
                @unlink($sidecar);
            }
        }
    }

    private function applySqliteTestPragmas(Connection $connection): void
    {
        $connection->executeStatement('PRAGMA synchronous = OFF');
        $connection->executeQuery('PRAGMA journal_mode = MEMORY')->free();
        $connection->executeStatement('PRAGMA temp_store = MEMORY');
    }
}
