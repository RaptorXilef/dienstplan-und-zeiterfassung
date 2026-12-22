<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 16H: Configurable optional absence accounts (AZV, RT, BU) via Carrier defaults & Facility overrides,
 * plus requestable custom codes and optional annual summary counters (MariaDB/MySQL + SQLite).
 */
final class Version20261222150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 16H: Add AZV/RT/BU carrier defaults & facility overrides, custom code hub/summary flags, and absence_requests custom_code columns';
    }

    public function up(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('carriers')) {
            $table = $schema->getTable('carriers');
            foreach (['default_azv_enabled', 'default_rt_enabled', 'default_bu_enabled'] as $col) {
                if (!$table->hasColumn($col)) {
                    $this->addSql($isSqlite
                        ? sprintf('ALTER TABLE carriers ADD COLUMN %s BOOLEAN DEFAULT 1 NOT NULL', $col)
                        : sprintf('ALTER TABLE carriers ADD %s TINYINT(1) DEFAULT 1 NOT NULL', $col));
                }
            }
        }

        if ($schema->hasTable('facility')) {
            $table = $schema->getTable('facility');
            foreach (['azv_enabled_override', 'rt_enabled_override', 'bu_enabled_override'] as $col) {
                if (!$table->hasColumn($col)) {
                    $this->addSql($isSqlite
                        ? sprintf('ALTER TABLE facility ADD COLUMN %s BOOLEAN DEFAULT NULL', $col)
                        : sprintf('ALTER TABLE facility ADD %s TINYINT(1) DEFAULT NULL', $col));
                }
            }
        }

        if ($schema->hasTable('schedule_code_templates')) {
            $table = $schema->getTable('schedule_code_templates');
            foreach (['requestable_on_absence_hub', 'show_in_annual_summary'] as $col) {
                if (!$table->hasColumn($col)) {
                    $this->addSql($isSqlite
                        ? sprintf('ALTER TABLE schedule_code_templates ADD COLUMN %s BOOLEAN DEFAULT 0 NOT NULL', $col)
                        : sprintf('ALTER TABLE schedule_code_templates ADD %s TINYINT(1) DEFAULT 0 NOT NULL', $col));
                }
            }
        }

        if ($schema->hasTable('absence_requests')) {
            $table = $schema->getTable('absence_requests');
            if (!$table->hasColumn('custom_code')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE absence_requests ADD COLUMN custom_code VARCHAR(32) DEFAULT NULL'
                    : 'ALTER TABLE absence_requests ADD custom_code VARCHAR(32) DEFAULT NULL');
            }
            if (!$table->hasColumn('custom_code_label')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE absence_requests ADD COLUMN custom_code_label VARCHAR(100) DEFAULT NULL'
                    : 'ALTER TABLE absence_requests ADD custom_code_label VARCHAR(100) DEFAULT NULL');
            }
        }
    }

    public function down(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
        $dropKeyword = $isSqlite ? 'DROP COLUMN' : 'DROP';

        if ($schema->hasTable('absence_requests')) {
            $table = $schema->getTable('absence_requests');
            foreach (['custom_code_label', 'custom_code'] as $col) {
                if ($table->hasColumn($col)) {
                    $this->addSql(sprintf('ALTER TABLE absence_requests %s %s', $dropKeyword, $col));
                }
            }
        }

        if ($schema->hasTable('schedule_code_templates')) {
            $table = $schema->getTable('schedule_code_templates');
            foreach (['show_in_annual_summary', 'requestable_on_absence_hub'] as $col) {
                if ($table->hasColumn($col)) {
                    $this->addSql(sprintf('ALTER TABLE schedule_code_templates %s %s', $dropKeyword, $col));
                }
            }
        }

        if ($schema->hasTable('facility')) {
            $table = $schema->getTable('facility');
            foreach (['bu_enabled_override', 'rt_enabled_override', 'azv_enabled_override'] as $col) {
                if ($table->hasColumn($col)) {
                    $this->addSql(sprintf('ALTER TABLE facility %s %s', $dropKeyword, $col));
                }
            }
        }

        if ($schema->hasTable('carriers')) {
            $table = $schema->getTable('carriers');
            foreach (['default_bu_enabled', 'default_rt_enabled', 'default_azv_enabled'] as $col) {
                if ($table->hasColumn($col)) {
                    $this->addSql(sprintf('ALTER TABLE carriers %s %s', $dropKeyword, $col));
                }
            }
        }
    }
}
