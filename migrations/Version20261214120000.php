<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214120000 extends AbstractMigration
{
    private const string SEED_TIMESTAMP = '2026-12-14 00:00:00';

    public function getDescription(): string
    {
        return 'Fix staff_members.staff_id and schema drift, add facility_types with defaults, add carrier short_code/login_domain_suffix, and update facility.type and overtime_calculation_source default.';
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
            $this->addSql('DROP TABLE IF EXISTS facility_types');
            $this->addSql('DROP INDEX IF EXISTS uniq_carriers_short_code');
            $this->addSql('ALTER TABLE carriers DROP COLUMN login_domain_suffix');
            $this->addSql('ALTER TABLE carriers DROP COLUMN short_code');

            return;
        }

        $this->addSql('DROP TABLE IF EXISTS facility_types');
        $this->addSql('DROP INDEX uniq_carriers_short_code ON carriers');
        $this->addSql('ALTER TABLE carriers DROP login_domain_suffix, DROP short_code');
        $this->addSql("ALTER TABLE facility MODIFY overtime_calculation_source VARCHAR(32) NOT NULL DEFAULT 'schedule'");
        $this->addSql('ALTER TABLE facility MODIFY type VARCHAR(32) NOT NULL');
        $this->addSql('DROP INDEX uniq_staff_members_facility_year_staff ON staff_members');
        $this->addSql('ALTER TABLE staff_members DROP staff_id');
    }

    private function upSqlite(Schema $schema): void
    {
        $hasStaffId = $schema->hasTable('staff_members') && $schema->getTable('staff_members')->hasColumn('staff_id');
        $staffIdSelectExpr = $hasStaffId ? 'COALESCE(NULLIF(staff_id, \'\'), id)' : 'id';

        // 1. Rebuild staff_members with staff_id NOT NULL, unique index, and aligned secondary_area_ids
        $this->addSql(sprintf(
            'CREATE TEMPORARY TABLE __temp__staff_members AS SELECT id, %s AS staff_id, facility_id, planning_year, display_name, short_name, personnel_number, area_id, is_minor, birth_date, weekly_work_days, weekly_hours, annual_leave_days, additional_leave_days, carryover_leave_days, overtime_carryover_minutes, azv_days, regeneration_days, sort_order, is_active, qualification, counts_as_qualified_specialist, is_key_holder, secondary_area_ids, entry_date, exit_date, extended_profile_json FROM staff_members',
            $staffIdSelectExpr,
        ));
        $this->addSql('DROP TABLE staff_members');
        $this->addSql(<<<'SQL'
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
                birth_date DATE DEFAULT NULL,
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
        SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO staff_members (
                id, staff_id, facility_id, planning_year, display_name, short_name, personnel_number, area_id,
                is_minor, birth_date, weekly_work_days, weekly_hours, annual_leave_days, additional_leave_days,
                carryover_leave_days, overtime_carryover_minutes, azv_days, regeneration_days, sort_order, is_active,
                qualification, counts_as_qualified_specialist, is_key_holder, secondary_area_ids, entry_date, exit_date,
                extended_profile_json
            )
            SELECT
                id, staff_id, facility_id, planning_year, display_name, short_name, personnel_number, area_id,
                is_minor, birth_date, weekly_work_days, weekly_hours, annual_leave_days, additional_leave_days,
                carryover_leave_days, overtime_carryover_minutes, azv_days, regeneration_days, sort_order, is_active,
                qualification, counts_as_qualified_specialist, is_key_holder, secondary_area_ids, entry_date, exit_date,
                extended_profile_json
            FROM __temp__staff_members
        SQL);
        $this->addSql('DROP TABLE __temp__staff_members');
        $this->addSql('CREATE UNIQUE INDEX uniq_staff_members_facility_year_staff ON staff_members (facility_id, planning_year, staff_id)');
        $this->addSql('CREATE INDEX idx_staff_members_facility_year_sort ON staff_members (facility_id, planning_year, sort_order)');

        // 2. Rebuild app_user on SQLite with FK on permission_group_id and aligned JSON defaults
        $this->addSql('CREATE TEMPORARY TABLE __temp__app_user AS SELECT id, email, display_name, password_hash, roles, facility_id, carrier_id, linked_staff_id, allowed_area_ids, permission_group_id, delegated_permissions, is_active, totp_enabled, totp_secret_encrypted, totp_algorithm, totp_digits, totp_period, last_totp_time_slice, recovery_code_hashes, created_at FROM app_user');
        $this->addSql('DROP TABLE app_user');
        $this->addSql(<<<'SQL'
            CREATE TABLE app_user (
                id VARCHAR(36) NOT NULL,
                email VARCHAR(180) NOT NULL,
                display_name VARCHAR(160) NOT NULL,
                password_hash VARCHAR(255) NOT NULL,
                roles CLOB NOT NULL,
                facility_id VARCHAR(36) DEFAULT NULL,
                carrier_id VARCHAR(36) DEFAULT NULL,
                linked_staff_id VARCHAR(36) DEFAULT NULL,
                allowed_area_ids CLOB NOT NULL,
                delegated_permissions CLOB NOT NULL,
                is_active BOOLEAN NOT NULL,
                totp_enabled BOOLEAN DEFAULT 0 NOT NULL,
                totp_secret_encrypted CLOB DEFAULT NULL,
                totp_algorithm VARCHAR(16) DEFAULT 'sha1' NOT NULL,
                totp_digits INTEGER DEFAULT 6 NOT NULL,
                totp_period INTEGER DEFAULT 30 NOT NULL,
                last_totp_time_slice INTEGER DEFAULT NULL,
                recovery_code_hashes CLOB NOT NULL,
                created_at DATETIME NOT NULL,
                permission_group_id VARCHAR(36) DEFAULT NULL,
                PRIMARY KEY (id),
                CONSTRAINT FK_88BDF3E9938484D3 FOREIGN KEY (permission_group_id) REFERENCES permission_groups (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE
            )
        SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO app_user (
                id, email, display_name, password_hash, roles, facility_id, carrier_id, linked_staff_id,
                allowed_area_ids, delegated_permissions, is_active, totp_enabled, totp_secret_encrypted,
                totp_algorithm, totp_digits, totp_period, last_totp_time_slice, recovery_code_hashes,
                created_at, permission_group_id
            )
            SELECT
                id, email, display_name, password_hash, roles, facility_id, carrier_id, linked_staff_id,
                allowed_area_ids, delegated_permissions, is_active, totp_enabled, totp_secret_encrypted,
                totp_algorithm, totp_digits, totp_period, last_totp_time_slice, recovery_code_hashes,
                created_at, permission_group_id
            FROM __temp__app_user
        SQL);
        $this->addSql('DROP TABLE __temp__app_user');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_88BDF3E9E7927C74 ON app_user (email)');
        $this->addSql('CREATE INDEX idx_app_user_facility ON app_user (facility_id)');
        $this->addSql('CREATE INDEX idx_app_user_carrier ON app_user (carrier_id)');
        $this->addSql('CREATE INDEX idx_app_user_permission_group ON app_user (permission_group_id)');

        // 3. Remove redundant index on facility_automation_configs
        $this->addSql('DROP INDEX IF EXISTS idx_automation_config_facility_year');

        // 4. Rebuild facility on SQLite for type VARCHAR(64), legacy school -> schule, and overtime default 'tracked_time'
        $this->addSql('CREATE TEMPORARY TABLE __temp__facility AS SELECT id, name, carrier_id, CASE WHEN type = \'school\' THEN \'schule\' ELSE type END AS type, planning_year, storage_mode, break_calculation_mode, default_view_detail_level, keyword_color_groups, time_tracking_enabled, overtime_calculation_source, auto_approve_hourly_overtime_reduction, punch_deviation_prompt_threshold_minutes, break_grace_period_minutes, alert_window_days, break_warning_alert_threshold_count, spontaneous_overtime_alert_threshold_minutes, created_at, updated_at FROM facility');
        $this->addSql('DROP TABLE facility');
        $this->addSql(<<<'SQL'
            CREATE TABLE facility (
                id VARCHAR(36) NOT NULL,
                name VARCHAR(160) NOT NULL,
                carrier_id VARCHAR(36) DEFAULT NULL,
                type VARCHAR(64) NOT NULL,
                planning_year SMALLINT NOT NULL,
                storage_mode VARCHAR(32) NOT NULL,
                break_calculation_mode VARCHAR(32) NOT NULL,
                default_view_detail_level SMALLINT NOT NULL,
                keyword_color_groups CLOB NOT NULL,
                time_tracking_enabled BOOLEAN DEFAULT 0 NOT NULL,
                overtime_calculation_source VARCHAR(32) DEFAULT 'tracked_time' NOT NULL,
                auto_approve_hourly_overtime_reduction BOOLEAN DEFAULT 0 NOT NULL,
                punch_deviation_prompt_threshold_minutes SMALLINT DEFAULT 5 NOT NULL,
                break_grace_period_minutes SMALLINT DEFAULT 10 NOT NULL,
                alert_window_days SMALLINT DEFAULT 30 NOT NULL,
                break_warning_alert_threshold_count SMALLINT DEFAULT 3 NOT NULL,
                spontaneous_overtime_alert_threshold_minutes SMALLINT DEFAULT 120 NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id)
            )
        SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO facility (
                id, name, carrier_id, type, planning_year, storage_mode, break_calculation_mode,
                default_view_detail_level, keyword_color_groups, time_tracking_enabled,
                overtime_calculation_source, auto_approve_hourly_overtime_reduction,
                punch_deviation_prompt_threshold_minutes, break_grace_period_minutes,
                alert_window_days, break_warning_alert_threshold_count,
                spontaneous_overtime_alert_threshold_minutes, created_at, updated_at
            )
            SELECT
                id, name, carrier_id, type, planning_year, storage_mode, break_calculation_mode,
                default_view_detail_level, keyword_color_groups, time_tracking_enabled,
                overtime_calculation_source, auto_approve_hourly_overtime_reduction,
                punch_deviation_prompt_threshold_minutes, break_grace_period_minutes,
                alert_window_days, break_warning_alert_threshold_count,
                spontaneous_overtime_alert_threshold_minutes, created_at, updated_at
            FROM __temp__facility
        SQL);
        $this->addSql('DROP TABLE __temp__facility');
        $this->addSql('CREATE INDEX idx_facility_carrier ON facility (carrier_id)');

        // 5. Add short_code and login_domain_suffix to carriers
        if (!$schema->getTable('carriers')->hasColumn('short_code')) {
            $this->addSql('ALTER TABLE carriers ADD COLUMN short_code VARCHAR(20) DEFAULT NULL');
        }
        if (!$schema->getTable('carriers')->hasColumn('login_domain_suffix')) {
            $this->addSql('ALTER TABLE carriers ADD COLUMN login_domain_suffix VARCHAR(16) DEFAULT NULL');
        }
        if (!$schema->getTable('carriers')->hasIndex('uniq_carriers_short_code')) {
            $this->addSql('CREATE UNIQUE INDEX uniq_carriers_short_code ON carriers (short_code)');
        }

        // 6. Create and seed facility_types
        if (!$schema->hasTable('facility_types')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE facility_types (
                    id VARCHAR(36) NOT NULL,
                    code VARCHAR(64) NOT NULL,
                    name VARCHAR(120) NOT NULL,
                    sort_order INTEGER NOT NULL,
                    is_default BOOLEAN DEFAULT 0 NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (id)
                )
            SQL);
            $this->addSql('CREATE UNIQUE INDEX uniq_facility_types_code ON facility_types (code)');
            $this->addSql('CREATE INDEX idx_facility_types_sort ON facility_types (sort_order, name)');
            $this->seedFacilityTypes();
        }
    }

    private function upMySql(Schema $schema): void
    {
        // 1. Fix staff_members.staff_id and unique index
        $staffTable = $schema->getTable('staff_members');
        if (!$staffTable->hasColumn('staff_id')) {
            $this->addSql('ALTER TABLE staff_members ADD staff_id VARCHAR(36) DEFAULT NULL AFTER id');
            $this->addSql("UPDATE staff_members SET staff_id = id WHERE staff_id IS NULL OR staff_id = ''");
            $this->addSql('ALTER TABLE staff_members MODIFY staff_id VARCHAR(36) NOT NULL');
        }
        if (!$staffTable->hasIndex('uniq_staff_members_facility_year_staff')) {
            $this->addSql('CREATE UNIQUE INDEX uniq_staff_members_facility_year_staff ON staff_members (facility_id, planning_year, staff_id)');
        }

        // 2. Remove redundant index on facility_automation_configs
        if ($schema->hasTable('facility_automation_configs') && $schema->getTable('facility_automation_configs')->hasIndex('idx_automation_config_facility_year')) {
            $this->addSql('DROP INDEX idx_automation_config_facility_year ON facility_automation_configs');
        }

        // 3. Widen facility.type to VARCHAR(64), migrate legacy 'school' -> 'schule', update overtime default
        $this->addSql('ALTER TABLE facility MODIFY type VARCHAR(64) NOT NULL');
        $this->addSql("UPDATE facility SET type = 'schule' WHERE type = 'school'");
        $this->addSql("ALTER TABLE facility MODIFY overtime_calculation_source VARCHAR(32) NOT NULL DEFAULT 'tracked_time'");

        // 4. Add short_code and login_domain_suffix to carriers
        $carriersTable = $schema->getTable('carriers');
        if (!$carriersTable->hasColumn('short_code')) {
            $this->addSql('ALTER TABLE carriers ADD short_code VARCHAR(20) DEFAULT NULL AFTER name');
        }
        if (!$carriersTable->hasColumn('login_domain_suffix')) {
            $this->addSql('ALTER TABLE carriers ADD login_domain_suffix VARCHAR(16) DEFAULT NULL AFTER short_code');
        }
        if (!$carriersTable->hasIndex('uniq_carriers_short_code')) {
            $this->addSql('CREATE UNIQUE INDEX uniq_carriers_short_code ON carriers (short_code)');
        }

        // 5. Create and seed facility_types
        if (!$schema->hasTable('facility_types')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE facility_types (
                    id VARCHAR(36) NOT NULL,
                    code VARCHAR(64) NOT NULL,
                    name VARCHAR(120) NOT NULL,
                    sort_order INT NOT NULL,
                    is_default TINYINT(1) NOT NULL DEFAULT 0,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    UNIQUE INDEX uniq_facility_types_code (code),
                    INDEX idx_facility_types_sort (sort_order, name),
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
            $this->seedFacilityTypes();
        }
    }

    private function seedFacilityTypes(): void
    {
        $ts = self::SEED_TIMESTAMP;
        $this->addSql(
            "INSERT INTO facility_types (id, code, name, sort_order, is_default, created_at, updated_at) VALUES ('019b1000-0000-7000-8000-000000000001', 'kita', 'Kindertagesstaette', 1, 1, '{$ts}', '{$ts}')",
        );
        $this->addSql(
            "INSERT INTO facility_types (id, code, name, sort_order, is_default, created_at, updated_at) VALUES ('019b1000-0000-7000-8000-000000000002', 'hort', 'Hort', 2, 0, '{$ts}', '{$ts}')",
        );
        $this->addSql(
            "INSERT INTO facility_types (id, code, name, sort_order, is_default, created_at, updated_at) VALUES ('019b1000-0000-7000-8000-000000000003', 'schule', 'Schule', 3, 0, '{$ts}', '{$ts}')",
        );
    }
}
