<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Milestone 14E: Remove obsolete facility.storage_mode column (database-only runtime)
 * and add AES-256-GCM encrypted export_zip_password_encrypted columns to carriers and facility.
 */
final class Version20261218150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop facility.storage_mode and add export_zip_password_encrypted to carriers and facility';
    }

    public function up(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');
            if ($facilityTable->hasColumn('storage_mode')) {
                if ($isSqlite) {
                    $this->addSql('ALTER TABLE facility DROP COLUMN storage_mode');
                } else {
                    $this->addSql('ALTER TABLE facility DROP storage_mode');
                }
            }

            if (!$facilityTable->hasColumn('export_zip_password_encrypted')) {
                if ($isSqlite) {
                    $this->addSql('ALTER TABLE facility ADD COLUMN export_zip_password_encrypted CLOB DEFAULT NULL');
                } else {
                    $this->addSql('ALTER TABLE facility ADD export_zip_password_encrypted LONGTEXT DEFAULT NULL');
                }
            }
        }

        if ($schema->hasTable('carriers')) {
            $carriersTable = $schema->getTable('carriers');
            if (!$carriersTable->hasColumn('export_zip_password_encrypted')) {
                if ($isSqlite) {
                    $this->addSql('ALTER TABLE carriers ADD COLUMN export_zip_password_encrypted CLOB DEFAULT NULL');
                } else {
                    $this->addSql('ALTER TABLE carriers ADD export_zip_password_encrypted LONGTEXT DEFAULT NULL');
                }
            }
        }
    }

    public function down(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('carriers')) {
            $carriersTable = $schema->getTable('carriers');
            if ($carriersTable->hasColumn('export_zip_password_encrypted')) {
                if ($isSqlite) {
                    $this->addSql('ALTER TABLE carriers DROP COLUMN export_zip_password_encrypted');
                } else {
                    $this->addSql('ALTER TABLE carriers DROP export_zip_password_encrypted');
                }
            }
        }

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');
            if ($facilityTable->hasColumn('export_zip_password_encrypted')) {
                if ($isSqlite) {
                    $this->addSql('ALTER TABLE facility DROP COLUMN export_zip_password_encrypted');
                } else {
                    $this->addSql('ALTER TABLE facility DROP export_zip_password_encrypted');
                }
            }

            if (!$facilityTable->hasColumn('storage_mode')) {
                if ($isSqlite) {
                    $this->addSql("ALTER TABLE facility ADD COLUMN storage_mode VARCHAR(32) DEFAULT 'database' NOT NULL");
                } else {
                    $this->addSql("ALTER TABLE facility ADD storage_mode VARCHAR(32) DEFAULT 'database' NOT NULL");
                }
            }
        }
    }
}
