<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 19-1: Add self-service email Double-Opt-In columns to app_user, allow_system_mail_fallback to carriers and facility, and flip mail_configurations.global_fallback_allowed default to 0.';
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($schema->hasTable('app_user')) {
            $userTable = $schema->getTable('app_user');

            if (!$userTable->hasColumn('pending_email')) {
                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? 'ALTER TABLE app_user ADD pending_email VARCHAR(180) DEFAULT NULL'
                    : 'ALTER TABLE app_user ADD COLUMN pending_email VARCHAR(180) DEFAULT NULL');
            }

            if (!$userTable->hasColumn('pending_email_token_hash')) {
                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? 'ALTER TABLE app_user ADD pending_email_token_hash VARCHAR(64) DEFAULT NULL'
                    : 'ALTER TABLE app_user ADD COLUMN pending_email_token_hash VARCHAR(64) DEFAULT NULL');
            }

            if (!$userTable->hasColumn('pending_email_expires_at')) {
                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? 'ALTER TABLE app_user ADD pending_email_expires_at DATETIME DEFAULT NULL'
                    : 'ALTER TABLE app_user ADD COLUMN pending_email_expires_at DATETIME DEFAULT NULL');
            }

            if (!$userTable->hasIndex('idx_app_user_pending_email_token')) {
                $this->addSql('CREATE INDEX idx_app_user_pending_email_token ON app_user (pending_email_token_hash)');
            }
        }

        if ($schema->hasTable('carriers')) {
            $carrierTable = $schema->getTable('carriers');

            if (!$carrierTable->hasColumn('allow_system_mail_fallback')) {
                if ($platform instanceof AbstractMySQLPlatform) {
                    $this->addSql('ALTER TABLE carriers ADD allow_system_mail_fallback TINYINT(1) DEFAULT 0 NOT NULL');
                } elseif ($platform instanceof SQLitePlatform) {
                    $this->addSql('ALTER TABLE carriers ADD COLUMN allow_system_mail_fallback BOOLEAN DEFAULT 0 NOT NULL');
                } else {
                    $this->addSql('ALTER TABLE carriers ADD COLUMN allow_system_mail_fallback BOOLEAN DEFAULT 0 NOT NULL');
                }
            }
        }

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');

            if (!$facilityTable->hasColumn('allow_system_mail_fallback')) {
                if ($platform instanceof AbstractMySQLPlatform) {
                    $this->addSql('ALTER TABLE facility ADD allow_system_mail_fallback TINYINT(1) DEFAULT 0 NOT NULL');
                } elseif ($platform instanceof SQLitePlatform) {
                    $this->addSql('ALTER TABLE facility ADD COLUMN allow_system_mail_fallback BOOLEAN DEFAULT 0 NOT NULL');
                } else {
                    $this->addSql('ALTER TABLE facility ADD COLUMN allow_system_mail_fallback BOOLEAN DEFAULT 0 NOT NULL');
                }
            }
        }

        if ($schema->hasTable('mail_configurations')) {
            $mailTable = $schema->getTable('mail_configurations');
            if ($mailTable->hasColumn('global_fallback_allowed')) {
                $currentDefault = $mailTable->getColumn('global_fallback_allowed')->getDefault();
                $alreadyZero = $currentDefault === 0 || $currentDefault === '0' || $currentDefault === false;

                if (!$alreadyZero) {
                    if ($platform instanceof AbstractMySQLPlatform) {
                        $this->addSql('ALTER TABLE mail_configurations MODIFY global_fallback_allowed TINYINT(1) DEFAULT 0 NOT NULL');
                    } elseif ($platform instanceof SQLitePlatform) {
                        $this->recreateSqliteMailConfigurationsTable(0);
                    }
                }
            }
        }
    }

    public function down(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($schema->hasTable('mail_configurations')) {
            $mailTable = $schema->getTable('mail_configurations');
            if ($mailTable->hasColumn('global_fallback_allowed')) {
                if ($platform instanceof AbstractMySQLPlatform) {
                    $this->addSql('ALTER TABLE mail_configurations MODIFY global_fallback_allowed TINYINT(1) DEFAULT 1 NOT NULL');
                } elseif ($platform instanceof SQLitePlatform) {
                    $this->recreateSqliteMailConfigurationsTable(1);
                }
            }
        }

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');
            if ($facilityTable->hasColumn('allow_system_mail_fallback')) {
                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? 'ALTER TABLE facility DROP allow_system_mail_fallback'
                    : 'ALTER TABLE facility DROP COLUMN allow_system_mail_fallback');
            }
        }

        if ($schema->hasTable('carriers')) {
            $carrierTable = $schema->getTable('carriers');
            if ($carrierTable->hasColumn('allow_system_mail_fallback')) {
                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? 'ALTER TABLE carriers DROP allow_system_mail_fallback'
                    : 'ALTER TABLE carriers DROP COLUMN allow_system_mail_fallback');
            }
        }

        if ($schema->hasTable('app_user')) {
            $userTable = $schema->getTable('app_user');

            if ($userTable->hasIndex('idx_app_user_pending_email_token')) {
                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? 'DROP INDEX idx_app_user_pending_email_token ON app_user'
                    : 'DROP INDEX idx_app_user_pending_email_token');
            }

            if ($userTable->hasColumn('pending_email_expires_at')) {
                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? 'ALTER TABLE app_user DROP pending_email_expires_at'
                    : 'ALTER TABLE app_user DROP COLUMN pending_email_expires_at');
            }

            if ($userTable->hasColumn('pending_email_token_hash')) {
                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? 'ALTER TABLE app_user DROP pending_email_token_hash'
                    : 'ALTER TABLE app_user DROP COLUMN pending_email_token_hash');
            }

            if ($userTable->hasColumn('pending_email')) {
                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? 'ALTER TABLE app_user DROP pending_email'
                    : 'ALTER TABLE app_user DROP COLUMN pending_email');
            }
        }
    }

    private function recreateSqliteMailConfigurationsTable(int $globalFallbackDefault): void
    {
        $columns = 'id, scope_key, scope_type, scope_target_id, is_active, global_fallback_allowed, driver, from_email, from_name, reply_to_email, settings_json, encrypted_secrets_json, triggers_json, last_test_at, last_test_succeeded, last_test_error, updated_by_display_name, created_at, updated_at';

        $this->addSql(sprintf('CREATE TEMPORARY TABLE __temp__mail_configurations AS SELECT %s FROM mail_configurations', $columns));
        $this->addSql('DROP TABLE mail_configurations');
        $this->addSql(sprintf(
            'CREATE TABLE mail_configurations (id VARCHAR(36) NOT NULL, scope_key VARCHAR(64) NOT NULL, scope_type VARCHAR(32) NOT NULL, scope_target_id VARCHAR(36) DEFAULT NULL, is_active BOOLEAN DEFAULT 0 NOT NULL, global_fallback_allowed BOOLEAN DEFAULT %d NOT NULL, driver VARCHAR(32) NOT NULL, from_email VARCHAR(180) NOT NULL, from_name VARCHAR(120) NOT NULL, reply_to_email VARCHAR(180) DEFAULT NULL, settings_json CLOB NOT NULL, encrypted_secrets_json CLOB DEFAULT NULL, triggers_json CLOB NOT NULL, last_test_at DATETIME DEFAULT NULL, last_test_succeeded BOOLEAN DEFAULT NULL, last_test_error VARCHAR(500) DEFAULT NULL, updated_by_display_name VARCHAR(120) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id))',
            $globalFallbackDefault,
        ));
        $this->addSql(sprintf('INSERT INTO mail_configurations (%s) SELECT %s FROM __temp__mail_configurations', $columns, $columns));
        $this->addSql('DROP TABLE __temp__mail_configurations');
        $this->addSql('CREATE UNIQUE INDEX uniq_mail_config_scope_key ON mail_configurations (scope_key)');
        $this->addSql('CREATE INDEX idx_mail_config_scope_lookup ON mail_configurations (scope_type, scope_target_id)');
    }
}
