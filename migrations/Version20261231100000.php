<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 21-3: Add admin routine notification opt-in toggle, notification reference index, and internal support/bug ticket tables.';
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $isMysql = $platform instanceof AbstractMySQLPlatform;

        if ($schema->hasTable('app_user')) {
            $userTable = $schema->getTable('app_user');
            if (!$userTable->hasColumn('receive_admin_facility_notifications')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE app_user ADD receive_admin_facility_notifications TINYINT(1) DEFAULT 0 NOT NULL'
                    : 'ALTER TABLE app_user ADD COLUMN receive_admin_facility_notifications BOOLEAN DEFAULT 0 NOT NULL');
            }
        }

        if ($schema->hasTable('user_notifications')) {
            $notifTable = $schema->getTable('user_notifications');
            if (!$notifTable->hasColumn('reference_type')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE user_notifications ADD reference_type VARCHAR(32) DEFAULT NULL'
                    : 'ALTER TABLE user_notifications ADD COLUMN reference_type VARCHAR(32) DEFAULT NULL');
            }

            if (!$notifTable->hasColumn('reference_id')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE user_notifications ADD reference_id VARCHAR(36) DEFAULT NULL'
                    : 'ALTER TABLE user_notifications ADD COLUMN reference_id VARCHAR(36) DEFAULT NULL');
            }

            if (!$notifTable->hasIndex('idx_user_notifications_ref')) {
                $this->addSql('CREATE INDEX idx_user_notifications_ref ON user_notifications (reference_type, reference_id, is_read)');
            }
        }

        if (!$schema->hasTable('support_tickets')) {
            if ($isMysql) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE support_tickets (
                        id VARCHAR(36) NOT NULL,
                        ticket_number VARCHAR(32) NOT NULL,
                        category VARCHAR(24) NOT NULL,
                        urgency VARCHAR(24) NOT NULL,
                        urgency_rank INT NOT NULL,
                        status VARCHAR(24) NOT NULL,
                        subject VARCHAR(180) NOT NULL,
                        description LONGTEXT NOT NULL,
                        reporter_user_id VARCHAR(36) DEFAULT NULL,
                        reporter_name_snapshot VARCHAR(160) DEFAULT NULL,
                        reporter_role_snapshot VARCHAR(64) NOT NULL,
                        context_carrier_id VARCHAR(36) DEFAULT NULL,
                        context_facility_id VARCHAR(36) DEFAULT NULL,
                        context_facility_name VARCHAR(160) DEFAULT NULL,
                        context_route VARCHAR(255) DEFAULT NULL,
                        assigned_admin_user_id VARCHAR(36) DEFAULT NULL,
                        in_progress_by_user_id VARCHAR(36) DEFAULT NULL,
                        internal_note LONGTEXT DEFAULT NULL,
                        reporter_reply LONGTEXT DEFAULT NULL,
                        resolved_by_user_id VARCHAR(36) DEFAULT NULL,
                        resolved_at DATETIME DEFAULT NULL,
                        created_at DATETIME NOT NULL,
                        updated_at DATETIME NOT NULL,
                        UNIQUE INDEX uniq_support_tickets_number (ticket_number),
                        INDEX idx_support_tickets_status_urgency_created (status, urgency_rank, created_at),
                        INDEX idx_support_tickets_assigned_status_urgency (assigned_admin_user_id, status, urgency_rank),
                        INDEX idx_support_tickets_reporter_created (reporter_user_id, created_at),
                        PRIMARY KEY(id)
                    ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
                SQL);
            } else {
                $this->addSql(<<<'SQL'
                    CREATE TABLE support_tickets (
                        id VARCHAR(36) NOT NULL,
                        ticket_number VARCHAR(32) NOT NULL,
                        category VARCHAR(24) NOT NULL,
                        urgency VARCHAR(24) NOT NULL,
                        urgency_rank INTEGER NOT NULL,
                        status VARCHAR(24) NOT NULL,
                        subject VARCHAR(180) NOT NULL,
                        description CLOB NOT NULL,
                        reporter_user_id VARCHAR(36) DEFAULT NULL,
                        reporter_name_snapshot VARCHAR(160) DEFAULT NULL,
                        reporter_role_snapshot VARCHAR(64) NOT NULL,
                        context_carrier_id VARCHAR(36) DEFAULT NULL,
                        context_facility_id VARCHAR(36) DEFAULT NULL,
                        context_facility_name VARCHAR(160) DEFAULT NULL,
                        context_route VARCHAR(255) DEFAULT NULL,
                        assigned_admin_user_id VARCHAR(36) DEFAULT NULL,
                        in_progress_by_user_id VARCHAR(36) DEFAULT NULL,
                        internal_note CLOB DEFAULT NULL,
                        reporter_reply CLOB DEFAULT NULL,
                        resolved_by_user_id VARCHAR(36) DEFAULT NULL,
                        resolved_at DATETIME DEFAULT NULL,
                        created_at DATETIME NOT NULL,
                        updated_at DATETIME NOT NULL,
                        PRIMARY KEY(id)
                    )
                SQL);
                $this->addSql('CREATE UNIQUE INDEX uniq_support_tickets_number ON support_tickets (ticket_number)');
                $this->addSql('CREATE INDEX idx_support_tickets_status_urgency_created ON support_tickets (status, urgency_rank, created_at)');
                $this->addSql('CREATE INDEX idx_support_tickets_assigned_status_urgency ON support_tickets (assigned_admin_user_id, status, urgency_rank)');
                $this->addSql('CREATE INDEX idx_support_tickets_reporter_created ON support_tickets (reporter_user_id, created_at)');
            }
        }

        if (!$schema->hasTable('support_tags')) {
            if ($isMysql) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE support_tags (
                        id VARCHAR(36) NOT NULL,
                        name VARCHAR(50) NOT NULL,
                        slug VARCHAR(60) NOT NULL,
                        created_at DATETIME NOT NULL,
                        UNIQUE INDEX uniq_support_tags_slug (slug),
                        PRIMARY KEY(id)
                    ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
                SQL);
            } else {
                $this->addSql(<<<'SQL'
                    CREATE TABLE support_tags (
                        id VARCHAR(36) NOT NULL,
                        name VARCHAR(50) NOT NULL,
                        slug VARCHAR(60) NOT NULL,
                        created_at DATETIME NOT NULL,
                        PRIMARY KEY(id)
                    )
                SQL);
                $this->addSql('CREATE UNIQUE INDEX uniq_support_tags_slug ON support_tags (slug)');
            }
        }

        if (!$schema->hasTable('support_ticket_tags')) {
            if ($isMysql) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE support_ticket_tags (
                        ticket_id VARCHAR(36) NOT NULL,
                        tag_id VARCHAR(36) NOT NULL,
                        INDEX idx_support_ticket_tags_tag (tag_id),
                        PRIMARY KEY(ticket_id, tag_id)
                    ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
                SQL);
            } else {
                $this->addSql(<<<'SQL'
                    CREATE TABLE support_ticket_tags (
                        ticket_id VARCHAR(36) NOT NULL,
                        tag_id VARCHAR(36) NOT NULL,
                        PRIMARY KEY(ticket_id, tag_id)
                    )
                SQL);
                $this->addSql('CREATE INDEX idx_support_ticket_tags_tag ON support_ticket_tags (tag_id)');
            }
        }
    }

    public function down(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $isMysql = $platform instanceof AbstractMySQLPlatform;

        if ($schema->hasTable('support_ticket_tags')) {
            $this->addSql('DROP TABLE support_ticket_tags');
        }

        if ($schema->hasTable('support_tags')) {
            $this->addSql('DROP TABLE support_tags');
        }

        if ($schema->hasTable('support_tickets')) {
            $this->addSql('DROP TABLE support_tickets');
        }

        if ($schema->hasTable('user_notifications')) {
            $notifTable = $schema->getTable('user_notifications');
            if ($notifTable->hasIndex('idx_user_notifications_ref')) {
                $this->addSql($isMysql
                    ? 'DROP INDEX idx_user_notifications_ref ON user_notifications'
                    : 'DROP INDEX idx_user_notifications_ref');
            }

            if ($notifTable->hasColumn('reference_id')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE user_notifications DROP reference_id'
                    : 'ALTER TABLE user_notifications DROP COLUMN reference_id');
            }

            if ($notifTable->hasColumn('reference_type')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE user_notifications DROP reference_type'
                    : 'ALTER TABLE user_notifications DROP COLUMN reference_type');
            }
        }

        if ($schema->hasTable('app_user')) {
            $userTable = $schema->getTable('app_user');
            if ($userTable->hasColumn('receive_admin_facility_notifications')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE app_user DROP receive_admin_facility_notifications'
                    : 'ALTER TABLE app_user DROP COLUMN receive_admin_facility_notifications');
            }
        }
    }
}
