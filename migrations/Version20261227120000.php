<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 20-2: Create user_regional_facilities pivot table for ROLE_REGIONAL_LEAD 1..n facility scoping.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('user_regional_facilities')) {
            return;
        }

        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->addSql(
                'CREATE TABLE user_regional_facilities (user_id VARCHAR(36) NOT NULL, facility_id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, INDEX idx_user_regional_facilities_facility (facility_id), PRIMARY KEY (user_id, facility_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB',
            );

            return;
        }

        $this->addSql(
            'CREATE TABLE user_regional_facilities (user_id VARCHAR(36) NOT NULL, facility_id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (user_id, facility_id))',
        );
        $this->addSql('CREATE INDEX idx_user_regional_facilities_facility ON user_regional_facilities (facility_id)');
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('user_regional_facilities')) {
            $this->addSql('DROP TABLE user_regional_facilities');
        }
    }
}
