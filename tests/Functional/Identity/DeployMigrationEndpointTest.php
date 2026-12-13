<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Contracts\Security\UserRole;
use App\Identity\Application\CreateUser\CreateUserCommand;
use App\Identity\Application\CreateUser\CreateUserHandler;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\SystemOperations\DeployRateLimiterInterface;
use App\Identity\Domain\SecurityAuditAction;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class DeployMigrationEndpointTest extends WebTestCase
{
    private const string VALID_DEPLOY_TOKEN = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private ?string $previousEnvToken = null;
    private ?string $previousServerToken = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousEnvToken = isset($_ENV['APP_DEPLOY_TOKEN']) && is_string($_ENV['APP_DEPLOY_TOKEN']) ? $_ENV['APP_DEPLOY_TOKEN'] : null;
        $this->previousServerToken = isset($_SERVER['APP_DEPLOY_TOKEN']) && is_string($_SERVER['APP_DEPLOY_TOKEN']) ? $_SERVER['APP_DEPLOY_TOKEN'] : null;
        $this->setDeployTokenEnv('');
    }

    protected function tearDown(): void
    {
        $this->setDeployTokenEnv($this->previousEnvToken ?? '');
        if ($this->previousServerToken !== null) {
            $_SERVER['APP_DEPLOY_TOKEN'] = $this->previousServerToken;
        }

        parent::tearDown();
    }

    public function testEndpointsReturn404WhenDeployTokenIsUnconfigured(): void
    {
        $this->setDeployTokenEnv('');
        $client = $this->bootWithEmptyDatabase();

        $client->request('POST', '/deploy/migrate');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $client->request('GET', '/deploy');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $client->request('POST', '/deploy', ['action' => 'status_preview']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testApiRejectsMissingOrWrongTokenAndRateLimitsSixthAttempt(): void
    {
        $this->setDeployTokenEnv(self::VALID_DEPLOY_TOKEN);
        $client = $this->bootWithEmptyDatabase();

        // 1st attempt: missing token -> 401
        $client->request('POST', '/deploy/migrate');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        $firstPayload = $this->decodeJsonResponse($client);
        self::assertFalse($firstPayload['ok']);
        self::assertSame('Unauthorized', $firstPayload['error']);
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control', ''));

        // Attempts 2..5: wrong token -> 401
        for ($attempt = 2; $attempt <= 5; ++$attempt) {
            $client->request('POST', '/deploy/migrate', [], [], [
                'HTTP_X_DEPLOY_TOKEN' => 'wrong-token-attempt-'.$attempt,
            ]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        }

        // 6th consecutive attempt -> 429 Too Many Requests with Retry-After header
        $client->request('POST', '/deploy/migrate', [], [], [
            'HTTP_X_DEPLOY_TOKEN' => 'wrong-token-attempt-6',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        $retryAfterHeader = $client->getResponse()->headers->get('Retry-After');
        self::assertNotNull($retryAfterHeader);
        self::assertGreaterThan(0, (int) $retryAfterHeader);

        $rateLimitPayload = $this->decodeJsonResponse($client);
        self::assertFalse($rateLimitPayload['ok']);
        self::assertSame('Too Many Requests', $rateLimitPayload['error']);
    }

    public function testApiDryRunReturnsPendingMigrationsWithoutCreatingTables(): void
    {
        $this->setDeployTokenEnv(self::VALID_DEPLOY_TOKEN);
        $client = $this->bootWithEmptyDatabase();

        $client->request(
            'POST',
            '/deploy/migrate',
            [],
            [],
            [
                'HTTP_X_DEPLOY_TOKEN' => self::VALID_DEPLOY_TOKEN,
                'CONTENT_TYPE' => 'application/json',
            ],
            json_encode(['dry_run' => true], JSON_THROW_ON_ERROR),
        );

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control', ''));

        $payload = $this->decodeJsonResponse($client);
        self::assertTrue($payload['ok']);
        self::assertTrue($payload['dry_run']);
        self::assertSame(0, $payload['executed_count']);
        self::assertSame([], $payload['executed_migrations']);
        self::assertGreaterThan(0, $payload['pending_count_after']);
        self::assertIsArray($payload['pending_migrations']);
        self::assertNotEmpty($payload['pending_migrations']);
        self::assertFalse($payload['cache_cleared']);

        /** @var Connection $connection */
        $connection = static::getContainer()->get(Connection::class);
        self::assertSame([], $connection->createSchemaManager()->listTableNames());
    }

    public function testApiMigratesEmptyDatabaseClearsCacheAuditsAndIsIdempotent(): void
    {
        $this->setDeployTokenEnv(self::VALID_DEPLOY_TOKEN);
        $client = $this->bootWithEmptyDatabase();

        // Execute migrations via X-Deploy-Token
        $client->request('POST', '/deploy/migrate', [], [], [
            'HTTP_X_DEPLOY_TOKEN' => self::VALID_DEPLOY_TOKEN,
            'HTTP_ACCEPT' => 'application/json',
        ]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control', ''));

        $firstPayload = $this->decodeJsonResponse($client);
        self::assertTrue($firstPayload['ok']);
        self::assertFalse($firstPayload['dry_run']);
        self::assertGreaterThan(0, $firstPayload['executed_count']);
        self::assertIsArray($firstPayload['executed_migrations']);
        self::assertCount($firstPayload['executed_count'], $firstPayload['executed_migrations']);
        self::assertSame(0, $firstPayload['pending_count_after']);
        self::assertTrue($firstPayload['cache_cleared']);
        self::assertIsString($firstPayload['timestamp']);
        self::assertNotSame('', $firstPayload['timestamp']);

        // Verify audit entry recorded without leaking token
        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $auditEntries = $auditRepo->findLatest(10, SecurityAuditAction::DeployMigrationsExecutedViaApi->value);
        self::assertCount(1, $auditEntries);
        $metadataJson = json_encode($auditEntries[0]->getMetadata(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::VALID_DEPLOY_TOKEN, $metadataJson);

        // Subsequent call via Authorization: Bearer + skip_cache_clear is idempotent
        $client->request(
            'POST',
            '/deploy/migrate?skip_cache_clear=1',
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer '.self::VALID_DEPLOY_TOKEN,
                'HTTP_ACCEPT' => 'application/json',
            ],
        );

        self::assertResponseIsSuccessful();
        $secondPayload = $this->decodeJsonResponse($client);
        self::assertTrue($secondPayload['ok']);
        self::assertFalse($secondPayload['dry_run']);
        self::assertSame(0, $secondPayload['executed_count']);
        self::assertSame([], $secondPayload['executed_migrations']);
        self::assertSame(0, $secondPayload['pending_count_after']);
        self::assertFalse($secondPayload['cache_cleared']);
    }

    public function testBrowserFallbackDoesNotLeakMetadataAndMigratesEvenWithStaleSessionCookie(): void
    {
        $this->setDeployTokenEnv(self::VALID_DEPLOY_TOKEN);
        $client = $this->bootWithEmptyDatabase();

        // Step 1: Migrate DB and log in a user to obtain a real authenticated session cookie
        $client->request('POST', '/deploy/migrate', [], [], [
            'HTTP_X_DEPLOY_TOKEN' => self::VALID_DEPLOY_TOKEN,
        ]);
        self::assertResponseIsSuccessful();

        /** @var CreateUserHandler $createUserHandler */
        $createUserHandler = static::getContainer()->get(CreateUserHandler::class);
        $createUserHandler->handle(new CreateUserCommand(
            email: 'stale-session-user@example.test',
            displayName: 'Stale Session User',
            plainPassword: 'StrongDeployTestPassword2026!',
            role: UserRole::SuperAdmin,
        ));

        $loginCrawler = $client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        $loginForm = $loginCrawler->selectButton('Anmelden')->form([
            '_username' => 'stale-session-user@example.test',
            '_password' => 'StrongDeployTestPassword2026!',
        ]);
        $client->submit($loginForm);
        self::assertResponseRedirects();

        // Step 2: Drop all tables (simulating unmigrated / incompatible app_user schema while browser still holds session cookie!)
        /** @var Connection $connection */
        $connection = static::getContainer()->get(Connection::class);
        $this->dropAllTables($connection);

        // Step 3: GET /deploy must succeed despite stale session cookie and must NOT leak migration versions
        $deployCrawler = $client->request('GET', '/deploy');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control', ''));
        $getHtml = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('DoctrineMigrations\\Version', $getHtml);
        self::assertStringNotContainsString('Noch offene Migrationen', $getHtml);

        // Step 4: Wrong token returns 401 and still does NOT leak migration names
        $wrongForm = $deployCrawler->selectButton('Status pruefen (Vorschau)')->form([
            'deploy_token' => 'invalid-browser-token',
        ]);
        $afterWrongCrawler = $client->submit($wrongForm);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertSelectorTextContains('body', 'Deploy-Token ist ungueltig');
        self::assertStringNotContainsString('DoctrineMigrations\\Version', (string) $client->getResponse()->getContent());

        // Step 4b: Valid token + Status Preview shows pending migrations without executing them
        $previewForm = $afterWrongCrawler->selectButton('Status pruefen (Vorschau)')->form([
            'deploy_token' => self::VALID_DEPLOY_TOKEN,
        ]);
        $afterPreviewCrawler = $client->submit($previewForm);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Status-Vorschau erfolgreich geladen');
        self::assertSelectorTextContains('body', 'Noch offene Migrationen');
        self::assertStringContainsString('DoctrineMigrations\\Version', (string) $client->getResponse()->getContent());

        // Step 5: Valid token + Migrate & Clear Cache succeeds despite stale session cookie
        $migrateForm = $afterPreviewCrawler->selectButton('Migrationen ausfuehren & Cache leeren')->form([
            'deploy_token' => self::VALID_DEPLOY_TOKEN,
        ]);
        $client->submit($migrateForm);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Datenbank-Migration(en) erfolgreich ausgefuehrt');
        self::assertSelectorTextContains('body', 'Zur Anmeldung');
        self::assertStringNotContainsString(self::VALID_DEPLOY_TOKEN, (string) $client->getResponse()->getContent());

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $browserAudit = $auditRepo->findLatest(10, SecurityAuditAction::DeployMigrationsExecutedViaBrowser->value);
        self::assertCount(1, $browserAudit);

        // Step 6: Clear Cache Only action via browser works and records audit entry
        $afterMigrateCrawler = $client->getCrawler();
        $cacheOnlyForm = $afterMigrateCrawler->selectButton('Nur App-Cache leeren')->form([
            'deploy_token' => self::VALID_DEPLOY_TOKEN,
        ]);
        $client->submit($cacheOnlyForm);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Anwendungs-Cache wurde erfolgreich geleert');

        $cacheAudit = $auditRepo->findLatest(10, SecurityAuditAction::DeployCacheClearedViaBrowser->value);
        self::assertCount(1, $cacheAudit);
    }

    private function bootWithEmptyDatabase(): KernelBrowser
    {
        static::ensureKernelShutdown();
        $client = static::createClient();

        /** @var DeployRateLimiterInterface $rateLimiter */
        $rateLimiter = static::getContainer()->get(DeployRateLimiterInterface::class);
        $rateLimiter->reset('127.0.0.1');
        $rateLimiter->reset('unknown');

        /** @var Connection $connection */
        $connection = static::getContainer()->get(Connection::class);
        $this->dropAllTables($connection);

        return $client;
    }

    private function dropAllTables(Connection $connection): void
    {
        $schemaManager = $connection->createSchemaManager();
        $tables = $schemaManager->listTableNames();

        if ($tables === []) {
            return;
        }

        $connection->executeStatement('PRAGMA foreign_keys = OFF');
        try {
            foreach ($tables as $tableName) {
                $schemaManager->dropTable($tableName);
            }
        } finally {
            $connection->executeStatement('PRAGMA foreign_keys = ON');
        }
    }

    private function setDeployTokenEnv(string $value): void
    {
        $_ENV['APP_DEPLOY_TOKEN'] = $value;
        $_SERVER['APP_DEPLOY_TOKEN'] = $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonResponse(KernelBrowser $client): array
    {
        $content = (string) $client->getResponse()->getContent();
        $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /* @var array<string, mixed> $decoded */
        return $decoded;
    }
}
