<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 20-3: Add facility.lead_approval_required and facility_lead_approvers pivot table for configurable lead approval chain.';
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');
            if (!$facilityTable->hasColumn('lead_approval_required')) {
                if ($platform instanceof AbstractMySQLPlatform) {
                    $this->addSql('ALTER TABLE facility ADD lead_approval_required TINYINT(1) DEFAULT 0 NOT NULL');
                } elseif ($platform instanceof SQLitePlatform) {
                    $this->addSql('ALTER TABLE facility ADD COLUMN lead_approval_required BOOLEAN DEFAULT 0 NOT NULL');
                } else {
                    $this->addSql('ALTER TABLE facility ADD COLUMN lead_approval_required BOOLEAN DEFAULT 0 NOT NULL');
                }
            }
        }

        if (!$schema->hasTable('facility_lead_approvers')) {
            if ($platform instanceof AbstractMySQLPlatform) {
                $this->addSql(
                    'CREATE TABLE facility_lead_approvers (facility_id VARCHAR(36) NOT NULL, user_id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, INDEX idx_facility_lead_approvers_user (user_id), PRIMARY KEY (facility_id, user_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB',
                );
            } else {
                $this->addSql(
                    'CREATE TABLE facility_lead_approvers (facility_id VARCHAR(36) NOT NULL, user_id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (facility_id, user_id))',
                );
                $this->addSql('CREATE INDEX idx_facility_lead_approvers_user ON facility_lead_approvers (user_id)');
            }
        }
    }

    public function down(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($schema->hasTable('facility_lead_approvers')) {
            $this->addSql('DROP TABLE facility_lead_approvers');
        }

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');
            if ($facilityTable->hasColumn('lead_approval_required')) {
                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? 'ALTER TABLE facility DROP lead_approval_required'
                    : 'ALTER TABLE facility DROP COLUMN lead_approval_required');
            }
        }
    }
}
