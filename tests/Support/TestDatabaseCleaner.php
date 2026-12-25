<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final class TestDatabaseCleaner
{
    /**
     * Executes a callback with foreign key checks temporarily disabled for the active platform.
     *
     * @param callable(): void $callback
     */
    public static function withForeignKeysDisabled(Connection $connection, callable $callback): void
    {
        $platform = $connection->getDatabasePlatform();

        if ($platform instanceof SQLitePlatform) {
            $connection->executeStatement('PRAGMA foreign_keys = OFF');
            try {
                $callback();
            } finally {
                $connection->executeStatement('PRAGMA foreign_keys = ON');
            }

            return;
        }

        if ($platform instanceof AbstractMySQLPlatform) {
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
            try {
                $callback();
            } finally {
                $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
            }

            return;
        }

        $callback();
    }

    /**
     * Drops all tables in the currently connected test database across SQLite and MySQL/MariaDB.
     */
    public static function dropAllTables(Connection $connection): void
    {
        $schemaManager = $connection->createSchemaManager();
        $tables = $schemaManager->introspectTableNames();

        if ($tables === []) {
            return;
        }

        self::withForeignKeysDisabled($connection, static function () use ($schemaManager, $tables): void {
            foreach ($tables as $tableName) {
                $schemaManager->dropTable($tableName->getUnqualifiedName()->getValue());
            }
        });
    }
}
