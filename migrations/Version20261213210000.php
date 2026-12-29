<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add optional live time tracking columns to facility and create time_records and append-only time_record_revisions tables.';
    }

    public function up(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            if ($schema->hasTable('facility')) {
                $facilityTable = $schema->getTable('facility');
                if (!$facilityTable->hasColumn('time_tracking_enabled')) {
                    $this->addSql('ALTER TABLE facility ADD COLUMN time_tracking_enabled BOOLEAN NOT NULL DEFAULT 0');
                }
                if (!$facilityTable->hasColumn('overtime_calculation_source')) {
                    $this->addSql("ALTER TABLE facility ADD COLUMN overtime_calculation_source VARCHAR(32) NOT NULL DEFAULT 'schedule'");
                }
            }

            if (!$schema->hasTable('time_records')) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE time_records (
                        id VARCHAR(36) NOT NULL,
                        facility_id VARCHAR(36) NOT NULL,
                        staff_id VARCHAR(36) NOT NULL,
                        work_date DATE NOT NULL,
                        status VARCHAR(32) NOT NULL,
                        segments_json CLOB NOT NULL,
                        breaks_json CLOB NOT NULL,
                        stamped_break_minutes INTEGER NOT NULL,
                        effective_break_minutes INTEGER NOT NULL,
                        gross_minutes INTEGER NOT NULL,
                        net_minutes INTEGER NOT NULL,
                        was_retroactively_edited BOOLEAN NOT NULL DEFAULT 0,
                        confirmation_status VARCHAR(40) NOT NULL,
                        employee_dispute_note CLOB DEFAULT NULL,
                        confirmed_at DATETIME DEFAULT NULL,
                        created_at DATETIME NOT NULL,
                        updated_at DATETIME NOT NULL,
                        PRIMARY KEY (id)
                    )
                SQL);
                $this->addSql('CREATE UNIQUE INDEX uniq_time_record_facility_staff_date ON time_records (facility_id, staff_id, work_date)');
                $this->addSql('CREATE INDEX idx_time_record_facility_date ON time_records (facility_id, work_date)');
                $this->addSql('CREATE INDEX idx_time_record_facility_staff ON time_records (facility_id, staff_id)');
            }

            if (!$schema->hasTable('time_record_revisions')) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE time_record_revisions (
                        id VARCHAR(36) NOT NULL,
                        time_record_id VARCHAR(36) NOT NULL,
                        facility_id VARCHAR(36) NOT NULL,
                        staff_id VARCHAR(36) NOT NULL,
                        work_date DATE NOT NULL,
                        edited_by_user_id VARCHAR(36) NOT NULL,
                        edited_by_display_name VARCHAR(160) NOT NULL,
                        edited_at DATETIME NOT NULL,
                        reason CLOB NOT NULL,
                        previous_snapshot_json CLOB DEFAULT NULL,
                        new_snapshot_json CLOB NOT NULL,
                        employee_decision VARCHAR(32) DEFAULT NULL,
                        employee_decision_note CLOB DEFAULT NULL,
                        employee_decided_at DATETIME DEFAULT NULL,
                        PRIMARY KEY (id)
                    )
                SQL);
                $this->addSql('CREATE INDEX idx_time_record_revision_record ON time_record_revisions (time_record_id)');
                $this->addSql('CREATE INDEX idx_time_record_revision_facility_date ON time_record_revisions (facility_id, work_date)');
            }

            return;
        }

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');
            if (!$facilityTable->hasColumn('time_tracking_enabled')) {
                $this->addSql('ALTER TABLE facility ADD time_tracking_enabled TINYINT(1) NOT NULL DEFAULT 0');
            }
            if (!$facilityTable->hasColumn('overtime_calculation_source')) {
                $this->addSql("ALTER TABLE facility ADD overtime_calculation_source VARCHAR(32) NOT NULL DEFAULT 'schedule'");
            }
        }

        if (!$schema->hasTable('time_records')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE time_records (
                    id VARCHAR(36) NOT NULL,
                    facility_id VARCHAR(36) NOT NULL,
                    staff_id VARCHAR(36) NOT NULL,
                    work_date DATE NOT NULL,
                    status VARCHAR(32) NOT NULL,
                    segments_json JSON NOT NULL,
                    breaks_json JSON NOT NULL,
                    stamped_break_minutes INT NOT NULL,
                    effective_break_minutes INT NOT NULL,
                    gross_minutes INT NOT NULL,
                    net_minutes INT NOT NULL,
                    was_retroactively_edited TINYINT(1) NOT NULL DEFAULT 0,
                    confirmation_status VARCHAR(40) NOT NULL,
                    employee_dispute_note LONGTEXT DEFAULT NULL,
                    confirmed_at DATETIME DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    UNIQUE INDEX uniq_time_record_facility_staff_date (facility_id, staff_id, work_date),
                    INDEX idx_time_record_facility_date (facility_id, work_date),
                    INDEX idx_time_record_facility_staff (facility_id, staff_id),
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        }

        if (!$schema->hasTable('time_record_revisions')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE time_record_revisions (
                    id VARCHAR(36) NOT NULL,
                    time_record_id VARCHAR(36) NOT NULL,
                    facility_id VARCHAR(36) NOT NULL,
                    staff_id VARCHAR(36) NOT NULL,
                    work_date DATE NOT NULL,
                    edited_by_user_id VARCHAR(36) NOT NULL,
                    edited_by_display_name VARCHAR(160) NOT NULL,
                    edited_at DATETIME NOT NULL,
                    reason LONGTEXT NOT NULL,
                    previous_snapshot_json JSON DEFAULT NULL,
                    new_snapshot_json JSON NOT NULL,
                    employee_decision VARCHAR(32) DEFAULT NULL,
                    employee_decision_note LONGTEXT DEFAULT NULL,
                    employee_decided_at DATETIME DEFAULT NULL,
                    INDEX idx_time_record_revision_record (time_record_id),
                    INDEX idx_time_record_revision_facility_date (facility_id, work_date),
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        }
    }

    public function down(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('DROP TABLE time_record_revisions');
            $this->addSql('DROP TABLE time_records');
            $this->addSql('ALTER TABLE facility DROP COLUMN time_tracking_enabled');
            $this->addSql('ALTER TABLE facility DROP COLUMN overtime_calculation_source');

            return;
        }

        $this->addSql('DROP TABLE time_record_revisions');
        $this->addSql('DROP TABLE time_records');
        $this->addSql('ALTER TABLE facility DROP time_tracking_enabled, DROP overtime_calculation_source');
    }
}
