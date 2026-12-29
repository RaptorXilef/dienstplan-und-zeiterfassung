<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create shift_change_proposals table for shift swaps, sick-leave coverage, and shift extensions.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('shift_change_proposals')) {
            return;
        }

        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql(<<<'SQL'
                CREATE TABLE shift_change_proposals (
                    id VARCHAR(36) NOT NULL,
                    facility_id VARCHAR(36) NOT NULL,
                    work_date DATE NOT NULL,
                    type VARCHAR(32) NOT NULL,
                    status VARCHAR(32) NOT NULL,
                    initiator_staff_id VARCHAR(36) NOT NULL,
                    initiator_user_id VARCHAR(36) NOT NULL,
                    partner_staff_id VARCHAR(36) DEFAULT NULL,
                    initiator_original_summary VARCHAR(160) NOT NULL,
                    initiator_proposed_block1_json CLOB NOT NULL,
                    initiator_proposed_block2_json CLOB DEFAULT NULL,
                    partner_original_summary VARCHAR(160) DEFAULT NULL,
                    partner_proposed_block1_json CLOB DEFAULT NULL,
                    partner_proposed_block2_json CLOB DEFAULT NULL,
                    reason CLOB DEFAULT NULL,
                    initiator_accepted_at DATETIME NOT NULL,
                    partner_accepted_at DATETIME DEFAULT NULL,
                    partner_accepted_by_user_id VARCHAR(36) DEFAULT NULL,
                    approved_by_user_id VARCHAR(36) DEFAULT NULL,
                    approved_by_display_name VARCHAR(160) DEFAULT NULL,
                    decision_reason CLOB DEFAULT NULL,
                    decided_at DATETIME DEFAULT NULL,
                    coverage_warning_summary CLOB DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    PRIMARY KEY (id)
                )
            SQL);
            $this->addSql('CREATE INDEX idx_shift_change_facility_status ON shift_change_proposals (facility_id, status)');
            $this->addSql('CREATE INDEX idx_shift_change_facility_date ON shift_change_proposals (facility_id, work_date)');
            $this->addSql('CREATE INDEX idx_shift_change_facility_initiator ON shift_change_proposals (facility_id, initiator_staff_id)');
            $this->addSql('CREATE INDEX idx_shift_change_facility_partner ON shift_change_proposals (facility_id, partner_staff_id)');

            return;
        }

        $this->addSql(<<<'SQL'
            CREATE TABLE shift_change_proposals (
                id VARCHAR(36) NOT NULL,
                facility_id VARCHAR(36) NOT NULL,
                work_date DATE NOT NULL,
                type VARCHAR(32) NOT NULL,
                status VARCHAR(32) NOT NULL,
                initiator_staff_id VARCHAR(36) NOT NULL,
                initiator_user_id VARCHAR(36) NOT NULL,
                partner_staff_id VARCHAR(36) DEFAULT NULL,
                initiator_original_summary VARCHAR(160) NOT NULL,
                initiator_proposed_block1_json JSON NOT NULL,
                initiator_proposed_block2_json JSON DEFAULT NULL,
                partner_original_summary VARCHAR(160) DEFAULT NULL,
                partner_proposed_block1_json JSON DEFAULT NULL,
                partner_proposed_block2_json JSON DEFAULT NULL,
                reason LONGTEXT DEFAULT NULL,
                initiator_accepted_at DATETIME NOT NULL,
                partner_accepted_at DATETIME DEFAULT NULL,
                partner_accepted_by_user_id VARCHAR(36) DEFAULT NULL,
                approved_by_user_id VARCHAR(36) DEFAULT NULL,
                approved_by_display_name VARCHAR(160) DEFAULT NULL,
                decision_reason LONGTEXT DEFAULT NULL,
                decided_at DATETIME DEFAULT NULL,
                coverage_warning_summary LONGTEXT DEFAULT NULL,
                created_at DATETIME NOT NULL,
                INDEX idx_shift_change_facility_status (facility_id, status),
                INDEX idx_shift_change_facility_date (facility_id, work_date),
                INDEX idx_shift_change_facility_initiator (facility_id, initiator_staff_id),
                INDEX idx_shift_change_facility_partner (facility_id, partner_staff_id),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE shift_change_proposals');
    }
}
