<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213023000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add operational workspace tables: staff_members, week_schedules, and employee_week_entries.';
    }

    public function up(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            if (!$schema->hasTable('staff_members')) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE staff_members (
                        id VARCHAR(36) NOT NULL,
                        facility_id VARCHAR(36) NOT NULL,
                        planning_year SMALLINT NOT NULL,
                        display_name VARCHAR(160) NOT NULL,
                        personnel_number VARCHAR(64) DEFAULT NULL,
                        area_id VARCHAR(36) DEFAULT NULL,
                        is_minor BOOLEAN NOT NULL,
                        weekly_work_days SMALLINT NOT NULL,
                        weekly_hours DOUBLE PRECISION NOT NULL,
                        annual_leave_days DOUBLE PRECISION NOT NULL,
                        carryover_leave_days DOUBLE PRECISION NOT NULL,
                        overtime_carryover_minutes INTEGER NOT NULL,
                        azv_days DOUBLE PRECISION NOT NULL,
                        regeneration_days DOUBLE PRECISION NOT NULL,
                        sort_order INTEGER NOT NULL,
                        is_active BOOLEAN NOT NULL,
                        PRIMARY KEY (id)
                    )
                SQL);
                $this->addSql('CREATE INDEX idx_staff_members_facility_year_sort ON staff_members (facility_id, planning_year, sort_order)');
            }
            if (!$schema->hasTable('week_schedules')) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE week_schedules (
                        id VARCHAR(36) NOT NULL,
                        facility_id VARCHAR(36) NOT NULL,
                        planning_year SMALLINT NOT NULL,
                        week_number SMALLINT NOT NULL,
                        facility_day_notices CLOB NOT NULL,
                        PRIMARY KEY (id)
                    )
                SQL);
                $this->addSql('CREATE INDEX idx_week_schedules_facility_year ON week_schedules (facility_id, planning_year)');
                $this->addSql('CREATE UNIQUE INDEX uniq_week_schedules_facility_year_week ON week_schedules (facility_id, planning_year, week_number)');
            }
            if (!$schema->hasTable('employee_week_entries')) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE employee_week_entries (
                        id VARCHAR(36) NOT NULL,
                        facility_id VARCHAR(36) NOT NULL,
                        planning_year SMALLINT NOT NULL,
                        week_number SMALLINT NOT NULL,
                        staff_id VARCHAR(36) NOT NULL,
                        weekly_work_days_override SMALLINT DEFAULT NULL,
                        extra_row_visible BOOLEAN NOT NULL,
                        days_data CLOB NOT NULL,
                        PRIMARY KEY (id)
                    )
                SQL);
                $this->addSql('CREATE INDEX idx_emp_week_facility_year_week ON employee_week_entries (facility_id, planning_year, week_number)');
                $this->addSql('CREATE INDEX idx_emp_week_facility_year_staff ON employee_week_entries (facility_id, planning_year, staff_id)');
                $this->addSql('CREATE UNIQUE INDEX uniq_emp_week_facility_year_week_staff ON employee_week_entries (facility_id, planning_year, week_number, staff_id)');
            }

            return;
        }

        if (!$schema->hasTable('staff_members')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE staff_members (
                    id VARCHAR(36) NOT NULL,
                    facility_id VARCHAR(36) NOT NULL,
                    planning_year SMALLINT NOT NULL,
                    display_name VARCHAR(160) NOT NULL,
                    personnel_number VARCHAR(64) DEFAULT NULL,
                    area_id VARCHAR(36) DEFAULT NULL,
                    is_minor TINYINT NOT NULL,
                    weekly_work_days SMALLINT NOT NULL,
                    weekly_hours DOUBLE PRECISION NOT NULL,
                    annual_leave_days DOUBLE PRECISION NOT NULL,
                    carryover_leave_days DOUBLE PRECISION NOT NULL,
                    overtime_carryover_minutes INT NOT NULL,
                    azv_days DOUBLE PRECISION NOT NULL,
                    regeneration_days DOUBLE PRECISION NOT NULL,
                    sort_order INT NOT NULL,
                    is_active TINYINT NOT NULL,
                    INDEX idx_staff_members_facility_year_sort (facility_id, planning_year, sort_order),
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        }
        if (!$schema->hasTable('week_schedules')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE week_schedules (
                    id VARCHAR(36) NOT NULL,
                    facility_id VARCHAR(36) NOT NULL,
                    planning_year SMALLINT NOT NULL,
                    week_number SMALLINT NOT NULL,
                    facility_day_notices JSON NOT NULL,
                    INDEX idx_week_schedules_facility_year (facility_id, planning_year),
                    UNIQUE INDEX uniq_week_schedules_facility_year_week (facility_id, planning_year, week_number),
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        }
        if (!$schema->hasTable('employee_week_entries')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE employee_week_entries (
                    id VARCHAR(36) NOT NULL,
                    facility_id VARCHAR(36) NOT NULL,
                    planning_year SMALLINT NOT NULL,
                    week_number SMALLINT NOT NULL,
                    staff_id VARCHAR(36) NOT NULL,
                    weekly_work_days_override SMALLINT DEFAULT NULL,
                    extra_row_visible TINYINT NOT NULL,
                    days_data JSON NOT NULL,
                    INDEX idx_emp_week_facility_year_week (facility_id, planning_year, week_number),
                    INDEX idx_emp_week_facility_year_staff (facility_id, planning_year, staff_id),
                    UNIQUE INDEX uniq_emp_week_facility_year_week_staff (facility_id, planning_year, week_number, staff_id),
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE employee_week_entries');
        $this->addSql('DROP TABLE week_schedules');
        $this->addSql('DROP TABLE staff_members');
    }
}
