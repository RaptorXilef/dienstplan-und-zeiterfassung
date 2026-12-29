<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add per-user RFC 6238 TOTP parameter columns to app_user and create system_security_settings table.';
    }

    public function up(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            if ($schema->hasTable('app_user')) {
                $userTable = $schema->getTable('app_user');
                if (!$userTable->hasColumn('totp_algorithm')) {
                    $this->addSql("ALTER TABLE app_user ADD COLUMN totp_algorithm VARCHAR(16) NOT NULL DEFAULT 'sha1'");
                }
                if (!$userTable->hasColumn('totp_digits')) {
                    $this->addSql('ALTER TABLE app_user ADD COLUMN totp_digits INTEGER NOT NULL DEFAULT 6');
                }
                if (!$userTable->hasColumn('totp_period')) {
                    $this->addSql('ALTER TABLE app_user ADD COLUMN totp_period INTEGER NOT NULL DEFAULT 30');
                }
            }
            if (!$schema->hasTable('system_security_settings')) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE system_security_settings (
                        id VARCHAR(32) NOT NULL,
                        default_totp_algorithm VARCHAR(16) NOT NULL DEFAULT 'sha1',
                        default_totp_digits INTEGER NOT NULL DEFAULT 6,
                        default_totp_period INTEGER NOT NULL DEFAULT 30,
                        allow_user_totp_override BOOLEAN NOT NULL DEFAULT 1,
                        updated_at DATETIME NOT NULL,
                        PRIMARY KEY (id)
                    )
                SQL);
            }

            return;
        }

        if ($schema->hasTable('app_user')) {
            $userTable = $schema->getTable('app_user');
            if (!$userTable->hasColumn('totp_algorithm')) {
                $this->addSql("ALTER TABLE app_user ADD totp_algorithm VARCHAR(16) NOT NULL DEFAULT 'sha1'");
            }
            if (!$userTable->hasColumn('totp_digits')) {
                $this->addSql('ALTER TABLE app_user ADD totp_digits INT NOT NULL DEFAULT 6');
            }
            if (!$userTable->hasColumn('totp_period')) {
                $this->addSql('ALTER TABLE app_user ADD totp_period INT NOT NULL DEFAULT 30');
            }
        }

        if (!$schema->hasTable('system_security_settings')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE system_security_settings (
                    id VARCHAR(32) NOT NULL,
                    default_totp_algorithm VARCHAR(16) NOT NULL DEFAULT 'sha1',
                    default_totp_digits INT NOT NULL DEFAULT 6,
                    default_totp_period INT NOT NULL DEFAULT 30,
                    allow_user_totp_override TINYINT NOT NULL DEFAULT 1,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE system_security_settings');
        $this->addSql('ALTER TABLE app_user DROP totp_algorithm, DROP totp_digits, DROP totp_period');
    }
}
