<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Identity\Application\SystemOperations\SetupState;
use App\Identity\Infrastructure\SystemOperations\SetupStateDetector;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

final class SetupStateDetectorTest extends TestCase
{
    public function testDetectsTablesMissingOnEmptyDatabase(): void
    {
        $connection = $this->createInMemoryConnection();

        self::assertSame(SetupState::TablesMissing, (new SetupStateDetector($connection))->detect());
    }

    public function testDetectsNoSuperAdminWhenAppUserTableIsEmpty(): void
    {
        $connection = $this->createInMemoryConnectionWithAppUserTable();

        self::assertSame(SetupState::NoSuperAdmin, (new SetupStateDetector($connection))->detect());
    }

    public function testDetectsNoSuperAdminWhenOnlyInactiveOrLowerRoleUsersExist(): void
    {
        $connection = $this->createInMemoryConnectionWithAppUserTable();
        $connection->insert('app_user', [
            'id' => '0195a000-0000-7000-8000-000000000001',
            'roles' => '["ROLE_SUPER_ADMIN"]',
            'is_active' => 0,
        ]);
        $connection->insert('app_user', [
            'id' => '0195a000-0000-7000-8000-000000000002',
            'roles' => '["ROLE_ADMIN"]',
            'is_active' => 1,
        ]);

        self::assertSame(SetupState::NoSuperAdmin, (new SetupStateDetector($connection))->detect());
    }

    public function testDetectsInitializedWhenActiveSuperAdminExists(): void
    {
        $connection = $this->createInMemoryConnectionWithAppUserTable();
        $connection->insert('app_user', [
            'id' => '0195a000-0000-7000-8000-000000000003',
            'roles' => '["ROLE_SUPER_ADMIN"]',
            'is_active' => 1,
        ]);

        self::assertSame(SetupState::Initialized, (new SetupStateDetector($connection))->detect());
    }

    public function testDetectsDatabaseUnreachableWithoutLeakingCredentials(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getParams')->willReturn([
            'driver' => 'pdo_mysql',
            'password' => 'TopSecretDbPassword99!',
        ]);
        $connection->method('createSchemaManager')->willThrowException(
            new \RuntimeException('SQLSTATE[HY000] [1045] Access denied for user root with TopSecretDbPassword99!'),
        );

        $detector = new SetupStateDetector($connection);
        $result = $detector->detectDetailed();

        self::assertSame(SetupState::DatabaseUnreachable, $result->state);
        self::assertSame('pdo_mysql', $result->driverName);
        self::assertNotNull($result->safeDiagnostic);
        self::assertStringNotContainsString('TopSecretDbPassword99!', $result->safeDiagnostic);
    }

    private function createInMemoryConnection(): Connection
    {
        return DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
    }

    private function createInMemoryConnectionWithAppUserTable(): Connection
    {
        $connection = $this->createInMemoryConnection();
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE app_user (
                id VARCHAR(36) NOT NULL,
                roles CLOB NOT NULL,
                is_active BOOLEAN NOT NULL,
                PRIMARY KEY (id)
            )
        SQL);

        return $connection;
    }
}
