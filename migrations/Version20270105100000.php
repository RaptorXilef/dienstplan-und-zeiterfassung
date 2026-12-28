<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270105100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 26B: add facility.employees_can_view_live_presence opt-in flag (default false).';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('facility') || $schema->getTable('facility')->hasColumn('employees_can_view_live_presence')) {
            return;
        }

        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('ALTER TABLE facility ADD COLUMN employees_can_view_live_presence BOOLEAN DEFAULT 0 NOT NULL');
        } else {
            $this->addSql('ALTER TABLE facility ADD employees_can_view_live_presence TINYINT(1) DEFAULT 0 NOT NULL AFTER employees_can_view_team_schedule');
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('facility') || !$schema->getTable('facility')->hasColumn('employees_can_view_live_presence')) {
            return;
        }

        $this->addSql('ALTER TABLE facility DROP COLUMN employees_can_view_live_presence');
    }
}
