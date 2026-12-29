<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add staff qualification, key holder, and secondary areas columns to staff_members and create facility_automation_configs table.';
    }

    public function up(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            if ($schema->hasTable('staff_members')) {
                $staffTable = $schema->getTable('staff_members');
                if (!$staffTable->hasColumn('qualification')) {
                    $this->addSql("ALTER TABLE staff_members ADD COLUMN qualification VARCHAR(32) NOT NULL DEFAULT 'fachkraft'");
                }
                if (!$staffTable->hasColumn('is_key_holder')) {
                    $this->addSql('ALTER TABLE staff_members ADD COLUMN is_key_holder BOOLEAN NOT NULL DEFAULT 0');
                }
                if (!$staffTable->hasColumn('secondary_area_ids')) {
                    $this->addSql("ALTER TABLE staff_members ADD COLUMN secondary_area_ids CLOB NOT NULL DEFAULT '[]'");
                }
            }
            if (!$schema->hasTable('facility_automation_configs')) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE facility_automation_configs (
                        id VARCHAR(36) NOT NULL,
                        facility_id VARCHAR(36) NOT NULL,
                        planning_year SMALLINT NOT NULL,
                        shift_types_json CLOB NOT NULL,
                        staffing_rules_json CLOB NOT NULL,
                        week_templates_json CLOB NOT NULL,
                        recurring_patterns_json CLOB NOT NULL,
                        rolling_rotations_json CLOB NOT NULL,
                        updated_at DATETIME NOT NULL,
                        PRIMARY KEY (id)
                    )
                SQL);
                $this->addSql('CREATE INDEX idx_automation_config_facility_year ON facility_automation_configs (facility_id, planning_year)');
                $this->addSql('CREATE UNIQUE INDEX uniq_automation_config_facility_year ON facility_automation_configs (facility_id, planning_year)');
            }

            return;
        }

        if ($schema->hasTable('staff_members')) {
            $staffTable = $schema->getTable('staff_members');
            if (!$staffTable->hasColumn('qualification')) {
                $this->addSql("ALTER TABLE staff_members ADD qualification VARCHAR(32) NOT NULL DEFAULT 'fachkraft'");
            }
            if (!$staffTable->hasColumn('is_key_holder')) {
                $this->addSql('ALTER TABLE staff_members ADD is_key_holder TINYINT(1) NOT NULL DEFAULT 0');
            }
            if (!$staffTable->hasColumn('secondary_area_ids')) {
                $this->addSql('ALTER TABLE staff_members ADD secondary_area_ids JSON DEFAULT NULL');
                $this->addSql("UPDATE staff_members SET secondary_area_ids = '[]' WHERE secondary_area_ids IS NULL");
                $this->addSql('ALTER TABLE staff_members MODIFY secondary_area_ids JSON NOT NULL');
            }
        }

        if (!$schema->hasTable('facility_automation_configs')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE facility_automation_configs (
                    id VARCHAR(36) NOT NULL,
                    facility_id VARCHAR(36) NOT NULL,
                    planning_year SMALLINT NOT NULL,
                    shift_types_json JSON NOT NULL,
                    staffing_rules_json JSON NOT NULL,
                    week_templates_json JSON NOT NULL,
                    recurring_patterns_json JSON NOT NULL,
                    rolling_rotations_json JSON NOT NULL,
                    updated_at DATETIME NOT NULL,
                    INDEX idx_automation_config_facility_year (facility_id, planning_year),
                    UNIQUE INDEX uniq_automation_config_facility_year (facility_id, planning_year),
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        }
    }

    public function down(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('DROP TABLE facility_automation_configs');
            $this->addSql('ALTER TABLE staff_members DROP COLUMN qualification');
            $this->addSql('ALTER TABLE staff_members DROP COLUMN is_key_holder');
            $this->addSql('ALTER TABLE staff_members DROP COLUMN secondary_area_ids');

            return;
        }

        $this->addSql('DROP TABLE facility_automation_configs');
        $this->addSql('ALTER TABLE staff_members DROP qualification, DROP is_key_holder, DROP secondary_area_ids');
    }
}
