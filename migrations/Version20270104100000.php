<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270104100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 24C: Add rule_templates_json column to facility table for reusable facility rule templates.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('facility') || $schema->getTable('facility')->hasColumn('rule_templates_json')) {
            return;
        }

        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('ALTER TABLE facility ADD COLUMN rule_templates_json CLOB DEFAULT NULL');

            return;
        }

        $this->addSql('ALTER TABLE facility ADD rule_templates_json JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('facility') || !$schema->getTable('facility')->hasColumn('rule_templates_json')) {
            return;
        }

        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('ALTER TABLE facility DROP COLUMN rule_templates_json');

            return;
        }

        $this->addSql('ALTER TABLE facility DROP rule_templates_json');
    }
}
