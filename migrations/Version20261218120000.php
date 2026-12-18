<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Milestone 14C: create schedule_code_templates table for configurable carrier and facility note/code presets with custom colors and calculation effects.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('schedule_code_templates')) {
            return;
        }

        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($isSqlite) {
            $this->addSql('CREATE TABLE schedule_code_templates (id VARCHAR(36) NOT NULL, carrier_id VARCHAR(36) DEFAULT NULL, facility_id VARCHAR(36) DEFAULT NULL, code VARCHAR(32) NOT NULL, normalized_code VARCHAR(64) NOT NULL, aliases_json CLOB NOT NULL, full_name VARCHAR(100) NOT NULL, effect VARCHAR(32) NOT NULL, counter VARCHAR(32) NOT NULL, counter_delta DOUBLE PRECISION NOT NULL, absence_fraction DOUBLE PRECISION NOT NULL, is_sensitive BOOLEAN DEFAULT 0 NOT NULL, text_color_hex VARCHAR(7) DEFAULT NULL, badge_background_hex VARCHAR(7) DEFAULT NULL, sort_order INTEGER DEFAULT 0 NOT NULL, is_active BOOLEAN DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY(id))');
            $this->addSql('CREATE INDEX idx_schedule_code_templates_carrier ON schedule_code_templates (carrier_id)');
            $this->addSql('CREATE INDEX idx_schedule_code_templates_facility ON schedule_code_templates (facility_id)');
            $this->addSql('CREATE UNIQUE INDEX uniq_schedule_code_carrier_norm ON schedule_code_templates (carrier_id, normalized_code)');
            $this->addSql('CREATE UNIQUE INDEX uniq_schedule_code_facility_norm ON schedule_code_templates (facility_id, normalized_code)');
        } else {
            $this->addSql('CREATE TABLE schedule_code_templates (id VARCHAR(36) NOT NULL, carrier_id VARCHAR(36) DEFAULT NULL, facility_id VARCHAR(36) DEFAULT NULL, code VARCHAR(32) NOT NULL, normalized_code VARCHAR(64) NOT NULL, aliases_json JSON NOT NULL, full_name VARCHAR(100) NOT NULL, effect VARCHAR(32) NOT NULL, counter VARCHAR(32) NOT NULL, counter_delta DOUBLE PRECISION NOT NULL, absence_fraction DOUBLE PRECISION NOT NULL, is_sensitive TINYINT(1) DEFAULT 0 NOT NULL, text_color_hex VARCHAR(7) DEFAULT NULL, badge_background_hex VARCHAR(7) DEFAULT NULL, sort_order INT DEFAULT 0 NOT NULL, is_active TINYINT(1) DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, INDEX idx_schedule_code_templates_carrier (carrier_id), INDEX idx_schedule_code_templates_facility (facility_id), UNIQUE INDEX uniq_schedule_code_carrier_norm (carrier_id, normalized_code), UNIQUE INDEX uniq_schedule_code_facility_norm (facility_id, normalized_code), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('schedule_code_templates')) {
            $this->addSql('DROP TABLE schedule_code_templates');
        }
    }
}
