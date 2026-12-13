<?php

declare(strict_types=1);

namespace DoctrineMigrations;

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
        $this->addSql("ALTER TABLE app_user ADD totp_algorithm VARCHAR(16) NOT NULL DEFAULT 'sha1', ADD totp_digits INT NOT NULL DEFAULT 6, ADD totp_period INT NOT NULL DEFAULT 30");

        $this->addSql(<<<'SQL'
            CREATE TABLE system_security_settings (
                id VARCHAR(32) NOT NULL,
                default_totp_algorithm VARCHAR(16) NOT NULL DEFAULT 'sha1',
                default_totp_digits INT NOT NULL DEFAULT 6,
                default_totp_period INT NOT NULL DEFAULT 30,
                allow_user_totp_override TINYINT NOT NULL DEFAULT 1,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE system_security_settings');
        $this->addSql('ALTER TABLE app_user DROP totp_algorithm, DROP totp_digits, DROP totp_period');
    }
}
