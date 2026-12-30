<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 30B: Add management direct-recording and Four-Eyes employee confirmation/dispute columns
 * and lookup index to absence_requests (MariaDB/MySQL and SQLite).
 */
final class Version20270110100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 30B: Add recorded_by_management, employee_confirmation_status, employee_confirmed_at, employee_confirmation_note and index to absence_requests.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('absence_requests')) {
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
        if (!$schema->hasTable('absence_requests')) {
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
        $table = $schema->getTable('absence_requests');
        $clauses = [];

        if (!$table->hasColumn('recorded_by_management')) {
            $clauses[] = 'ADD recorded_by_management TINYINT(1) DEFAULT 0 NOT NULL';
        }
        if (!$table->hasColumn('employee_confirmation_status')) {
            $clauses[] = "ADD employee_confirmation_status VARCHAR(32) DEFAULT 'not_required' NOT NULL";
        }
        if (!$table->hasColumn('employee_confirmed_at')) {
            $clauses[] = 'ADD employee_confirmed_at DATETIME DEFAULT NULL';
        }
        if (!$table->hasColumn('employee_confirmation_note')) {
            $clauses[] = 'ADD employee_confirmation_note LONGTEXT DEFAULT NULL';
        }

        if ($clauses !== []) {
            $this->addSql('ALTER TABLE absence_requests '.implode(', ', $clauses));
        }

        if (!$table->hasIndex('idx_absence_request_emp_confirm')) {
            $this->addSql('CREATE INDEX idx_absence_request_emp_confirm ON absence_requests (facility_id, staff_id, employee_confirmation_status)');
        }
    }

    private function downMySql(Schema $schema): void
    {
        $table = $schema->getTable('absence_requests');

        if ($table->hasIndex('idx_absence_request_emp_confirm')) {
            $this->addSql('DROP INDEX idx_absence_request_emp_confirm ON absence_requests');
        }

        $clauses = [];
        foreach (['employee_confirmation_note', 'employee_confirmed_at', 'employee_confirmation_status', 'recorded_by_management'] as $column) {
            if ($table->hasColumn($column)) {
                $clauses[] = 'DROP COLUMN '.$column;
            }
        }

        if ($clauses !== []) {
            $this->addSql('ALTER TABLE absence_requests '.implode(', ', $clauses));
        }
    }

    private function upSqlite(Schema $schema): void
    {
        $table = $schema->getTable('absence_requests');

        if (!$table->hasColumn('recorded_by_management')) {
            $this->addSql('ALTER TABLE absence_requests ADD COLUMN recorded_by_management BOOLEAN DEFAULT 0 NOT NULL');
        }
        if (!$table->hasColumn('employee_confirmation_status')) {
            $this->addSql("ALTER TABLE absence_requests ADD COLUMN employee_confirmation_status VARCHAR(32) DEFAULT 'not_required' NOT NULL");
        }
        if (!$table->hasColumn('employee_confirmed_at')) {
            $this->addSql('ALTER TABLE absence_requests ADD COLUMN employee_confirmed_at DATETIME DEFAULT NULL');
        }
        if (!$table->hasColumn('employee_confirmation_note')) {
            $this->addSql('ALTER TABLE absence_requests ADD COLUMN employee_confirmation_note CLOB DEFAULT NULL');
        }

        if (!$table->hasIndex('idx_absence_request_emp_confirm')) {
            $this->addSql('CREATE INDEX idx_absence_request_emp_confirm ON absence_requests (facility_id, staff_id, employee_confirmation_status)');
        }
    }

    private function downSqlite(Schema $schema): void
    {
        $table = $schema->getTable('absence_requests');
        if ($table->hasIndex('idx_absence_request_emp_confirm')) {
            $this->addSql('DROP INDEX idx_absence_request_emp_confirm');
        }

        $cols = 'id, facility_id, staff_id, requested_by_user_id, type, custom_code, custom_code_label, start_date, end_date, start_hour, start_minute, end_hour, end_minute, employee_note, status, quota_exceeded_at_submission, quota_warning_summary, decided_by_user_id, decided_by_display_name, decision_reason, decided_at, cancellation_requested_at, cancellation_reason, cancellation_decided_by_user_id, cancellation_decided_by_display_name, cancellation_decision_reason, cancellation_decided_at, created_at';

        $this->addSql('CREATE TEMPORARY TABLE __temp__absence_requests AS SELECT '.$cols.' FROM absence_requests');
        $this->addSql('DROP TABLE absence_requests');
        $this->addSql(<<<'SQL'
            CREATE TABLE absence_requests (
                id VARCHAR(36) NOT NULL,
                facility_id VARCHAR(36) NOT NULL,
                staff_id VARCHAR(36) NOT NULL,
                requested_by_user_id VARCHAR(36) NOT NULL,
                type VARCHAR(40) NOT NULL,
                custom_code VARCHAR(32) DEFAULT NULL,
                custom_code_label VARCHAR(100) DEFAULT NULL,
                start_date DATE NOT NULL,
                end_date DATE NOT NULL,
                start_hour SMALLINT DEFAULT NULL,
                start_minute SMALLINT DEFAULT NULL,
                end_hour SMALLINT DEFAULT NULL,
                end_minute SMALLINT DEFAULT NULL,
                employee_note CLOB DEFAULT NULL,
                status VARCHAR(24) NOT NULL,
                quota_exceeded_at_submission BOOLEAN DEFAULT 0 NOT NULL,
                quota_warning_summary CLOB DEFAULT NULL,
                decided_by_user_id VARCHAR(36) DEFAULT NULL,
                decided_by_display_name VARCHAR(160) DEFAULT NULL,
                decision_reason CLOB DEFAULT NULL,
                decided_at DATETIME DEFAULT NULL,
                cancellation_requested_at DATETIME DEFAULT NULL,
                cancellation_reason CLOB DEFAULT NULL,
                cancellation_decided_by_user_id VARCHAR(36) DEFAULT NULL,
                cancellation_decided_by_display_name VARCHAR(160) DEFAULT NULL,
                cancellation_decision_reason CLOB DEFAULT NULL,
                cancellation_decided_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('INSERT INTO absence_requests ('.$cols.') SELECT '.$cols.' FROM __temp__absence_requests');
        $this->addSql('DROP TABLE __temp__absence_requests');
        $this->addSql('CREATE INDEX idx_absence_request_facility_status ON absence_requests (facility_id, status)');
        $this->addSql('CREATE INDEX idx_absence_request_facility_dates ON absence_requests (facility_id, start_date, end_date)');
        $this->addSql('CREATE INDEX idx_absence_request_facility_staff ON absence_requests (facility_id, staff_id)');
    }
}
