<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 29A (S1-10): Widen mail_outbox.subject and shift_change_proposals.*_original_summary
 * to LONGTEXT (MariaDB/MySQL) / CLOB (SQLite) for AES-256-GCM (v2:) field encryption.
 */
final class Version20270107100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 29A (S1-10): Widen mail_outbox.subject and shift_change_proposals original summary columns to LONGTEXT/CLOB for field encryption.';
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
            $this->downSqlite($schema);

            return;
        }

        $this->downMySql($schema);
    }

    private function upMySql(Schema $schema): void
    {
        if ($schema->hasTable('mail_outbox') && $schema->getTable('mail_outbox')->hasColumn('subject')) {
            $this->addSql('ALTER TABLE mail_outbox CHANGE subject subject LONGTEXT NOT NULL');
        }

        if ($schema->hasTable('shift_change_proposals')) {
            $table = $schema->getTable('shift_change_proposals');
            $clauses = [];
            if ($table->hasColumn('initiator_original_summary')) {
                $clauses[] = 'CHANGE initiator_original_summary initiator_original_summary LONGTEXT NOT NULL';
            }
            if ($table->hasColumn('partner_original_summary')) {
                $clauses[] = 'CHANGE partner_original_summary partner_original_summary LONGTEXT DEFAULT NULL';
            }
            if ($clauses !== []) {
                $this->addSql('ALTER TABLE shift_change_proposals '.implode(', ', $clauses));
            }
        }
    }

    private function downMySql(Schema $schema): void
    {
        if ($schema->hasTable('mail_outbox') && $schema->getTable('mail_outbox')->hasColumn('subject')) {
            $this->addSql('ALTER TABLE mail_outbox CHANGE subject subject VARCHAR(255) NOT NULL');
        }

        if ($schema->hasTable('shift_change_proposals')) {
            $table = $schema->getTable('shift_change_proposals');
            $clauses = [];
            if ($table->hasColumn('initiator_original_summary')) {
                $clauses[] = 'CHANGE initiator_original_summary initiator_original_summary VARCHAR(160) NOT NULL';
            }
            if ($table->hasColumn('partner_original_summary')) {
                $clauses[] = 'CHANGE partner_original_summary partner_original_summary VARCHAR(160) DEFAULT NULL';
            }
            if ($clauses !== []) {
                $this->addSql('ALTER TABLE shift_change_proposals '.implode(', ', $clauses));
            }
        }
    }

    private function upSqlite(Schema $schema): void
    {
        if ($schema->hasTable('mail_outbox') && $schema->getTable('mail_outbox')->hasColumn('subject')) {
            $this->rebuildMailOutboxSqlite('CLOB NOT NULL');
        }

        if ($schema->hasTable('shift_change_proposals')) {
            $this->rebuildShiftChangeProposalsSqlite('CLOB NOT NULL', 'CLOB DEFAULT NULL');
        }
    }

    private function downSqlite(Schema $schema): void
    {
        if ($schema->hasTable('mail_outbox') && $schema->getTable('mail_outbox')->hasColumn('subject')) {
            $this->rebuildMailOutboxSqlite('VARCHAR(255) NOT NULL');
        }

        if ($schema->hasTable('shift_change_proposals')) {
            $this->rebuildShiftChangeProposalsSqlite('VARCHAR(160) NOT NULL', 'VARCHAR(160) DEFAULT NULL');
        }
    }

    private function rebuildMailOutboxSqlite(string $subjectType): void
    {
        $cols = 'id, mail_config_id, scope_type, scope_target_id, recipient_email, recipient_name, reply_to_email, subject, body_text, body_html, priority, status, attempts, max_attempts, next_attempt_at, locked_at, sent_at, last_error, created_at';

        $this->addSql('CREATE TEMPORARY TABLE __temp__mail_outbox AS SELECT '.$cols.' FROM mail_outbox');
        $this->addSql('DROP TABLE mail_outbox');
        $this->addSql(sprintf(<<<'SQL'
            CREATE TABLE mail_outbox (
                id VARCHAR(36) NOT NULL,
                mail_config_id VARCHAR(36) NOT NULL,
                scope_type VARCHAR(32) NOT NULL,
                scope_target_id VARCHAR(36) DEFAULT NULL,
                recipient_email VARCHAR(180) NOT NULL,
                recipient_name VARCHAR(120) DEFAULT NULL,
                reply_to_email VARCHAR(180) DEFAULT NULL,
                subject %s,
                body_text CLOB DEFAULT NULL,
                body_html CLOB DEFAULT NULL,
                priority INTEGER DEFAULT 50 NOT NULL,
                status VARCHAR(16) DEFAULT 'pending' NOT NULL,
                attempts INTEGER DEFAULT 0 NOT NULL,
                max_attempts INTEGER DEFAULT 5 NOT NULL,
                next_attempt_at DATETIME NOT NULL,
                locked_at DATETIME DEFAULT NULL,
                sent_at DATETIME DEFAULT NULL,
                last_error VARCHAR(500) DEFAULT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id)
            )
        SQL, $subjectType));
        $this->addSql('INSERT INTO mail_outbox ('.$cols.') SELECT '.$cols.' FROM __temp__mail_outbox');
        $this->addSql('DROP TABLE __temp__mail_outbox');
        $this->addSql('CREATE INDEX idx_mail_outbox_poll ON mail_outbox (status, mail_config_id, next_attempt_at, priority, created_at)');
        $this->addSql('CREATE INDEX idx_mail_outbox_rate_limit ON mail_outbox (mail_config_id, status, sent_at)');
        $this->addSql('CREATE INDEX idx_mail_outbox_stale_lock ON mail_outbox (status, locked_at)');
        $this->addSql('CREATE INDEX idx_mail_outbox_cleanup ON mail_outbox (status, created_at)');
    }

    private function rebuildShiftChangeProposalsSqlite(string $initiatorType, string $partnerType): void
    {
        $cols = 'id, facility_id, work_date, partner_work_date, type, status, initiator_staff_id, initiator_user_id, partner_staff_id, initiator_original_summary, initiator_proposed_block1_json, initiator_proposed_block2_json, partner_original_summary, partner_proposed_block1_json, partner_proposed_block2_json, reason, initiator_accepted_at, partner_accepted_at, partner_accepted_by_user_id, approved_by_user_id, approved_by_display_name, decision_reason, decided_at, coverage_warning_summary, proposed_initiator_start_time, proposed_initiator_end_time, proposed_partner_start_time, proposed_partner_end_time, time_adjustment_requested, initiator_original_duration_minutes, partner_original_duration_minutes, created_at';

        $this->addSql('CREATE TEMPORARY TABLE __temp__shift_change_proposals AS SELECT '.$cols.' FROM shift_change_proposals');
        $this->addSql('DROP TABLE shift_change_proposals');
        $this->addSql(sprintf(<<<'SQL'
            CREATE TABLE shift_change_proposals (
                id VARCHAR(36) NOT NULL,
                facility_id VARCHAR(36) NOT NULL,
                work_date DATE NOT NULL,
                partner_work_date DATE DEFAULT NULL,
                type VARCHAR(32) NOT NULL,
                status VARCHAR(32) NOT NULL,
                initiator_staff_id VARCHAR(36) NOT NULL,
                initiator_user_id VARCHAR(36) NOT NULL,
                partner_staff_id VARCHAR(36) DEFAULT NULL,
                initiator_original_summary %s,
                initiator_proposed_block1_json CLOB NOT NULL,
                initiator_proposed_block2_json CLOB DEFAULT NULL,
                partner_original_summary %s,
                partner_proposed_block1_json CLOB DEFAULT NULL,
                partner_proposed_block2_json CLOB DEFAULT NULL,
                reason CLOB DEFAULT NULL,
                initiator_accepted_at DATETIME NOT NULL,
                partner_accepted_at DATETIME DEFAULT NULL,
                partner_accepted_by_user_id VARCHAR(36) DEFAULT NULL,
                approved_by_user_id VARCHAR(36) DEFAULT NULL,
                approved_by_display_name VARCHAR(160) DEFAULT NULL,
                decision_reason CLOB DEFAULT NULL,
                decided_at DATETIME DEFAULT NULL,
                coverage_warning_summary CLOB DEFAULT NULL,
                proposed_initiator_start_time VARCHAR(5) DEFAULT NULL,
                proposed_initiator_end_time VARCHAR(5) DEFAULT NULL,
                proposed_partner_start_time VARCHAR(5) DEFAULT NULL,
                proposed_partner_end_time VARCHAR(5) DEFAULT NULL,
                time_adjustment_requested BOOLEAN DEFAULT 0 NOT NULL,
                initiator_original_duration_minutes INTEGER DEFAULT NULL,
                partner_original_duration_minutes INTEGER DEFAULT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id)
            )
        SQL, $initiatorType, $partnerType));
        $this->addSql('INSERT INTO shift_change_proposals ('.$cols.') SELECT '.$cols.' FROM __temp__shift_change_proposals');
        $this->addSql('DROP TABLE __temp__shift_change_proposals');
        $this->addSql('CREATE INDEX idx_shift_change_facility_status ON shift_change_proposals (facility_id, status)');
        $this->addSql('CREATE INDEX idx_shift_change_facility_date ON shift_change_proposals (facility_id, work_date)');
        $this->addSql('CREATE INDEX idx_shift_change_facility_initiator ON shift_change_proposals (facility_id, initiator_staff_id)');
        $this->addSql('CREATE INDEX idx_shift_change_facility_partner ON shift_change_proposals (facility_id, partner_staff_id)');
    }
}
