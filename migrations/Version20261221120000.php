<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 16A: Add nullable preferred_start_page preference column to app_user.
 */
final class Version20261221120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add nullable preferred_start_page column to app_user';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('app_user')) {
            return;
        }

        $table = $schema->getTable('app_user');
        if ($table->hasColumn('preferred_start_page')) {
            return;
        }

        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
        if ($isSqlite) {
            $this->addSql('ALTER TABLE app_user ADD COLUMN preferred_start_page VARCHAR(64) DEFAULT NULL');
        } else {
            $this->addSql('ALTER TABLE app_user ADD preferred_start_page VARCHAR(64) DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('app_user')) {
            return;
        }

        $table = $schema->getTable('app_user');
        if (!$table->hasColumn('preferred_start_page')) {
            return;
        }

        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
        if ($isSqlite) {
            $this->addSql('ALTER TABLE app_user DROP COLUMN preferred_start_page');
        } else {
            $this->addSql('ALTER TABLE app_user DROP preferred_start_page');
        }
    }
}
