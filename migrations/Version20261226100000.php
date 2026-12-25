<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 19-2: Add rate-limit and optional per-config custom mail cron columns to mail_configurations and create mail_outbox queue table.';
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($schema->hasTable('mail_configurations')) {
            $mailTable = $schema->getTable('mail_configurations');

            if (!$mailTable->hasColumn('rate_limit_per_run')) {
                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? 'ALTER TABLE mail_configurations ADD rate_limit_per_run INT DEFAULT 20 NOT NULL'
                    : 'ALTER TABLE mail_configurations ADD COLUMN rate_limit_per_run INTEGER DEFAULT 20 NOT NULL');
            }

            if (!$mailTable->hasColumn('rate_limit_per_hour')) {
                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? 'ALTER TABLE mail_configurations ADD rate_limit_per_hour INT DEFAULT 60 NOT NULL'
                    : 'ALTER TABLE mail_configurations ADD COLUMN rate_limit_per_hour INTEGER DEFAULT 60 NOT NULL');
            }

            if (!$mailTable->hasColumn('rate_limit_per_day')) {
                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? 'ALTER TABLE mail_configurations ADD rate_limit_per_day INT DEFAULT 300 NOT NULL'
                    : 'ALTER TABLE mail_configurations ADD COLUMN rate_limit_per_day INTEGER DEFAULT 300 NOT NULL');
            }

            if (!$mailTable->hasColumn('custom_cron_enabled')) {
                if ($platform instanceof AbstractMySQLPlatform) {
                    $this->addSql('ALTER TABLE mail_configurations ADD custom_cron_enabled TINYINT(1) DEFAULT 0 NOT NULL');
                } elseif ($platform instanceof SQLitePlatform) {
                    $this->addSql('ALTER TABLE mail_configurations ADD COLUMN custom_cron_enabled BOOLEAN DEFAULT 0 NOT NULL');
                } else {
                    $this->addSql('ALTER TABLE mail_configurations ADD COLUMN custom_cron_enabled BOOLEAN DEFAULT 0 NOT NULL');
                }
            }

            if (!$mailTable->hasColumn('custom_cron_secret_encrypted')) {
                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? 'ALTER TABLE mail_configurations ADD custom_cron_secret_encrypted LONGTEXT DEFAULT NULL'
                    : 'ALTER TABLE mail_configurations ADD COLUMN custom_cron_secret_encrypted CLOB DEFAULT NULL');
            }

            if (!$mailTable->hasColumn('custom_cron_last_run_at')) {
                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? 'ALTER TABLE mail_configurations ADD custom_cron_last_run_at DATETIME DEFAULT NULL'
                    : 'ALTER TABLE mail_configurations ADD COLUMN custom_cron_last_run_at DATETIME DEFAULT NULL');
            }

            if (!$mailTable->hasIndex('idx_mail_config_custom_cron')) {
                $this->addSql('CREATE INDEX idx_mail_config_custom_cron ON mail_configurations (custom_cron_enabled, is_active)');
            }
        }

        if (!$schema->hasTable('mail_outbox')) {
            if ($platform instanceof AbstractMySQLPlatform) {
                $this->addSql(
                    'CREATE TABLE mail_outbox (id VARCHAR(36) NOT NULL, mail_config_id VARCHAR(36) NOT NULL, scope_type VARCHAR(32) NOT NULL, scope_target_id VARCHAR(36) DEFAULT NULL, recipient_email VARCHAR(180) NOT NULL, recipient_name VARCHAR(120) DEFAULT NULL, reply_to_email VARCHAR(180) DEFAULT NULL, subject VARCHAR(255) NOT NULL, body_text LONGTEXT DEFAULT NULL, body_html LONGTEXT DEFAULT NULL, priority INT DEFAULT 50 NOT NULL, status VARCHAR(16) DEFAULT \'pending\' NOT NULL, attempts INT DEFAULT 0 NOT NULL, max_attempts INT DEFAULT 5 NOT NULL, next_attempt_at DATETIME NOT NULL, locked_at DATETIME DEFAULT NULL, sent_at DATETIME DEFAULT NULL, last_error VARCHAR(500) DEFAULT NULL, created_at DATETIME NOT NULL, INDEX idx_mail_outbox_poll (status, mail_config_id, next_attempt_at, priority, created_at), INDEX idx_mail_outbox_rate_limit (mail_config_id, status, sent_at), INDEX idx_mail_outbox_stale_lock (status, locked_at), INDEX idx_mail_outbox_cleanup (status, created_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB',
                );
            } else {
                $this->addSql(
                    'CREATE TABLE mail_outbox (id VARCHAR(36) NOT NULL, mail_config_id VARCHAR(36) NOT NULL, scope_type VARCHAR(32) NOT NULL, scope_target_id VARCHAR(36) DEFAULT NULL, recipient_email VARCHAR(180) NOT NULL, recipient_name VARCHAR(120) DEFAULT NULL, reply_to_email VARCHAR(180) DEFAULT NULL, subject VARCHAR(255) NOT NULL, body_text CLOB DEFAULT NULL, body_html CLOB DEFAULT NULL, priority INTEGER DEFAULT 50 NOT NULL, status VARCHAR(16) DEFAULT \'pending\' NOT NULL, attempts INTEGER DEFAULT 0 NOT NULL, max_attempts INTEGER DEFAULT 5 NOT NULL, next_attempt_at DATETIME NOT NULL, locked_at DATETIME DEFAULT NULL, sent_at DATETIME DEFAULT NULL, last_error VARCHAR(500) DEFAULT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id))',
                );
                $this->addSql('CREATE INDEX idx_mail_outbox_poll ON mail_outbox (status, mail_config_id, next_attempt_at, priority, created_at)');
                $this->addSql('CREATE INDEX idx_mail_outbox_rate_limit ON mail_outbox (mail_config_id, status, sent_at)');
                $this->addSql('CREATE INDEX idx_mail_outbox_stale_lock ON mail_outbox (status, locked_at)');
                $this->addSql('CREATE INDEX idx_mail_outbox_cleanup ON mail_outbox (status, created_at)');
            }
        }
    }

    public function down(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($schema->hasTable('mail_outbox')) {
            $this->addSql('DROP TABLE mail_outbox');
        }

        if ($schema->hasTable('mail_configurations')) {
            $mailTable = $schema->getTable('mail_configurations');

            if ($mailTable->hasIndex('idx_mail_config_custom_cron')) {
                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? 'DROP INDEX idx_mail_config_custom_cron ON mail_configurations'
                    : 'DROP INDEX idx_mail_config_custom_cron');
            }

            foreach ([
                'custom_cron_last_run_at',
                'custom_cron_secret_encrypted',
                'custom_cron_enabled',
                'rate_limit_per_day',
                'rate_limit_per_hour',
                'rate_limit_per_run',
            ] as $column) {
                if ($mailTable->hasColumn($column)) {
                    $this->addSql($platform instanceof AbstractMySQLPlatform
                        ? sprintf('ALTER TABLE mail_configurations DROP %s', $column)
                        : sprintf('ALTER TABLE mail_configurations DROP COLUMN %s', $column));
                }
            }
        }
    }
}
