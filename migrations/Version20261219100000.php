<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Milestone 14F: Convert JSON, DATE, and bounded VARCHAR columns selected for
 * selective AES-256-GCM (v2:) field encryption to LONGTEXT (MariaDB/MySQL) / CLOB (SQLite).
 */
final class Version20261219100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Milestone 14F: Widen selectively encrypted JSON, DATE, and VARCHAR columns to LONGTEXT/CLOB';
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
        // Note: Reverting to JSON/DATE/VARCHAR is only safe if rows contain unencrypted plaintext/JSON.
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->downSqlite($schema);

            return;
        }

        $this->downMySql($schema);
    }

    private function upMySql(Schema $schema): void
    {
        if ($schema->hasTable('week_schedules')) {
            $table = $schema->getTable('week_schedules');
            $clauses = [];
            if ($table->hasColumn('facility_day_notices')) {
                $clauses[] = 'CHANGE facility_day_notices facility_day_notices LONGTEXT NOT NULL';
            }
            if ($table->hasColumn('published_snapshot_json')) {
                $clauses[] = 'CHANGE published_snapshot_json published_snapshot_json LONGTEXT DEFAULT NULL';
            }
            if ($clauses !== []) {
                $this->addSql('ALTER TABLE week_schedules '.implode(', ', $clauses));
            }
        }

        if ($schema->hasTable('employee_week_entries') && $schema->getTable('employee_week_entries')->hasColumn('days_data')) {
            $this->addSql('ALTER TABLE employee_week_entries CHANGE days_data days_data LONGTEXT NOT NULL');
        }

        if ($schema->hasTable('staff_members')) {
            $table = $schema->getTable('staff_members');
            $clauses = [];
            if ($table->hasColumn('birth_date')) {
                $clauses[] = 'CHANGE birth_date birth_date LONGTEXT DEFAULT NULL';
            }
            if ($table->hasColumn('extended_profile_json')) {
                $clauses[] = 'CHANGE extended_profile_json extended_profile_json LONGTEXT DEFAULT NULL';
            }
            if ($clauses !== []) {
                $this->addSql('ALTER TABLE staff_members '.implode(', ', $clauses));
            }
        }

        if ($schema->hasTable('overtime_credits')) {
            $table = $schema->getTable('overtime_credits');
            $clauses = [];
            if ($table->hasColumn('reason')) {
                $clauses[] = 'CHANGE reason reason LONGTEXT NOT NULL';
            }
            if ($table->hasColumn('revocation_reason')) {
                $clauses[] = 'CHANGE revocation_reason revocation_reason LONGTEXT DEFAULT NULL';
            }
            if ($clauses !== []) {
                $this->addSql('ALTER TABLE overtime_credits '.implode(', ', $clauses));
            }
        }

        if ($schema->hasTable('time_records') && $schema->getTable('time_records')->hasColumn('early_start_reason')) {
            $this->addSql('ALTER TABLE time_records CHANGE early_start_reason early_start_reason LONGTEXT DEFAULT NULL');
        }

        if ($schema->hasTable('time_record_revisions')) {
            $table = $schema->getTable('time_record_revisions');
            $clauses = [];
            if ($table->hasColumn('previous_snapshot_json')) {
                $clauses[] = 'CHANGE previous_snapshot_json previous_snapshot_json LONGTEXT DEFAULT NULL';
            }
            if ($table->hasColumn('new_snapshot_json')) {
                $clauses[] = 'CHANGE new_snapshot_json new_snapshot_json LONGTEXT NOT NULL';
            }
            if ($clauses !== []) {
                $this->addSql('ALTER TABLE time_record_revisions '.implode(', ', $clauses));
            }
        }

        if ($schema->hasTable('user_notifications') && $schema->getTable('user_notifications')->hasColumn('title')) {
            $this->addSql('ALTER TABLE user_notifications CHANGE title title LONGTEXT NOT NULL');
        }
    }

    private function downMySql(Schema $schema): void
    {
        if ($schema->hasTable('user_notifications') && $schema->getTable('user_notifications')->hasColumn('title')) {
            $this->addSql('ALTER TABLE user_notifications CHANGE title title VARCHAR(200) NOT NULL');
        }

        if ($schema->hasTable('time_record_revisions')) {
            $table = $schema->getTable('time_record_revisions');
            $clauses = [];
            if ($table->hasColumn('previous_snapshot_json')) {
                $clauses[] = 'CHANGE previous_snapshot_json previous_snapshot_json JSON DEFAULT NULL';
            }
            if ($table->hasColumn('new_snapshot_json')) {
                $clauses[] = 'CHANGE new_snapshot_json new_snapshot_json JSON NOT NULL';
            }
            if ($clauses !== []) {
                $this->addSql('ALTER TABLE time_record_revisions '.implode(', ', $clauses));
            }
        }

        if ($schema->hasTable('time_records') && $schema->getTable('time_records')->hasColumn('early_start_reason')) {
            $this->addSql('ALTER TABLE time_records CHANGE early_start_reason early_start_reason VARCHAR(500) DEFAULT NULL');
        }

        if ($schema->hasTable('overtime_credits')) {
            $table = $schema->getTable('overtime_credits');
            $clauses = [];
            if ($table->hasColumn('reason')) {
                $clauses[] = 'CHANGE reason reason VARCHAR(500) NOT NULL';
            }
            if ($table->hasColumn('revocation_reason')) {
                $clauses[] = 'CHANGE revocation_reason revocation_reason VARCHAR(500) DEFAULT NULL';
            }
            if ($clauses !== []) {
                $this->addSql('ALTER TABLE overtime_credits '.implode(', ', $clauses));
            }
        }

        if ($schema->hasTable('staff_members')) {
            $table = $schema->getTable('staff_members');
            $clauses = [];
            if ($table->hasColumn('birth_date')) {
                $clauses[] = 'CHANGE birth_date birth_date DATE DEFAULT NULL';
            }
            if ($table->hasColumn('extended_profile_json')) {
                $clauses[] = 'CHANGE extended_profile_json extended_profile_json JSON DEFAULT NULL';
            }
            if ($clauses !== []) {
                $this->addSql('ALTER TABLE staff_members '.implode(', ', $clauses));
            }
        }

        if ($schema->hasTable('employee_week_entries') && $schema->getTable('employee_week_entries')->hasColumn('days_data')) {
            $this->addSql('ALTER TABLE employee_week_entries CHANGE days_data days_data JSON NOT NULL');
        }

        if ($schema->hasTable('week_schedules')) {
            $table = $schema->getTable('week_schedules');
            $clauses = [];
            if ($table->hasColumn('facility_day_notices')) {
                $clauses[] = 'CHANGE facility_day_notices facility_day_notices JSON NOT NULL';
            }
            if ($table->hasColumn('published_snapshot_json')) {
                $clauses[] = 'CHANGE published_snapshot_json published_snapshot_json JSON DEFAULT NULL';
            }
            if ($clauses !== []) {
                $this->addSql('ALTER TABLE week_schedules '.implode(', ', $clauses));
            }
        }
    }

    private function upSqlite(Schema $schema): void
    {
        // Note: week_schedules, employee_week_entries, and time_record_revisions JSON columns are already CLOB in SQLite.
        // Rebuild the 4 tables whose SQLite column types change from DATE or VARCHAR(...) to CLOB.

        if ($schema->hasTable('staff_members')) {
            $this->rebuildStaffMembersSqlite(birthDateType: 'CLOB DEFAULT NULL');
        }

        if ($schema->hasTable('overtime_credits')) {
            $this->rebuildOvertimeCreditsSqlite(
                reasonType: 'CLOB NOT NULL',
                revocationReasonType: 'CLOB DEFAULT NULL',
            );
        }

        if ($schema->hasTable('time_records')) {
            $this->rebuildTimeRecordsSqlite(earlyStartReasonType: 'CLOB DEFAULT NULL');
        }

        if ($schema->hasTable('user_notifications')) {
            $this->rebuildUserNotificationsSqlite(titleType: 'CLOB NOT NULL');
        }
    }

    private function downSqlite(Schema $schema): void
    {
        if ($schema->hasTable('user_notifications')) {
            $this->rebuildUserNotificationsSqlite(titleType: 'VARCHAR(200) NOT NULL');
        }

        if ($schema->hasTable('time_records')) {
            $this->rebuildTimeRecordsSqlite(earlyStartReasonType: 'VARCHAR(500) DEFAULT NULL');
        }

        if ($schema->hasTable('overtime_credits')) {
            $this->rebuildOvertimeCreditsSqlite(
                reasonType: 'VARCHAR(500) NOT NULL',
                revocationReasonType: 'VARCHAR(500) DEFAULT NULL',
            );
        }

        if ($schema->hasTable('staff_members')) {
            $this->rebuildStaffMembersSqlite(birthDateType: 'DATE DEFAULT NULL');
        }
    }

    private function rebuildStaffMembersSqlite(string $birthDateType): void
    {
        $cols = 'id, staff_id, facility_id, planning_year, display_name, short_name, personnel_number, area_id, is_minor, birth_date, weekly_work_days, weekly_hours, annual_leave_days, additional_leave_days, carryover_leave_days, overtime_carryover_minutes, azv_days, regeneration_days, sort_order, is_active, qualification, counts_as_qualified_specialist, is_key_holder, secondary_area_ids, entry_date, exit_date, extended_profile_json';

        $this->addSql('CREATE TEMPORARY TABLE __temp__staff_members AS SELECT '.$cols.' FROM staff_members');
        $this->addSql('DROP TABLE staff_members');
        $this->addSql(sprintf(<<<'SQL'
            CREATE TABLE staff_members (
                id VARCHAR(36) NOT NULL,
                staff_id VARCHAR(36) NOT NULL,
                facility_id VARCHAR(36) NOT NULL,
                planning_year SMALLINT NOT NULL,
                display_name VARCHAR(160) NOT NULL,
                short_name VARCHAR(32) DEFAULT NULL,
                personnel_number VARCHAR(64) DEFAULT NULL,
                area_id VARCHAR(36) DEFAULT NULL,
                is_minor BOOLEAN NOT NULL,
                birth_date %s,
                weekly_work_days SMALLINT NOT NULL,
                weekly_hours DOUBLE PRECISION NOT NULL,
                annual_leave_days DOUBLE PRECISION NOT NULL,
                additional_leave_days DOUBLE PRECISION DEFAULT 0 NOT NULL,
                carryover_leave_days DOUBLE PRECISION NOT NULL,
                overtime_carryover_minutes INTEGER NOT NULL,
                azv_days DOUBLE PRECISION NOT NULL,
                regeneration_days DOUBLE PRECISION NOT NULL,
                sort_order INTEGER NOT NULL,
                is_active BOOLEAN NOT NULL,
                qualification VARCHAR(32) DEFAULT 'fachkraft' NOT NULL,
                counts_as_qualified_specialist BOOLEAN DEFAULT NULL,
                is_key_holder BOOLEAN DEFAULT 0 NOT NULL,
                secondary_area_ids CLOB NOT NULL,
                entry_date DATE DEFAULT NULL,
                exit_date DATE DEFAULT NULL,
                extended_profile_json CLOB DEFAULT NULL,
                PRIMARY KEY (id)
            )
        SQL, $birthDateType));
        $this->addSql('INSERT INTO staff_members ('.$cols.') SELECT '.$cols.' FROM __temp__staff_members');
        $this->addSql('DROP TABLE __temp__staff_members');
        $this->addSql('CREATE UNIQUE INDEX uniq_staff_members_facility_year_staff ON staff_members (facility_id, planning_year, staff_id)');
        $this->addSql('CREATE INDEX idx_staff_members_facility_year_sort ON staff_members (facility_id, planning_year, sort_order)');
    }

    private function rebuildOvertimeCreditsSqlite(string $reasonType, string $revocationReasonType): void
    {
        $cols = 'id, facility_id, staff_id, credit_date, minutes, reason_preset, reason, granted_by_user_id, granted_by_name, granted_at, revoked_at, revoked_by_user_id, revoked_by_name, revocation_reason';

        $this->addSql('CREATE TEMPORARY TABLE __temp__overtime_credits AS SELECT '.$cols.' FROM overtime_credits');
        $this->addSql('DROP TABLE overtime_credits');
        $this->addSql(sprintf(<<<'SQL'
            CREATE TABLE overtime_credits (
                id VARCHAR(36) NOT NULL,
                facility_id VARCHAR(36) NOT NULL,
                staff_id VARCHAR(36) NOT NULL,
                credit_date DATE NOT NULL,
                minutes INTEGER NOT NULL,
                reason_preset VARCHAR(120) NOT NULL,
                reason %s,
                granted_by_user_id VARCHAR(36) NOT NULL,
                granted_by_name VARCHAR(180) NOT NULL,
                granted_at DATETIME NOT NULL,
                revoked_at DATETIME DEFAULT NULL,
                revoked_by_user_id VARCHAR(36) DEFAULT NULL,
                revoked_by_name VARCHAR(180) DEFAULT NULL,
                revocation_reason %s,
                PRIMARY KEY (id)
            )
        SQL, $reasonType, $revocationReasonType));
        $this->addSql('INSERT INTO overtime_credits ('.$cols.') SELECT '.$cols.' FROM __temp__overtime_credits');
        $this->addSql('DROP TABLE __temp__overtime_credits');
        $this->addSql('CREATE INDEX idx_overtime_credits_facility_date ON overtime_credits (facility_id, credit_date)');
        $this->addSql('CREATE INDEX idx_overtime_credits_facility_staff_date ON overtime_credits (facility_id, staff_id, credit_date)');
    }

    private function rebuildTimeRecordsSqlite(string $earlyStartReasonType): void
    {
        $cols = 'id, facility_id, staff_id, work_date, status, segments_json, breaks_json, physical_segments_json, physical_breaks_json, stamped_break_minutes, raw_stamped_break_minutes, applied_break_grace_minutes, effective_break_minutes, gross_minutes, net_minutes, planned_shift_summary, billing_start_choice, billing_end_choice, spontaneous_overtime_without_break, spontaneous_overtime_reason, spontaneous_overtime_minutes, early_start_reason, early_start_minutes, statutory_break_warning_triggered, was_retroactively_edited, confirmation_status, employee_dispute_note, confirmed_at, created_at, updated_at';

        $this->addSql('CREATE TEMPORARY TABLE __temp__time_records AS SELECT '.$cols.' FROM time_records');
        $this->addSql('DROP TABLE time_records');
        $this->addSql(sprintf(<<<'SQL'
            CREATE TABLE time_records (
                id VARCHAR(36) NOT NULL,
                facility_id VARCHAR(36) NOT NULL,
                staff_id VARCHAR(36) NOT NULL,
                work_date DATE NOT NULL,
                status VARCHAR(32) NOT NULL,
                segments_json CLOB NOT NULL,
                breaks_json CLOB NOT NULL,
                physical_segments_json CLOB DEFAULT NULL,
                physical_breaks_json CLOB DEFAULT NULL,
                stamped_break_minutes INTEGER NOT NULL,
                raw_stamped_break_minutes INTEGER DEFAULT 0 NOT NULL,
                applied_break_grace_minutes INTEGER DEFAULT 0 NOT NULL,
                effective_break_minutes INTEGER NOT NULL,
                gross_minutes INTEGER NOT NULL,
                net_minutes INTEGER NOT NULL,
                planned_shift_summary VARCHAR(64) DEFAULT NULL,
                billing_start_choice VARCHAR(16) DEFAULT NULL,
                billing_end_choice VARCHAR(16) DEFAULT NULL,
                spontaneous_overtime_without_break BOOLEAN DEFAULT 0 NOT NULL,
                spontaneous_overtime_reason CLOB DEFAULT NULL,
                spontaneous_overtime_minutes INTEGER DEFAULT 0 NOT NULL,
                early_start_reason %s,
                early_start_minutes INTEGER DEFAULT 0 NOT NULL,
                statutory_break_warning_triggered BOOLEAN DEFAULT 0 NOT NULL,
                was_retroactively_edited BOOLEAN DEFAULT 0 NOT NULL,
                confirmation_status VARCHAR(40) NOT NULL,
                employee_dispute_note CLOB DEFAULT NULL,
                confirmed_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id)
            )
        SQL, $earlyStartReasonType));
        $this->addSql('INSERT INTO time_records ('.$cols.') SELECT '.$cols.' FROM __temp__time_records');
        $this->addSql('DROP TABLE __temp__time_records');
        $this->addSql('CREATE UNIQUE INDEX uniq_time_record_facility_staff_date ON time_records (facility_id, staff_id, work_date)');
        $this->addSql('CREATE INDEX idx_time_record_facility_date ON time_records (facility_id, work_date)');
        $this->addSql('CREATE INDEX idx_time_record_facility_staff ON time_records (facility_id, staff_id)');
    }

    private function rebuildUserNotificationsSqlite(string $titleType): void
    {
        $cols = 'id, recipient_user_id, facility_id, type, title, body, action_url, is_read, created_at, read_at';

        $this->addSql('CREATE TEMPORARY TABLE __temp__user_notifications AS SELECT '.$cols.' FROM user_notifications');
        $this->addSql('DROP TABLE user_notifications');
        $this->addSql(sprintf(<<<'SQL'
            CREATE TABLE user_notifications (
                id VARCHAR(36) NOT NULL,
                recipient_user_id VARCHAR(36) NOT NULL,
                facility_id VARCHAR(36) DEFAULT NULL,
                type VARCHAR(64) NOT NULL,
                title %s,
                body CLOB NOT NULL,
                action_url VARCHAR(255) DEFAULT NULL,
                is_read BOOLEAN DEFAULT 0 NOT NULL,
                created_at DATETIME NOT NULL,
                read_at DATETIME DEFAULT NULL,
                PRIMARY KEY (id)
            )
        SQL, $titleType));
        $this->addSql('INSERT INTO user_notifications ('.$cols.') SELECT '.$cols.' FROM __temp__user_notifications');
        $this->addSql('DROP TABLE __temp__user_notifications');
        $this->addSql('CREATE INDEX idx_user_notifications_recipient_read_created ON user_notifications (recipient_user_id, is_read, created_at)');
    }
}
