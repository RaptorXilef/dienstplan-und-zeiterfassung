<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add custom_staff_catalogs_json column to facility table for facility-extensible qualifications and Kita additional roles.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('facility') || $schema->getTable('facility')->hasColumn('custom_staff_catalogs_json')) {
            return;
        }

        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('ALTER TABLE facility ADD COLUMN custom_staff_catalogs_json CLOB DEFAULT NULL');

            return;
        }

        $this->addSql('ALTER TABLE facility ADD custom_staff_catalogs_json JSON DEFAULT NULL AFTER keyword_color_groups');
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('facility') || !$schema->getTable('facility')->hasColumn('custom_staff_catalogs_json')) {
            return;
        }

        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('ALTER TABLE facility DROP COLUMN custom_staff_catalogs_json');

            return;
        }

        $this->addSql('ALTER TABLE facility DROP custom_staff_catalogs_json');
    }
}
