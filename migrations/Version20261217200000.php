<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Milestone 13B: create audit-safe overtime_credits table for manual overtime credits granted and revoked by facility management.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('overtime_credits')) {
            return;
        }

        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($isSqlite) {
            $this->addSql(
                'CREATE TABLE overtime_credits ('
                .'id VARCHAR(36) NOT NULL, '
                .'facility_id VARCHAR(36) NOT NULL, '
                .'staff_id VARCHAR(36) NOT NULL, '
                .'credit_date DATE NOT NULL, '
                .'minutes INTEGER NOT NULL, '
                .'reason_preset VARCHAR(120) NOT NULL, '
                .'reason VARCHAR(500) NOT NULL, '
                .'granted_by_user_id VARCHAR(36) NOT NULL, '
                .'granted_by_name VARCHAR(180) NOT NULL, '
                .'granted_at DATETIME NOT NULL, '
                .'revoked_at DATETIME DEFAULT NULL, '
                .'revoked_by_user_id VARCHAR(36) DEFAULT NULL, '
                .'revoked_by_name VARCHAR(180) DEFAULT NULL, '
                .'revocation_reason VARCHAR(500) DEFAULT NULL, '
                .'PRIMARY KEY (id))',
            );
            $this->addSql('CREATE INDEX idx_overtime_credits_facility_date ON overtime_credits (facility_id, credit_date)');
            $this->addSql('CREATE INDEX idx_overtime_credits_facility_staff_date ON overtime_credits (facility_id, staff_id, credit_date)');
        } else {
            $this->addSql(
                'CREATE TABLE overtime_credits ('
                .'id VARCHAR(36) NOT NULL, '
                .'facility_id VARCHAR(36) NOT NULL, '
                .'staff_id VARCHAR(36) NOT NULL, '
                .'credit_date DATE NOT NULL, '
                .'minutes INT NOT NULL, '
                .'reason_preset VARCHAR(120) NOT NULL, '
                .'reason VARCHAR(500) NOT NULL, '
                .'granted_by_user_id VARCHAR(36) NOT NULL, '
                .'granted_by_name VARCHAR(180) NOT NULL, '
                .'granted_at DATETIME NOT NULL, '
                .'revoked_at DATETIME DEFAULT NULL, '
                .'revoked_by_user_id VARCHAR(36) DEFAULT NULL, '
                .'revoked_by_name VARCHAR(180) DEFAULT NULL, '
                .'revocation_reason VARCHAR(500) DEFAULT NULL, '
                .'INDEX idx_overtime_credits_facility_date (facility_id, credit_date), '
                .'INDEX idx_overtime_credits_facility_staff_date (facility_id, staff_id, credit_date), '
                .'PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            );
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('overtime_credits')) {
            return;
        }

        $this->addSql('DROP TABLE overtime_credits');
    }
}
