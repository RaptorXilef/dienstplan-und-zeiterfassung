<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 23-1: Add timesheet_signatures immutable append-only table and per-organization/standalone EES signature visibility flags.';
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $isMysql = $platform instanceof AbstractMySQLPlatform;

        if ($schema->hasTable('carriers')) {
            $carriersTable = $schema->getTable('carriers');
            if (!$carriersTable->hasColumn('ees_visible_to_carrier')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE carriers ADD ees_visible_to_carrier TINYINT(1) DEFAULT 1 NOT NULL'
                    : 'ALTER TABLE carriers ADD COLUMN ees_visible_to_carrier BOOLEAN DEFAULT 1 NOT NULL');
            }
            if (!$carriersTable->hasColumn('ees_visible_to_regional_lead')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE carriers ADD ees_visible_to_regional_lead TINYINT(1) DEFAULT 0 NOT NULL'
                    : 'ALTER TABLE carriers ADD COLUMN ees_visible_to_regional_lead BOOLEAN DEFAULT 0 NOT NULL');
            }
            if (!$carriersTable->hasColumn('ees_visible_to_facility_lead')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE carriers ADD ees_visible_to_facility_lead TINYINT(1) DEFAULT 0 NOT NULL'
                    : 'ALTER TABLE carriers ADD COLUMN ees_visible_to_facility_lead BOOLEAN DEFAULT 0 NOT NULL');
            }
        }

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');
            if (!$facilityTable->hasColumn('ees_visible_to_facility_lead')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE facility ADD ees_visible_to_facility_lead TINYINT(1) DEFAULT 1 NOT NULL'
                    : 'ALTER TABLE facility ADD COLUMN ees_visible_to_facility_lead BOOLEAN DEFAULT 1 NOT NULL');
            }
        }

        if (!$schema->hasTable('timesheet_signatures')) {
            if ($isMysql) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE timesheet_signatures (
                        id VARCHAR(36) NOT NULL,
                        facility_id VARCHAR(36) NOT NULL,
                        staff_id VARCHAR(36) NOT NULL,
                        year INT NOT NULL,
                        month INT NOT NULL,
                        signer_user_id VARCHAR(36) DEFAULT NULL,
                        signer_name_snapshot VARCHAR(160) NOT NULL,
                        signed_at_utc DATETIME NOT NULL,
                        signed_timezone VARCHAR(64) DEFAULT 'Europe/Berlin' NOT NULL,
                        snapshot_version VARCHAR(16) DEFAULT 'v1' NOT NULL,
                        snapshot_hash_sha256 VARCHAR(64) NOT NULL,
                        snapshot_payload_encrypted LONGTEXT NOT NULL,
                        confirmation_text VARCHAR(255) NOT NULL,
                        signature_mode VARCHAR(24) NOT NULL,
                        signature_typed_name VARCHAR(160) DEFAULT NULL,
                        signature_image_filename VARCHAR(120) DEFAULT NULL,
                        revision INT DEFAULT 1 NOT NULL,
                        superseded_at DATETIME DEFAULT NULL,
                        INDEX idx_ts_sig_lookup (facility_id, staff_id, year, month, superseded_at),
                        INDEX idx_ts_sig_facility_month (facility_id, year, month),
                        PRIMARY KEY(id)
                    ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
                SQL);
            } else {
                $this->addSql(<<<'SQL'
                    CREATE TABLE timesheet_signatures (
                        id VARCHAR(36) NOT NULL,
                        facility_id VARCHAR(36) NOT NULL,
                        staff_id VARCHAR(36) NOT NULL,
                        year INTEGER NOT NULL,
                        month INTEGER NOT NULL,
                        signer_user_id VARCHAR(36) DEFAULT NULL,
                        signer_name_snapshot VARCHAR(160) NOT NULL,
                        signed_at_utc DATETIME NOT NULL,
                        signed_timezone VARCHAR(64) DEFAULT 'Europe/Berlin' NOT NULL,
                        snapshot_version VARCHAR(16) DEFAULT 'v1' NOT NULL,
                        snapshot_hash_sha256 VARCHAR(64) NOT NULL,
                        snapshot_payload_encrypted CLOB NOT NULL,
                        confirmation_text VARCHAR(255) NOT NULL,
                        signature_mode VARCHAR(24) NOT NULL,
                        signature_typed_name VARCHAR(160) DEFAULT NULL,
                        signature_image_filename VARCHAR(120) DEFAULT NULL,
                        revision INTEGER DEFAULT 1 NOT NULL,
                        superseded_at DATETIME DEFAULT NULL,
                        PRIMARY KEY(id)
                    )
                SQL);
                $this->addSql('CREATE INDEX idx_ts_sig_lookup ON timesheet_signatures (facility_id, staff_id, year, month, superseded_at)');
                $this->addSql('CREATE INDEX idx_ts_sig_facility_month ON timesheet_signatures (facility_id, year, month)');
            }
        }
    }

    public function down(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $isMysql = $platform instanceof AbstractMySQLPlatform;

        if ($schema->hasTable('timesheet_signatures')) {
            $this->addSql('DROP TABLE timesheet_signatures');
        }

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');
            if ($facilityTable->hasColumn('ees_visible_to_facility_lead')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE facility DROP ees_visible_to_facility_lead'
                    : 'ALTER TABLE facility DROP COLUMN ees_visible_to_facility_lead');
            }
        }

        if ($schema->hasTable('carriers')) {
            $carriersTable = $schema->getTable('carriers');
            if ($carriersTable->hasColumn('ees_visible_to_facility_lead')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE carriers DROP ees_visible_to_facility_lead'
                    : 'ALTER TABLE carriers DROP COLUMN ees_visible_to_facility_lead');
            }
            if ($carriersTable->hasColumn('ees_visible_to_regional_lead')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE carriers DROP ees_visible_to_regional_lead'
                    : 'ALTER TABLE carriers DROP COLUMN ees_visible_to_regional_lead');
            }
            if ($carriersTable->hasColumn('ees_visible_to_carrier')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE carriers DROP ees_visible_to_carrier'
                    : 'ALTER TABLE carriers DROP COLUMN ees_visible_to_carrier');
            }
        }
    }
}
