<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 30D: Add 3-tier scope, target_area_id, and nullable caps to absence_quota_rules
 * while preserving all existing legacy_combined rules with zero data loss (MariaDB/MySQL and SQLite).
 */
final class Version20270111100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 30D: Add scope, target_area_id, nullable max_per_area/max_per_facility and index to absence_quota_rules.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('absence_quota_rules')) {
            return;
        }

        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->upSqlite($schema);

            return;
        }

        $this->upMySql($schema);
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('absence_quota_rules')) {
            return;
        }

        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->downSqlite($schema);

            return;
        }

        $this->downMySql($schema);
    }

    private function upMySql(Schema $schema): void
    {
        $table = $schema->getTable('absence_quota_rules');
        $clauses = [
            'MODIFY max_per_area INT DEFAULT NULL',
            'MODIFY max_per_facility INT DEFAULT NULL',
        ];

        if (!$table->hasColumn('scope')) {
            $clauses[] = "ADD scope VARCHAR(24) DEFAULT 'legacy_combined' NOT NULL";
        }
        if (!$table->hasColumn('target_area_id')) {
            $clauses[] = 'ADD target_area_id VARCHAR(36) DEFAULT NULL';
        }

        $this->addSql('ALTER TABLE absence_quota_rules '.implode(', ', $clauses));

        if (!$table->hasIndex('idx_absence_quota_facility_scope_area')) {
            $this->addSql('CREATE INDEX idx_absence_quota_facility_scope_area ON absence_quota_rules (facility_id, scope, target_area_id)');
        }
    }

    private function downMySql(Schema $schema): void
    {
        $table = $schema->getTable('absence_quota_rules');

        if ($table->hasIndex('idx_absence_quota_facility_scope_area')) {
            $this->addSql('DROP INDEX idx_absence_quota_facility_scope_area ON absence_quota_rules');
        }

        $this->addSql('UPDATE absence_quota_rules SET max_per_area = 0 WHERE max_per_area IS NULL');
        $this->addSql('UPDATE absence_quota_rules SET max_per_facility = 0 WHERE max_per_facility IS NULL');

        $clauses = [
            'MODIFY max_per_area INT NOT NULL',
            'MODIFY max_per_facility INT NOT NULL',
        ];
        foreach (['target_area_id', 'scope'] as $column) {
            if ($table->hasColumn($column)) {
                $clauses[] = 'DROP COLUMN '.$column;
            }
        }

        $this->addSql('ALTER TABLE absence_quota_rules '.implode(', ', $clauses));
    }

    private function upSqlite(Schema $schema): void
    {
        $table = $schema->getTable('absence_quota_rules');
        $hasScope = $table->hasColumn('scope');
        $hasTargetArea = $table->hasColumn('target_area_id');

        $scopeSelect = $hasScope ? 'scope' : "'legacy_combined'";
        $targetAreaSelect = $hasTargetArea ? 'target_area_id' : 'NULL';

        $this->addSql('CREATE TEMPORARY TABLE __temp__absence_quota_rules AS SELECT id, facility_id, name, start_date, end_date, max_per_area, max_per_facility, is_active, created_at, '.$scopeSelect.' AS scope, '.$targetAreaSelect.' AS target_area_id FROM absence_quota_rules');
        $this->addSql('DROP TABLE absence_quota_rules');
        $this->addSql(<<<'SQL'
            CREATE TABLE absence_quota_rules (
                id VARCHAR(36) NOT NULL,
                facility_id VARCHAR(36) NOT NULL,
                name VARCHAR(160) NOT NULL,
                start_date DATE DEFAULT NULL,
                end_date DATE DEFAULT NULL,
                max_per_area INTEGER DEFAULT NULL,
                max_per_facility INTEGER DEFAULT NULL,
                is_active BOOLEAN DEFAULT 1 NOT NULL,
                created_at DATETIME NOT NULL,
                scope VARCHAR(24) DEFAULT 'legacy_combined' NOT NULL,
                target_area_id VARCHAR(36) DEFAULT NULL,
                PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('INSERT INTO absence_quota_rules (id, facility_id, name, start_date, end_date, max_per_area, max_per_facility, is_active, created_at, scope, target_area_id) SELECT id, facility_id, name, start_date, end_date, max_per_area, max_per_facility, is_active, created_at, scope, target_area_id FROM __temp__absence_quota_rules');
        $this->addSql('DROP TABLE __temp__absence_quota_rules');
        $this->addSql('CREATE INDEX idx_absence_quota_facility ON absence_quota_rules (facility_id)');
        $this->addSql('CREATE INDEX idx_absence_quota_facility_dates ON absence_quota_rules (facility_id, start_date, end_date)');
        $this->addSql('CREATE INDEX idx_absence_quota_facility_scope_area ON absence_quota_rules (facility_id, scope, target_area_id)');
    }

    private function downSqlite(Schema $schema): void
    {
        $table = $schema->getTable('absence_quota_rules');
        if ($table->hasIndex('idx_absence_quota_facility_scope_area')) {
            $this->addSql('DROP INDEX idx_absence_quota_facility_scope_area');
        }

        $this->addSql('CREATE TEMPORARY TABLE __temp__absence_quota_rules AS SELECT id, facility_id, name, start_date, end_date, COALESCE(max_per_area, 0) AS max_per_area, COALESCE(max_per_facility, 0) AS max_per_facility, is_active, created_at FROM absence_quota_rules');
        $this->addSql('DROP TABLE absence_quota_rules');
        $this->addSql(<<<'SQL'
            CREATE TABLE absence_quota_rules (
                id VARCHAR(36) NOT NULL,
                facility_id VARCHAR(36) NOT NULL,
                name VARCHAR(160) NOT NULL,
                start_date DATE DEFAULT NULL,
                end_date DATE DEFAULT NULL,
                max_per_area INTEGER NOT NULL,
                max_per_facility INTEGER NOT NULL,
                is_active BOOLEAN DEFAULT 1 NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('INSERT INTO absence_quota_rules (id, facility_id, name, start_date, end_date, max_per_area, max_per_facility, is_active, created_at) SELECT id, facility_id, name, start_date, end_date, max_per_area, max_per_facility, is_active, created_at FROM __temp__absence_quota_rules');
        $this->addSql('DROP TABLE __temp__absence_quota_rules');
        $this->addSql('CREATE INDEX idx_absence_quota_facility ON absence_quota_rules (facility_id)');
        $this->addSql('CREATE INDEX idx_absence_quota_facility_dates ON absence_quota_rules (facility_id, start_date, end_date)');
    }
}
