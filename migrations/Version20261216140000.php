<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Milestone 11A: add mail_configurations table for 3-tier multi-provider outbound email infrastructure.';
    }

    public function up(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if (!$schema->hasTable('mail_configurations')) {
            if ($isSqlite) {
                $this->addSql(
                    'CREATE TABLE mail_configurations (id VARCHAR(36) NOT NULL, scope_key VARCHAR(64) NOT NULL, scope_type VARCHAR(32) NOT NULL, scope_target_id VARCHAR(36) DEFAULT NULL, is_active BOOLEAN DEFAULT 0 NOT NULL, global_fallback_allowed BOOLEAN DEFAULT 1 NOT NULL, driver VARCHAR(32) NOT NULL, from_email VARCHAR(180) NOT NULL, from_name VARCHAR(120) NOT NULL, reply_to_email VARCHAR(180) DEFAULT NULL, settings_json CLOB NOT NULL, encrypted_secrets_json CLOB DEFAULT NULL, triggers_json CLOB NOT NULL, last_test_at DATETIME DEFAULT NULL, last_test_succeeded BOOLEAN DEFAULT NULL, last_test_error VARCHAR(500) DEFAULT NULL, updated_by_display_name VARCHAR(120) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id))'
                );
                $this->addSql('CREATE UNIQUE INDEX uniq_mail_config_scope_key ON mail_configurations (scope_key)');
                $this->addSql('CREATE INDEX idx_mail_config_scope_lookup ON mail_configurations (scope_type, scope_target_id)');
            } else {
                $this->addSql(
                    'CREATE TABLE mail_configurations (id VARCHAR(36) NOT NULL, scope_key VARCHAR(64) NOT NULL, scope_type VARCHAR(32) NOT NULL, scope_target_id VARCHAR(36) DEFAULT NULL, is_active TINYINT(1) DEFAULT 0 NOT NULL, global_fallback_allowed TINYINT(1) DEFAULT 1 NOT NULL, driver VARCHAR(32) NOT NULL, from_email VARCHAR(180) NOT NULL, from_name VARCHAR(120) NOT NULL, reply_to_email VARCHAR(180) DEFAULT NULL, settings_json JSON NOT NULL, encrypted_secrets_json LONGTEXT DEFAULT NULL, triggers_json JSON NOT NULL, last_test_at DATETIME DEFAULT NULL, last_test_succeeded TINYINT(1) DEFAULT NULL, last_test_error VARCHAR(500) DEFAULT NULL, updated_by_display_name VARCHAR(120) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE INDEX uniq_mail_config_scope_key (scope_key), INDEX idx_mail_config_scope_lookup (scope_type, scope_target_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
                );
            }
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('mail_configurations')) {
            $this->addSql('DROP TABLE mail_configurations');
        }
    }
}
