<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 17E: Add theme_preference column to app_user for 3-way Dark Mode persistence.';
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($schema->hasTable('app_user')) {
            $userTable = $schema->getTable('app_user');

            if (!$userTable->hasColumn('theme_preference')) {
                if ($platform instanceof AbstractMySQLPlatform) {
                    $this->addSql("ALTER TABLE app_user ADD theme_preference VARCHAR(16) DEFAULT 'system' NOT NULL");
                } elseif ($platform instanceof SQLitePlatform) {
                    $this->addSql("ALTER TABLE app_user ADD COLUMN theme_preference VARCHAR(16) DEFAULT 'system' NOT NULL");
                } else {
                    $this->addSql("ALTER TABLE app_user ADD theme_preference VARCHAR(16) DEFAULT 'system' NOT NULL");
                }
            }
        }
    }

    public function down(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($schema->hasTable('app_user')) {
            $userTable = $schema->getTable('app_user');

            if ($userTable->hasColumn('theme_preference')) {
                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? 'ALTER TABLE app_user DROP theme_preference'
                    : 'ALTER TABLE app_user DROP COLUMN theme_preference');
            }
        }
    }
}
