<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Milestone 12A: add annual_summary_cutoff_month and annual_summary_cutoff_day to carriers (defaults 12/31) and nullable override columns to facility.';
    }

    public function up(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('carriers')) {
            $carriersTable = $schema->getTable('carriers');
            if (!$carriersTable->hasColumn('annual_summary_cutoff_month')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE carriers ADD COLUMN annual_summary_cutoff_month SMALLINT DEFAULT 12 NOT NULL'
                    : 'ALTER TABLE carriers ADD annual_summary_cutoff_month SMALLINT DEFAULT 12 NOT NULL');
            }
            if (!$carriersTable->hasColumn('annual_summary_cutoff_day')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE carriers ADD COLUMN annual_summary_cutoff_day SMALLINT DEFAULT 31 NOT NULL'
                    : 'ALTER TABLE carriers ADD annual_summary_cutoff_day SMALLINT DEFAULT 31 NOT NULL');
            }
        }

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');
            if (!$facilityTable->hasColumn('annual_summary_cutoff_month')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE facility ADD COLUMN annual_summary_cutoff_month SMALLINT DEFAULT NULL'
                    : 'ALTER TABLE facility ADD annual_summary_cutoff_month SMALLINT DEFAULT NULL');
            }
            if (!$facilityTable->hasColumn('annual_summary_cutoff_day')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE facility ADD COLUMN annual_summary_cutoff_day SMALLINT DEFAULT NULL'
                    : 'ALTER TABLE facility ADD annual_summary_cutoff_day SMALLINT DEFAULT NULL');
            }
        }
    }

    public function down(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');
            if ($facilityTable->hasColumn('annual_summary_cutoff_day')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE facility DROP COLUMN annual_summary_cutoff_day'
                    : 'ALTER TABLE facility DROP annual_summary_cutoff_day');
            }
            if ($facilityTable->hasColumn('annual_summary_cutoff_month')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE facility DROP COLUMN annual_summary_cutoff_month'
                    : 'ALTER TABLE facility DROP annual_summary_cutoff_month');
            }
        }

        if ($schema->hasTable('carriers')) {
            $carriersTable = $schema->getTable('carriers');
            if ($carriersTable->hasColumn('annual_summary_cutoff_day')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE carriers DROP COLUMN annual_summary_cutoff_day'
                    : 'ALTER TABLE carriers DROP annual_summary_cutoff_day');
            }
            if ($carriersTable->hasColumn('annual_summary_cutoff_month')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE carriers DROP COLUMN annual_summary_cutoff_month'
                    : 'ALTER TABLE carriers DROP annual_summary_cutoff_month');
            }
        }
    }
}
