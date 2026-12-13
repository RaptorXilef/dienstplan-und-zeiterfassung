<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class BrowserSetupWorkflowTest extends WebTestCase
{
    private ?string $previousEnvToken = null;
    private ?string $previousServerToken = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousEnvToken = isset($_ENV['APP_SETUP_TOKEN']) && is_string($_ENV['APP_SETUP_TOKEN']) ? $_ENV['APP_SETUP_TOKEN'] : null;
        $this->previousServerToken = isset($_SERVER['APP_SETUP_TOKEN']) && is_string($_SERVER['APP_SETUP_TOKEN']) ? $_SERVER['APP_SETUP_TOKEN'] : null;
        $_ENV['APP_SETUP_TOKEN'] = '';
        $_SERVER['APP_SETUP_TOKEN'] = '';
    }

    protected function tearDown(): void
    {
        $_ENV['APP_SETUP_TOKEN'] = $this->previousEnvToken ?? '';
        $_SERVER['APP_SETUP_TOKEN'] = $this->previousServerToken ?? '';

        parent::tearDown();
    }

    public function testCompleteBrowserSetupMigratesCreatesSuperAdminAndHardLocksSetup(): void
    {
        $client = $this->bootWithEmptyDatabase();

        // 1. GET /login renders cleanly without crashing and shows setup notice banner
        $loginCrawler = $client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Ersteinrichtung erforderlich');
        self::assertGreaterThan(0, $loginCrawler->filter('a[href="/setup"]')->count());

        // 2. GET /setup shows Step 1 (tables missing) and Step 2 waiting
        $setupCrawler = $client->request('GET', '/setup');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Datenbank-Tabellen fehlen');
        self::assertSelectorTextContains('body', 'Wartet auf Schritt 1');

        // 3. POST /setup/migrate runs all pending Doctrine migrations cleanly
        $migrateForm = $setupCrawler->selectButton('Datenbank-Tabellen anlegen / Migrationen ausfuehren')->form();
        $client->submit($migrateForm);
        self::assertResponseRedirects('/setup');

        $setupAfterMigrate = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kein aktiver Superadmin vorhanden');
        self::assertSelectorTextContains('body', 'Ersten Superadmin anlegen');

        // 4. POST /setup/create-superadmin creates the initial ROLE_SUPER_ADMIN
        $createForm = $setupAfterMigrate->selectButton('Ersten Superadmin anlegen')->form([
            'email' => 'initial-super@example.test',
            'display_name' => 'Initial Superadmin',
            'password' => 'StrongSetupPassword2026!',
            'confirm_password' => 'StrongSetupPassword2026!',
        ]);
        $client->submit($createForm);
        self::assertResponseRedirects('/login');

        $loginAfterSetup = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Der erste Superadmin wurde erfolgreich angelegt');
        self::assertSame(0, $loginAfterSetup->filter('a[href="/setup"]')->count());

        // Verify user & audit entry exist
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $createdUser = $userRepo->findByEmail('initial-super@example.test');
        self::assertNotNull($createdUser);
        self::assertTrue($createdUser->isSuperAdmin());
        self::assertTrue($createdUser->isActive());

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $auditEntries = $auditRepo->findLatest(10, SecurityAuditAction::SuperAdminCreatedViaBrowserSetup->value);
        self::assertCount(1, $auditEntries);
        self::assertSame($createdUser->getIdString(), $auditEntries[0]->getTargetId());

        // 5. Hard Auto-Lock: GET /setup and POST /setup/* immediately return 404 Not Found
        $client->request('GET', '/setup');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $client->request('POST', '/setup/migrate', ['_token' => 'any']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $client->request('POST', '/setup/create-superadmin', ['_token' => 'any']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testSetupTokenEnforcementRejectsWrongTokenAndAcceptsValidToken(): void
    {
        $validToken = 'browser-setup-token-2026-abcdef';
        $_ENV['APP_SETUP_TOKEN'] = $validToken;
        $_SERVER['APP_SETUP_TOKEN'] = $validToken;

        $client = $this->bootWithEmptyDatabase();

        // 1. Wrong token on POST /setup/migrate is rejected with zero side effects
        $setupCrawler = $client->request('GET', '/setup');
        self::assertResponseIsSuccessful();

        $migrateFormWrong = $setupCrawler->selectButton('Datenbank-Tabellen anlegen / Migrationen ausfuehren')->form([
            'setup_token' => 'wrong-token-value',
        ]);
        $client->submit($migrateFormWrong);
        self::assertResponseRedirects('/setup');

        $afterWrongToken = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Setup-Token ist ungueltig');
        self::assertSelectorTextContains('body', 'Datenbank-Tabellen fehlen');

        // 2. Valid token succeeds for migration
        $migrateFormValid = $afterWrongToken->selectButton('Datenbank-Tabellen anlegen / Migrationen ausfuehren')->form([
            'setup_token' => $validToken,
        ]);
        $client->submit($migrateFormValid);
        self::assertResponseRedirects('/setup');

        $afterMigrate = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kein aktiver Superadmin vorhanden');

        // 3. Wrong token on POST /setup/create-superadmin is rejected
        $createFormWrong = $afterMigrate->selectButton('Ersten Superadmin anlegen')->form([
            'setup_token' => 'wrong-token-value',
            'email' => 'token-super@example.test',
            'display_name' => 'Token Superadmin',
            'password' => 'StrongSetupPassword2026!',
            'confirm_password' => 'StrongSetupPassword2026!',
        ]);
        $client->submit($createFormWrong);
        self::assertResponseRedirects('/setup');

        $afterWrongCreate = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Setup-Token ist ungueltig');

        // 4. Valid token creates SuperAdmin and auto-locks /setup
        $createFormValid = $afterWrongCreate->selectButton('Ersten Superadmin anlegen')->form([
            'setup_token' => $validToken,
            'email' => 'token-super@example.test',
            'display_name' => 'Token Superadmin',
            'password' => 'StrongSetupPassword2026!',
            'confirm_password' => 'StrongSetupPassword2026!',
        ]);
        $client->submit($createFormValid);
        self::assertResponseRedirects('/login');

        $client->request('GET', '/setup');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    private function bootWithEmptyDatabase(): KernelBrowser
    {
        static::ensureKernelShutdown();
        $client = static::createClient();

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
}
