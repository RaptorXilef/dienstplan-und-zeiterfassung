<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add MFA (TOTP, hashed recovery codes) columns to app_user and create user_passkeys table for WebAuthn passkeys.';
    }

    public function up(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            if ($schema->hasTable('app_user')) {
                $userTable = $schema->getTable('app_user');
                if (!$userTable->hasColumn('totp_enabled')) {
                    $this->addSql('ALTER TABLE app_user ADD COLUMN totp_enabled BOOLEAN NOT NULL DEFAULT 0');
                }
                if (!$userTable->hasColumn('totp_secret_encrypted')) {
                    $this->addSql('ALTER TABLE app_user ADD COLUMN totp_secret_encrypted CLOB DEFAULT NULL');
                }
                if (!$userTable->hasColumn('last_totp_time_slice')) {
                    $this->addSql('ALTER TABLE app_user ADD COLUMN last_totp_time_slice INTEGER DEFAULT NULL');
                }
                if (!$userTable->hasColumn('recovery_code_hashes')) {
                    $this->addSql("ALTER TABLE app_user ADD COLUMN recovery_code_hashes CLOB NOT NULL DEFAULT '[]'");
                }
            }
            if (!$schema->hasTable('user_passkeys')) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE user_passkeys (
                        id VARCHAR(36) NOT NULL,
                        user_id VARCHAR(36) NOT NULL,
                        credential_id_hash VARCHAR(64) NOT NULL,
                        credential_id CLOB NOT NULL,
                        public_key_credential_source_json CLOB NOT NULL,
                        label VARCHAR(100) NOT NULL,
                        sign_count INTEGER NOT NULL,
                        transports CLOB NOT NULL,
                        created_at DATETIME NOT NULL,
                        last_used_at DATETIME DEFAULT NULL,
                        PRIMARY KEY (id)
                    )
                SQL);
                $this->addSql('CREATE INDEX idx_user_passkeys_user_id ON user_passkeys (user_id)');
                $this->addSql('CREATE UNIQUE INDEX uniq_user_passkeys_credential_id_hash ON user_passkeys (credential_id_hash)');
            }

            return;
        }

        if ($schema->hasTable('app_user')) {
            $userTable = $schema->getTable('app_user');
            if (!$userTable->hasColumn('totp_enabled')) {
                $this->addSql('ALTER TABLE app_user ADD totp_enabled TINYINT NOT NULL DEFAULT 0');
            }
            if (!$userTable->hasColumn('totp_secret_encrypted')) {
                $this->addSql('ALTER TABLE app_user ADD totp_secret_encrypted LONGTEXT DEFAULT NULL');
            }
            if (!$userTable->hasColumn('last_totp_time_slice')) {
                $this->addSql('ALTER TABLE app_user ADD last_totp_time_slice INT DEFAULT NULL');
            }
            if (!$userTable->hasColumn('recovery_code_hashes')) {
                $this->addSql('ALTER TABLE app_user ADD recovery_code_hashes LONGTEXT DEFAULT NULL');
                $this->addSql("UPDATE app_user SET recovery_code_hashes = '[]' WHERE recovery_code_hashes IS NULL");
                $this->addSql('ALTER TABLE app_user CHANGE recovery_code_hashes recovery_code_hashes JSON NOT NULL');
            }
        }

        if (!$schema->hasTable('user_passkeys')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE user_passkeys (
                    id VARCHAR(36) NOT NULL,
                    user_id VARCHAR(36) NOT NULL,
                    credential_id_hash VARCHAR(64) NOT NULL,
                    credential_id LONGTEXT NOT NULL,
                    public_key_credential_source_json LONGTEXT NOT NULL,
                    label VARCHAR(100) NOT NULL,
                    sign_count INT NOT NULL,
                    transports JSON NOT NULL,
                    created_at DATETIME NOT NULL,
                    last_used_at DATETIME DEFAULT NULL,
                    INDEX idx_user_passkeys_user_id (user_id),
                    UNIQUE INDEX uniq_user_passkeys_credential_id_hash (credential_id_hash),
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE user_passkeys');
        $this->addSql('ALTER TABLE app_user DROP totp_enabled, DROP totp_secret_encrypted, DROP last_totp_time_slice, DROP recovery_code_hashes');
    }
}
