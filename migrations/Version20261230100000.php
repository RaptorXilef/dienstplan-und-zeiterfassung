<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 21-1: Add organization (carrier) and optional facility brand logo metadata and central logo placement order.';
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $isMysql = $platform instanceof AbstractMySQLPlatform;

        if ($schema->hasTable('carriers')) {
            $carriersTable = $schema->getTable('carriers');

            if (!$carriersTable->hasColumn('logo_filename')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE carriers ADD logo_filename VARCHAR(120) DEFAULT NULL'
                    : 'ALTER TABLE carriers ADD COLUMN logo_filename VARCHAR(120) DEFAULT NULL');
            }

            if (!$carriersTable->hasColumn('logo_updated_at')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE carriers ADD logo_updated_at DATETIME DEFAULT NULL'
                    : 'ALTER TABLE carriers ADD COLUMN logo_updated_at DATETIME DEFAULT NULL');
            }

            if (!$carriersTable->hasColumn('logo_placement_order')) {
                $this->addSql($isMysql
                    ? "ALTER TABLE carriers ADD logo_placement_order VARCHAR(32) DEFAULT 'carrier_left' NOT NULL"
                    : "ALTER TABLE carriers ADD COLUMN logo_placement_order VARCHAR(32) DEFAULT 'carrier_left' NOT NULL");
            }
        }

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');

            if (!$facilityTable->hasColumn('logo_filename')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE facility ADD logo_filename VARCHAR(120) DEFAULT NULL'
                    : 'ALTER TABLE facility ADD COLUMN logo_filename VARCHAR(120) DEFAULT NULL');
            }

            if (!$facilityTable->hasColumn('logo_updated_at')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE facility ADD logo_updated_at DATETIME DEFAULT NULL'
                    : 'ALTER TABLE facility ADD COLUMN logo_updated_at DATETIME DEFAULT NULL');
            }
        }
    }

    public function down(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $isMysql = $platform instanceof AbstractMySQLPlatform;

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');

            if ($facilityTable->hasColumn('logo_updated_at')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE facility DROP logo_updated_at'
                    : 'ALTER TABLE facility DROP COLUMN logo_updated_at');
            }

            if ($facilityTable->hasColumn('logo_filename')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE facility DROP logo_filename'
                    : 'ALTER TABLE facility DROP COLUMN logo_filename');
            }
        }

        if ($schema->hasTable('carriers')) {
            $carriersTable = $schema->getTable('carriers');

            if ($carriersTable->hasColumn('logo_placement_order')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE carriers DROP logo_placement_order'
                    : 'ALTER TABLE carriers DROP COLUMN logo_placement_order');
            }

            if ($carriersTable->hasColumn('logo_updated_at')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE carriers DROP logo_updated_at'
                    : 'ALTER TABLE carriers DROP COLUMN logo_updated_at');
            }

            if ($carriersTable->hasColumn('logo_filename')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE carriers DROP logo_filename'
                    : 'ALTER TABLE carriers DROP COLUMN logo_filename');
            }
        }
    }
}
