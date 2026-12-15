<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Milestone 10B: add facility.employees_can_view_team_schedule, shift_change_proposals.partner_work_date, and user_notifications table.';
    }

    public function up(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('facility') && !$schema->getTable('facility')->hasColumn('employees_can_view_team_schedule')) {
            if ($isSqlite) {
                $this->addSql('ALTER TABLE facility ADD COLUMN employees_can_view_team_schedule BOOLEAN DEFAULT 1 NOT NULL');
            } else {
                $this->addSql('ALTER TABLE facility ADD employees_can_view_team_schedule TINYINT(1) DEFAULT 1 NOT NULL AFTER spontaneous_overtime_alert_threshold_minutes');
            }
        }

        if ($schema->hasTable('shift_change_proposals') && !$schema->getTable('shift_change_proposals')->hasColumn('partner_work_date')) {
            if ($isSqlite) {
                $this->addSql('ALTER TABLE shift_change_proposals ADD COLUMN partner_work_date DATE DEFAULT NULL');
            } else {
                $this->addSql('ALTER TABLE shift_change_proposals ADD partner_work_date DATE DEFAULT NULL AFTER work_date');
            }
        }

        if (!$schema->hasTable('user_notifications')) {
            if ($isSqlite) {
                $this->addSql(
                    'CREATE TABLE user_notifications (id VARCHAR(36) NOT NULL, recipient_user_id VARCHAR(36) NOT NULL, facility_id VARCHAR(36) DEFAULT NULL, type VARCHAR(64) NOT NULL, title VARCHAR(200) NOT NULL, body CLOB NOT NULL, action_url VARCHAR(255) DEFAULT NULL, is_read BOOLEAN DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, read_at DATETIME DEFAULT NULL, PRIMARY KEY (id))'
                );
                $this->addSql('CREATE INDEX idx_user_notifications_recipient_read_created ON user_notifications (recipient_user_id, is_read, created_at)');
            } else {
                $this->addSql(
                    'CREATE TABLE user_notifications (id VARCHAR(36) NOT NULL, recipient_user_id VARCHAR(36) NOT NULL, facility_id VARCHAR(36) DEFAULT NULL, type VARCHAR(64) NOT NULL, title VARCHAR(200) NOT NULL, body LONGTEXT NOT NULL, action_url VARCHAR(255) DEFAULT NULL, is_read TINYINT(1) DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, read_at DATETIME DEFAULT NULL, INDEX idx_user_notifications_recipient_read_created (recipient_user_id, is_read, created_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
                );
            }
        }
    }

    public function down(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('user_notifications')) {
            $this->addSql('DROP TABLE user_notifications');
        }

        if ($schema->hasTable('shift_change_proposals') && $schema->getTable('shift_change_proposals')->hasColumn('partner_work_date')) {
            if ($isSqlite) {
                $this->addSql('ALTER TABLE shift_change_proposals DROP COLUMN partner_work_date');
            } else {
                $this->addSql('ALTER TABLE shift_change_proposals DROP partner_work_date');
            }
        }

        if ($schema->hasTable('facility') && $schema->getTable('facility')->hasColumn('employees_can_view_team_schedule')) {
            if ($isSqlite) {
                $this->addSql('ALTER TABLE facility DROP COLUMN employees_can_view_team_schedule');
            } else {
                $this->addSql('ALTER TABLE facility DROP employees_can_view_team_schedule');
            }
        }
    }
}
