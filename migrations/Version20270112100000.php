<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 30G: Add facility.default_team_presence_filter and time_tracking_alert_acknowledgments
 * table (MariaDB/MySQL and SQLite).
 */
final class Version20270112100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 30G: Add default_team_presence_filter to facility and create time_tracking_alert_acknowledgments table.';
    }

    public function up(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->upSqlite($schema);

            return;
        }

        $this->upMySql($schema);
    }

    public function down(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->downSqlite($schema);

            return;
        }

        $this->downMySql($schema);
    }

    private function upMySql(Schema $schema): void
    {
        if ($schema->hasTable('facility') && !$schema->getTable('facility')->hasColumn('default_team_presence_filter')) {
            $this->addSql("ALTER TABLE facility ADD default_team_presence_filter VARCHAR(24) DEFAULT 'present_only' NOT NULL");
        }

        if (!$schema->hasTable('time_tracking_alert_acknowledgments')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE time_tracking_alert_acknowledgments (
                    id VARCHAR(36) NOT NULL,
                    facility_id VARCHAR(36) NOT NULL,
                    alert_key VARCHAR(64) NOT NULL,
                    acknowledged_by_user_id VARCHAR(36) NOT NULL,
                    acknowledged_at_utc DATETIME NOT NULL,
                    UNIQUE INDEX uniq_tt_alert_ack_facility_key (facility_id, alert_key),
                    INDEX idx_tt_alert_ack_facility (facility_id),
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4
            SQL);
        }
    }

    private function downMySql(Schema $schema): void
    {
        if ($schema->hasTable('time_tracking_alert_acknowledgments')) {
            $this->addSql('DROP TABLE time_tracking_alert_acknowledgments');
        }

        if ($schema->hasTable('facility') && $schema->getTable('facility')->hasColumn('default_team_presence_filter')) {
            $this->addSql('ALTER TABLE facility DROP COLUMN default_team_presence_filter');
        }
    }

    private function upSqlite(Schema $schema): void
    {
        if ($schema->hasTable('facility') && !$schema->getTable('facility')->hasColumn('default_team_presence_filter')) {
            $this->addSql("ALTER TABLE facility ADD COLUMN default_team_presence_filter VARCHAR(24) DEFAULT 'present_only' NOT NULL");
        }

        if (!$schema->hasTable('time_tracking_alert_acknowledgments')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE time_tracking_alert_acknowledgments (
                    id VARCHAR(36) NOT NULL,
                    facility_id VARCHAR(36) NOT NULL,
                    alert_key VARCHAR(64) NOT NULL,
                    acknowledged_by_user_id VARCHAR(36) NOT NULL,
                    acknowledged_at_utc DATETIME NOT NULL,
                    PRIMARY KEY (id)
                )
            SQL);
            $this->addSql('CREATE UNIQUE INDEX uniq_tt_alert_ack_facility_key ON time_tracking_alert_acknowledgments (facility_id, alert_key)');
            $this->addSql('CREATE INDEX idx_tt_alert_ack_facility ON time_tracking_alert_acknowledgments (facility_id)');
        }
    }

    private function downSqlite(Schema $schema): void
    {
        if ($schema->hasTable('time_tracking_alert_acknowledgments')) {
            $this->addSql('DROP TABLE time_tracking_alert_acknowledgments');
        }

        if ($schema->hasTable('facility') && $schema->getTable('facility')->hasColumn('default_team_presence_filter')) {
            $this->addSql('ALTER TABLE facility DROP COLUMN default_team_presence_filter');
        }
    }
}
