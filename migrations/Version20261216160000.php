<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Milestone 11B: add app_user.mail_preferences_json and password_reset_tokens table.';
    }

    public function up(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('app_user') && !$schema->getTable('app_user')->hasColumn('mail_preferences_json')) {
            if ($isSqlite) {
                $this->addSql('ALTER TABLE app_user ADD COLUMN mail_preferences_json CLOB DEFAULT NULL');
            } else {
                $this->addSql('ALTER TABLE app_user ADD mail_preferences_json JSON DEFAULT NULL AFTER avatar_filename');
            }
        }

        if (!$schema->hasTable('password_reset_tokens')) {
            if ($isSqlite) {
                $this->addSql(
                    'CREATE TABLE password_reset_tokens (id VARCHAR(36) NOT NULL, user_id CHAR(36) NOT NULL, token_hash CHAR(64) NOT NULL, expires_at DATETIME NOT NULL, used_at DATETIME DEFAULT NULL, requested_from_ip VARCHAR(45) DEFAULT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id))'
                );
                $this->addSql('CREATE UNIQUE INDEX uniq_password_reset_token_hash ON password_reset_tokens (token_hash)');
                $this->addSql('CREATE INDEX idx_password_reset_user_id ON password_reset_tokens (user_id)');
            } else {
                $this->addSql(
                    'CREATE TABLE password_reset_tokens (id VARCHAR(36) NOT NULL, user_id CHAR(36) NOT NULL, token_hash CHAR(64) NOT NULL, expires_at DATETIME NOT NULL, used_at DATETIME DEFAULT NULL, requested_from_ip VARCHAR(45) DEFAULT NULL, created_at DATETIME NOT NULL, UNIQUE INDEX uniq_password_reset_token_hash (token_hash), INDEX idx_password_reset_user_id (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
                );
            }
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('password_reset_tokens')) {
            $this->addSql('DROP TABLE password_reset_tokens');
        }

        if ($schema->hasTable('app_user') && $schema->getTable('app_user')->hasColumn('mail_preferences_json')) {
            $this->addSql('ALTER TABLE app_user DROP COLUMN mail_preferences_json');
        }
    }
}
