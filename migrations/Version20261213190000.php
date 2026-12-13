<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add nullable auto_scheduler_json column to facility_automation_configs for employee scheduling profiles and fairness policies.';
    }

    public function up(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('ALTER TABLE facility_automation_configs ADD COLUMN auto_scheduler_json CLOB DEFAULT NULL');

            return;
        }

        $this->addSql('ALTER TABLE facility_automation_configs ADD auto_scheduler_json JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('ALTER TABLE facility_automation_configs DROP COLUMN auto_scheduler_json');

            return;
        }

        $this->addSql('ALTER TABLE facility_automation_configs DROP auto_scheduler_json');
    }
}
