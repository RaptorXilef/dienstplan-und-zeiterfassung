<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Milestone 13C: add schedule_publish_email_scope and allow_facility_schedule_email_scope_override to carriers, and nullable schedule_publish_email_scope_override to facility.';
    }

    public function up(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('carriers')) {
            $carriersTable = $schema->getTable('carriers');
            if (!$carriersTable->hasColumn('schedule_publish_email_scope')) {
                $this->addSql($isSqlite
                    ? "ALTER TABLE carriers ADD COLUMN schedule_publish_email_scope VARCHAR(32) DEFAULT 'own_only' NOT NULL"
                    : "ALTER TABLE carriers ADD schedule_publish_email_scope VARCHAR(32) DEFAULT 'own_only' NOT NULL");
            }
            if (!$carriersTable->hasColumn('allow_facility_schedule_email_scope_override')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE carriers ADD COLUMN allow_facility_schedule_email_scope_override BOOLEAN DEFAULT 1 NOT NULL'
                    : 'ALTER TABLE carriers ADD allow_facility_schedule_email_scope_override TINYINT(1) DEFAULT 1 NOT NULL');
            }
        }

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');
            if (!$facilityTable->hasColumn('schedule_publish_email_scope_override')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE facility ADD COLUMN schedule_publish_email_scope_override VARCHAR(32) DEFAULT NULL'
                    : 'ALTER TABLE facility ADD schedule_publish_email_scope_override VARCHAR(32) DEFAULT NULL');
            }
        }
    }

    public function down(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');
            if ($facilityTable->hasColumn('schedule_publish_email_scope_override')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE facility DROP COLUMN schedule_publish_email_scope_override'
                    : 'ALTER TABLE facility DROP schedule_publish_email_scope_override');
            }
        }

        if ($schema->hasTable('carriers')) {
            $carriersTable = $schema->getTable('carriers');
            if ($carriersTable->hasColumn('allow_facility_schedule_email_scope_override')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE carriers DROP COLUMN allow_facility_schedule_email_scope_override'
                    : 'ALTER TABLE carriers DROP allow_facility_schedule_email_scope_override');
            }
            if ($carriersTable->hasColumn('schedule_publish_email_scope')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE carriers DROP COLUMN schedule_publish_email_scope'
                    : 'ALTER TABLE carriers DROP schedule_publish_email_scope');
            }
        }
    }
}
