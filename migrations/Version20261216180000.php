<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Go-Live Hardening: add legal_settings table for Impressum and Datenschutzerklaerung.';
    }

    public function up(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if (!$schema->hasTable('legal_settings')) {
            if ($isSqlite) {
                $this->addSql(
                    'CREATE TABLE legal_settings (id VARCHAR(32) NOT NULL, organization_name VARCHAR(200) DEFAULT \'\' NOT NULL, street_address VARCHAR(200) DEFAULT \'\' NOT NULL, postal_code_city VARCHAR(200) DEFAULT \'\' NOT NULL, country VARCHAR(100) DEFAULT \'Deutschland\' NOT NULL, authorized_representative VARCHAR(200) DEFAULT \'\' NOT NULL, contact_email VARCHAR(254) DEFAULT \'\' NOT NULL, contact_phone VARCHAR(60) DEFAULT \'\' NOT NULL, registry_info CLOB DEFAULT NULL, data_protection_officer_contact CLOB DEFAULT NULL, hosting_provider_name VARCHAR(200) DEFAULT \'[Hosting-Anbieter eintragen]\' NOT NULL, hosting_provider_details CLOB NOT NULL, retention_work_time_note CLOB NOT NULL, additional_impressum_note CLOB DEFAULT NULL, additional_privacy_note CLOB DEFAULT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id))'
                );
            } else {
                $this->addSql(
                    'CREATE TABLE legal_settings (id VARCHAR(32) NOT NULL, organization_name VARCHAR(200) DEFAULT \'\' NOT NULL, street_address VARCHAR(200) DEFAULT \'\' NOT NULL, postal_code_city VARCHAR(200) DEFAULT \'\' NOT NULL, country VARCHAR(100) DEFAULT \'Deutschland\' NOT NULL, authorized_representative VARCHAR(200) DEFAULT \'\' NOT NULL, contact_email VARCHAR(254) DEFAULT \'\' NOT NULL, contact_phone VARCHAR(60) DEFAULT \'\' NOT NULL, registry_info LONGTEXT DEFAULT NULL, data_protection_officer_contact LONGTEXT DEFAULT NULL, hosting_provider_name VARCHAR(200) DEFAULT \'[Hosting-Anbieter eintragen]\' NOT NULL, hosting_provider_details LONGTEXT NOT NULL, retention_work_time_note LONGTEXT NOT NULL, additional_impressum_note LONGTEXT DEFAULT NULL, additional_privacy_note LONGTEXT DEFAULT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
                );
            }
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('legal_settings')) {
            $this->addSql('DROP TABLE legal_settings');
        }
    }
}
