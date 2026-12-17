<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Milestone 10C.3: add early_start_reason and early_start_minutes to time_records, and revision_type to time_record_revisions.';
    }

    public function up(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('time_records')) {
            $recordsTable = $schema->getTable('time_records');
            if (!$recordsTable->hasColumn('early_start_reason')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE time_records ADD COLUMN early_start_reason VARCHAR(500) DEFAULT NULL'
                    : 'ALTER TABLE time_records ADD early_start_reason VARCHAR(500) DEFAULT NULL');
            }
            if (!$recordsTable->hasColumn('early_start_minutes')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE time_records ADD COLUMN early_start_minutes INTEGER DEFAULT 0 NOT NULL'
                    : 'ALTER TABLE time_records ADD early_start_minutes INT DEFAULT 0 NOT NULL');
            }
        }

        if ($schema->hasTable('time_record_revisions')) {
            $revisionsTable = $schema->getTable('time_record_revisions');
            if (!$revisionsTable->hasColumn('revision_type')) {
                $this->addSql($isSqlite
                    ? "ALTER TABLE time_record_revisions ADD COLUMN revision_type VARCHAR(40) DEFAULT 'retroactive_edit' NOT NULL"
                    : "ALTER TABLE time_record_revisions ADD revision_type VARCHAR(40) DEFAULT 'retroactive_edit' NOT NULL");
            }
        }
    }

    public function down(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('time_record_revisions')) {
            $revisionsTable = $schema->getTable('time_record_revisions');
            if ($revisionsTable->hasColumn('revision_type')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE time_record_revisions DROP COLUMN revision_type'
                    : 'ALTER TABLE time_record_revisions DROP revision_type');
            }
        }

        if ($schema->hasTable('time_records')) {
            $recordsTable = $schema->getTable('time_records');
            if ($recordsTable->hasColumn('early_start_minutes')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE time_records DROP COLUMN early_start_minutes'
                    : 'ALTER TABLE time_records DROP early_start_minutes');
            }
            if ($recordsTable->hasColumn('early_start_reason')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE time_records DROP COLUMN early_start_reason'
                    : 'ALTER TABLE time_records DROP early_start_reason');
            }
        }
    }
}
