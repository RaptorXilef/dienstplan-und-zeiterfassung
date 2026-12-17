<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Milestone 13A: add account offboarding lifecycle & retention columns (access_end_date, deactivated_at, deactivation_reason, scheduled_deletion_at, anonymized_at) to app_user.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('app_user')) {
            return;
        }

        $table = $schema->getTable('app_user');
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if (!$table->hasColumn('access_end_date')) {
            $this->addSql($isSqlite
                ? 'ALTER TABLE app_user ADD COLUMN access_end_date DATE DEFAULT NULL'
                : 'ALTER TABLE app_user ADD access_end_date DATE DEFAULT NULL');
        }

        if (!$table->hasColumn('deactivated_at')) {
            $this->addSql($isSqlite
                ? 'ALTER TABLE app_user ADD COLUMN deactivated_at DATETIME DEFAULT NULL'
                : 'ALTER TABLE app_user ADD deactivated_at DATETIME DEFAULT NULL');
        }

        if (!$table->hasColumn('deactivation_reason')) {
            $this->addSql($isSqlite
                ? 'ALTER TABLE app_user ADD COLUMN deactivation_reason VARCHAR(255) DEFAULT NULL'
                : 'ALTER TABLE app_user ADD deactivation_reason VARCHAR(255) DEFAULT NULL');
        }

        if (!$table->hasColumn('scheduled_deletion_at')) {
            $this->addSql($isSqlite
                ? 'ALTER TABLE app_user ADD COLUMN scheduled_deletion_at DATE DEFAULT NULL'
                : 'ALTER TABLE app_user ADD scheduled_deletion_at DATE DEFAULT NULL');
        }

        if (!$table->hasColumn('anonymized_at')) {
            $this->addSql($isSqlite
                ? 'ALTER TABLE app_user ADD COLUMN anonymized_at DATETIME DEFAULT NULL'
                : 'ALTER TABLE app_user ADD anonymized_at DATETIME DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('app_user')) {
            return;
        }

        $table = $schema->getTable('app_user');
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        foreach (['anonymized_at', 'scheduled_deletion_at', 'deactivation_reason', 'deactivated_at', 'access_end_date'] as $column) {
            if ($table->hasColumn($column)) {
                $this->addSql($isSqlite
                    ? sprintf('ALTER TABLE app_user DROP COLUMN %s', $column)
                    : sprintf('ALTER TABLE app_user DROP %s', $column));
            }
        }
    }
}
