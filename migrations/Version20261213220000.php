<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add auto_approve_hourly_overtime_reduction to facility and create absence_quota_rules, absence_requests, sick_leave_records, and time_correction_requests tables.';
    }

    public function up(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            if ($schema->hasTable('facility') && !$schema->getTable('facility')->hasColumn('auto_approve_hourly_overtime_reduction')) {
                $this->addSql('ALTER TABLE facility ADD COLUMN auto_approve_hourly_overtime_reduction BOOLEAN NOT NULL DEFAULT 0');
            }

            if (!$schema->hasTable('absence_quota_rules')) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE absence_quota_rules (
                        id VARCHAR(36) NOT NULL,
                        facility_id VARCHAR(36) NOT NULL,
                        name VARCHAR(160) NOT NULL,
                        start_date DATE DEFAULT NULL,
                        end_date DATE DEFAULT NULL,
                        max_per_area INTEGER NOT NULL,
                        max_per_facility INTEGER NOT NULL,
                        is_active BOOLEAN NOT NULL DEFAULT 1,
                        created_at DATETIME NOT NULL,
                        PRIMARY KEY (id)
                    )
                SQL);
                $this->addSql('CREATE INDEX idx_absence_quota_facility ON absence_quota_rules (facility_id)');
                $this->addSql('CREATE INDEX idx_absence_quota_facility_dates ON absence_quota_rules (facility_id, start_date, end_date)');
            }

            if (!$schema->hasTable('absence_requests')) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE absence_requests (
                        id VARCHAR(36) NOT NULL,
                        facility_id VARCHAR(36) NOT NULL,
                        staff_id VARCHAR(36) NOT NULL,
                        requested_by_user_id VARCHAR(36) NOT NULL,
                        type VARCHAR(40) NOT NULL,
                        start_date DATE NOT NULL,
                        end_date DATE NOT NULL,
                        start_hour SMALLINT DEFAULT NULL,
                        start_minute SMALLINT DEFAULT NULL,
                        end_hour SMALLINT DEFAULT NULL,
                        end_minute SMALLINT DEFAULT NULL,
                        employee_note CLOB DEFAULT NULL,
                        status VARCHAR(24) NOT NULL,
                        quota_exceeded_at_submission BOOLEAN NOT NULL DEFAULT 0,
                        quota_warning_summary CLOB DEFAULT NULL,
                        decided_by_user_id VARCHAR(36) DEFAULT NULL,
                        decided_by_display_name VARCHAR(160) DEFAULT NULL,
                        decision_reason CLOB DEFAULT NULL,
                        decided_at DATETIME DEFAULT NULL,
                        created_at DATETIME NOT NULL,
                        PRIMARY KEY (id)
                    )
                SQL);
                $this->addSql('CREATE INDEX idx_absence_request_facility_status ON absence_requests (facility_id, status)');
                $this->addSql('CREATE INDEX idx_absence_request_facility_dates ON absence_requests (facility_id, start_date, end_date)');
                $this->addSql('CREATE INDEX idx_absence_request_facility_staff ON absence_requests (facility_id, staff_id)');
            }

            if (!$schema->hasTable('sick_leave_records')) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE sick_leave_records (
                        id VARCHAR(36) NOT NULL,
                        facility_id VARCHAR(36) NOT NULL,
                        staff_id VARCHAR(36) NOT NULL,
                        sick_leave_type VARCHAR(32) NOT NULL,
                        start_date DATE NOT NULL,
                        end_date DATE NOT NULL,
                        recorded_by_user_id VARCHAR(36) NOT NULL,
                        note CLOB DEFAULT NULL,
                        created_at DATETIME NOT NULL,
                        PRIMARY KEY (id)
                    )
                SQL);
                $this->addSql('CREATE INDEX idx_sick_leave_facility_dates ON sick_leave_records (facility_id, start_date, end_date)');
                $this->addSql('CREATE INDEX idx_sick_leave_facility_staff ON sick_leave_records (facility_id, staff_id)');
            }

            if (!$schema->hasTable('time_correction_requests')) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE time_correction_requests (
                        id VARCHAR(36) NOT NULL,
                        facility_id VARCHAR(36) NOT NULL,
                        staff_id VARCHAR(36) NOT NULL,
                        requested_by_user_id VARCHAR(36) NOT NULL,
                        work_date DATE NOT NULL,
                        proposed_start_hour SMALLINT NOT NULL,
                        proposed_start_minute SMALLINT NOT NULL,
                        proposed_end_hour SMALLINT NOT NULL,
                        proposed_end_minute SMALLINT NOT NULL,
                        proposed_break_minutes INTEGER NOT NULL,
                        reason CLOB NOT NULL,
                        status VARCHAR(24) NOT NULL,
                        decided_by_user_id VARCHAR(36) DEFAULT NULL,
                        decided_by_display_name VARCHAR(160) DEFAULT NULL,
                        decision_reason CLOB DEFAULT NULL,
                        decided_at DATETIME DEFAULT NULL,
                        created_at DATETIME NOT NULL,
                        PRIMARY KEY (id)
                    )
                SQL);
                $this->addSql('CREATE INDEX idx_time_corr_facility_status ON time_correction_requests (facility_id, status)');
                $this->addSql('CREATE INDEX idx_time_corr_facility_staff ON time_correction_requests (facility_id, staff_id)');
            }

            return;
        }

        if ($schema->hasTable('facility') && !$schema->getTable('facility')->hasColumn('auto_approve_hourly_overtime_reduction')) {
            $this->addSql('ALTER TABLE facility ADD auto_approve_hourly_overtime_reduction TINYINT(1) NOT NULL DEFAULT 0');
        }

        if (!$schema->hasTable('absence_quota_rules')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE absence_quota_rules (
                    id VARCHAR(36) NOT NULL,
                    facility_id VARCHAR(36) NOT NULL,
                    name VARCHAR(160) NOT NULL,
                    start_date DATE DEFAULT NULL,
                    end_date DATE DEFAULT NULL,
                    max_per_area INT NOT NULL,
                    max_per_facility INT NOT NULL,
                    is_active TINYINT(1) NOT NULL DEFAULT 1,
                    created_at DATETIME NOT NULL,
                    INDEX idx_absence_quota_facility (facility_id),
                    INDEX idx_absence_quota_facility_dates (facility_id, start_date, end_date),
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        }

        if (!$schema->hasTable('absence_requests')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE absence_requests (
                    id VARCHAR(36) NOT NULL,
                    facility_id VARCHAR(36) NOT NULL,
                    staff_id VARCHAR(36) NOT NULL,
                    requested_by_user_id VARCHAR(36) NOT NULL,
                    type VARCHAR(40) NOT NULL,
                    start_date DATE NOT NULL,
                    end_date DATE NOT NULL,
                    start_hour SMALLINT DEFAULT NULL,
                    start_minute SMALLINT DEFAULT NULL,
                    end_hour SMALLINT DEFAULT NULL,
                    end_minute SMALLINT DEFAULT NULL,
                    employee_note LONGTEXT DEFAULT NULL,
                    status VARCHAR(24) NOT NULL,
                    quota_exceeded_at_submission TINYINT(1) NOT NULL DEFAULT 0,
                    quota_warning_summary LONGTEXT DEFAULT NULL,
                    decided_by_user_id VARCHAR(36) DEFAULT NULL,
                    decided_by_display_name VARCHAR(160) DEFAULT NULL,
                    decision_reason LONGTEXT DEFAULT NULL,
                    decided_at DATETIME DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    INDEX idx_absence_request_facility_status (facility_id, status),
                    INDEX idx_absence_request_facility_dates (facility_id, start_date, end_date),
                    INDEX idx_absence_request_facility_staff (facility_id, staff_id),
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        }

        if (!$schema->hasTable('sick_leave_records')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE sick_leave_records (
                    id VARCHAR(36) NOT NULL,
                    facility_id VARCHAR(36) NOT NULL,
                    staff_id VARCHAR(36) NOT NULL,
                    sick_leave_type VARCHAR(32) NOT NULL,
                    start_date DATE NOT NULL,
                    end_date DATE NOT NULL,
                    recorded_by_user_id VARCHAR(36) NOT NULL,
                    note LONGTEXT DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    INDEX idx_sick_leave_facility_dates (facility_id, start_date, end_date),
                    INDEX idx_sick_leave_facility_staff (facility_id, staff_id),
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        }

        if (!$schema->hasTable('time_correction_requests')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE time_correction_requests (
                    id VARCHAR(36) NOT NULL,
                    facility_id VARCHAR(36) NOT NULL,
                    staff_id VARCHAR(36) NOT NULL,
                    requested_by_user_id VARCHAR(36) NOT NULL,
                    work_date DATE NOT NULL,
                    proposed_start_hour SMALLINT NOT NULL,
                    proposed_start_minute SMALLINT NOT NULL,
                    proposed_end_hour SMALLINT NOT NULL,
                    proposed_end_minute SMALLINT NOT NULL,
                    proposed_break_minutes INT NOT NULL,
                    reason LONGTEXT NOT NULL,
                    status VARCHAR(24) NOT NULL,
                    decided_by_user_id VARCHAR(36) DEFAULT NULL,
                    decided_by_display_name VARCHAR(160) DEFAULT NULL,
                    decision_reason LONGTEXT DEFAULT NULL,
                    decided_at DATETIME DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    INDEX idx_time_corr_facility_status (facility_id, status),
                    INDEX idx_time_corr_facility_staff (facility_id, staff_id),
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        }
    }

    public function down(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('DROP TABLE time_correction_requests');
            $this->addSql('DROP TABLE sick_leave_records');
            $this->addSql('DROP TABLE absence_requests');
            $this->addSql('DROP TABLE absence_quota_rules');
            $this->addSql('ALTER TABLE facility DROP COLUMN auto_approve_hourly_overtime_reduction');

            return;
        }

        $this->addSql('DROP TABLE time_correction_requests');
        $this->addSql('DROP TABLE sick_leave_records');
        $this->addSql('DROP TABLE absence_requests');
        $this->addSql('DROP TABLE absence_quota_rules');
        $this->addSql('ALTER TABLE facility DROP auto_approve_hourly_overtime_reduction');
    }
}
