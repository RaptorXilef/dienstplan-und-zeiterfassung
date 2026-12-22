<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222162000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 16J: Add proposed_ends_next_day flag to time_correction_requests for explicit overnight shift corrections.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('time_correction_requests')) {
            return;
        }

        $table = $schema->getTable('time_correction_requests');
        if ($table->hasColumn('proposed_ends_next_day')) {
            return;
        }

        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->addSql('ALTER TABLE time_correction_requests ADD proposed_ends_next_day TINYINT(1) DEFAULT 0 NOT NULL');

            return;
        }

        if ($platform instanceof SQLitePlatform) {
            $this->addSql('ALTER TABLE time_correction_requests ADD COLUMN proposed_ends_next_day BOOLEAN DEFAULT 0 NOT NULL');

            return;
        }

        $this->addSql('ALTER TABLE time_correction_requests ADD proposed_ends_next_day BOOLEAN DEFAULT FALSE NOT NULL');
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('time_correction_requests')) {
            return;
        }

        $table = $schema->getTable('time_correction_requests');
        if (!$table->hasColumn('proposed_ends_next_day')) {
            return;
        }

        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->addSql('ALTER TABLE time_correction_requests DROP proposed_ends_next_day');

            return;
        }

        $this->addSql('ALTER TABLE time_correction_requests DROP COLUMN proposed_ends_next_day');
    }
}
