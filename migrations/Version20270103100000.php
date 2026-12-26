<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270103100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 24B-1: Add shift_time_templates_json column to facility table for facility-wide shift time templates.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('facility') || $schema->getTable('facility')->hasColumn('shift_time_templates_json')) {
            return;
        }

        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('ALTER TABLE facility ADD COLUMN shift_time_templates_json CLOB DEFAULT NULL');

            return;
        }

        $this->addSql('ALTER TABLE facility ADD shift_time_templates_json JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('facility') || !$schema->getTable('facility')->hasColumn('shift_time_templates_json')) {
            return;
        }

        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('ALTER TABLE facility DROP COLUMN shift_time_templates_json');

            return;
        }

        $this->addSql('ALTER TABLE facility DROP shift_time_templates_json');
    }
}
