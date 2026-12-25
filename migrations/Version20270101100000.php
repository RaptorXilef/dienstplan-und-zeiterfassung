<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 22-1: Add support_ticket_messages table for two-way ticket chat and support_tickets.resolved_by_reporter flag.';
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $isMysql = $platform instanceof AbstractMySQLPlatform;

        if ($schema->hasTable('support_tickets')) {
            $ticketsTable = $schema->getTable('support_tickets');
            if (!$ticketsTable->hasColumn('resolved_by_reporter')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE support_tickets ADD resolved_by_reporter TINYINT(1) DEFAULT 0 NOT NULL'
                    : 'ALTER TABLE support_tickets ADD COLUMN resolved_by_reporter BOOLEAN DEFAULT 0 NOT NULL');
            }
        }

        if (!$schema->hasTable('support_ticket_messages')) {
            if ($isMysql) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE support_ticket_messages (
                        id VARCHAR(36) NOT NULL,
                        ticket_id VARCHAR(36) NOT NULL,
                        author_user_id VARCHAR(36) DEFAULT NULL,
                        author_name_snapshot VARCHAR(160) DEFAULT NULL,
                        author_side VARCHAR(16) NOT NULL,
                        body LONGTEXT NOT NULL,
                        created_at DATETIME NOT NULL,
                        INDEX idx_support_ticket_messages_ticket_created (ticket_id, created_at),
                        INDEX idx_support_ticket_messages_author (author_user_id),
                        PRIMARY KEY(id)
                    ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
                SQL);
            } else {
                $this->addSql(<<<'SQL'
                    CREATE TABLE support_ticket_messages (
                        id VARCHAR(36) NOT NULL,
                        ticket_id VARCHAR(36) NOT NULL,
                        author_user_id VARCHAR(36) DEFAULT NULL,
                        author_name_snapshot VARCHAR(160) DEFAULT NULL,
                        author_side VARCHAR(16) NOT NULL,
                        body CLOB NOT NULL,
                        created_at DATETIME NOT NULL,
                        PRIMARY KEY(id)
                    )
                SQL);
                $this->addSql('CREATE INDEX idx_support_ticket_messages_ticket_created ON support_ticket_messages (ticket_id, created_at)');
                $this->addSql('CREATE INDEX idx_support_ticket_messages_author ON support_ticket_messages (author_user_id)');
            }
        }
    }

    public function down(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $isMysql = $platform instanceof AbstractMySQLPlatform;

        if ($schema->hasTable('support_ticket_messages')) {
            $this->addSql('DROP TABLE support_ticket_messages');
        }

        if ($schema->hasTable('support_tickets')) {
            $ticketsTable = $schema->getTable('support_tickets');
            if ($ticketsTable->hasColumn('resolved_by_reporter')) {
                $this->addSql($isMysql
                    ? 'ALTER TABLE support_tickets DROP resolved_by_reporter'
                    : 'ALTER TABLE support_tickets DROP COLUMN resolved_by_reporter');
            }
        }
    }
}
