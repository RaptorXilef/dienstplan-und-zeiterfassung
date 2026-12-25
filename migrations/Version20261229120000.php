<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 20-4: Add staff_transfers and staff_secondments tables for intra-organization staff mobility.';
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if (!$schema->hasTable('staff_transfers')) {
            if ($platform instanceof AbstractMySQLPlatform) {
                $this->addSql(
                    'CREATE TABLE staff_transfers (id VARCHAR(36) NOT NULL, carrier_id VARCHAR(36) NOT NULL, source_facility_id VARCHAR(36) NOT NULL, source_staff_id VARCHAR(36) NOT NULL, target_facility_id VARCHAR(36) NOT NULL, target_staff_id VARCHAR(36) NOT NULL, effective_date DATE NOT NULL, linked_user_id VARCHAR(36) DEFAULT NULL, user_relinked_at DATETIME DEFAULT NULL, note VARCHAR(255) DEFAULT NULL, created_by_user_id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, INDEX idx_staff_transfers_source (source_facility_id, source_staff_id), INDEX idx_staff_transfers_target (target_facility_id, target_staff_id), INDEX idx_staff_transfers_pending_relink (user_relinked_at, effective_date), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB',
                );
            } else {
                $this->addSql(
                    'CREATE TABLE staff_transfers (id VARCHAR(36) NOT NULL, carrier_id VARCHAR(36) NOT NULL, source_facility_id VARCHAR(36) NOT NULL, source_staff_id VARCHAR(36) NOT NULL, target_facility_id VARCHAR(36) NOT NULL, target_staff_id VARCHAR(36) NOT NULL, effective_date DATE NOT NULL, linked_user_id VARCHAR(36) DEFAULT NULL, user_relinked_at DATETIME DEFAULT NULL, note VARCHAR(255) DEFAULT NULL, created_by_user_id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id))',
                );
                $this->addSql('CREATE INDEX idx_staff_transfers_source ON staff_transfers (source_facility_id, source_staff_id)');
                $this->addSql('CREATE INDEX idx_staff_transfers_target ON staff_transfers (target_facility_id, target_staff_id)');
                $this->addSql('CREATE INDEX idx_staff_transfers_pending_relink ON staff_transfers (user_relinked_at, effective_date)');
            }
        }

        if (!$schema->hasTable('staff_secondments')) {
            if ($platform instanceof AbstractMySQLPlatform) {
                $this->addSql(
                    'CREATE TABLE staff_secondments (id VARCHAR(36) NOT NULL, carrier_id VARCHAR(36) NOT NULL, staff_id VARCHAR(36) NOT NULL, source_facility_id VARCHAR(36) NOT NULL, target_facility_id VARCHAR(36) NOT NULL, target_area_id VARCHAR(36) DEFAULT NULL, start_date DATE NOT NULL, end_date DATE NOT NULL, note VARCHAR(255) DEFAULT NULL, created_by_user_id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, cancelled_at DATETIME DEFAULT NULL, cancelled_by_user_id VARCHAR(36) DEFAULT NULL, INDEX idx_staff_secondments_source_range (source_facility_id, start_date, end_date), INDEX idx_staff_secondments_target_range (target_facility_id, start_date, end_date), INDEX idx_staff_secondments_staff_range (staff_id, start_date, end_date), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB',
                );
            } else {
                $this->addSql(
                    'CREATE TABLE staff_secondments (id VARCHAR(36) NOT NULL, carrier_id VARCHAR(36) NOT NULL, staff_id VARCHAR(36) NOT NULL, source_facility_id VARCHAR(36) NOT NULL, target_facility_id VARCHAR(36) NOT NULL, target_area_id VARCHAR(36) DEFAULT NULL, start_date DATE NOT NULL, end_date DATE NOT NULL, note VARCHAR(255) DEFAULT NULL, created_by_user_id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, cancelled_at DATETIME DEFAULT NULL, cancelled_by_user_id VARCHAR(36) DEFAULT NULL, PRIMARY KEY (id))',
                );
                $this->addSql('CREATE INDEX idx_staff_secondments_source_range ON staff_secondments (source_facility_id, start_date, end_date)');
                $this->addSql('CREATE INDEX idx_staff_secondments_target_range ON staff_secondments (target_facility_id, start_date, end_date)');
                $this->addSql('CREATE INDEX idx_staff_secondments_staff_range ON staff_secondments (staff_id, start_date, end_date)');
            }
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('staff_secondments')) {
            $this->addSql('DROP TABLE staff_secondments');
        }

        if ($schema->hasTable('staff_transfers')) {
            $this->addSql('DROP TABLE staff_transfers');
        }
    }
}
