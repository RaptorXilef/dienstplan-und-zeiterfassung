<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Milestone 10C.2: add optional unique kiosk_code column to facility table.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('facility')) {
            return;
        }

        $table = $schema->getTable('facility');
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if (!$table->hasColumn('kiosk_code')) {
            if ($isSqlite) {
                $this->addSql('ALTER TABLE facility ADD COLUMN kiosk_code VARCHAR(40) DEFAULT NULL');
            } else {
                $this->addSql('ALTER TABLE facility ADD kiosk_code VARCHAR(40) DEFAULT NULL');
            }
        }

        if (!$table->hasIndex('uniq_facility_kiosk_code')) {
            $this->addSql('CREATE UNIQUE INDEX uniq_facility_kiosk_code ON facility (kiosk_code)');
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('facility')) {
            return;
        }

        $table = $schema->getTable('facility');
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($table->hasIndex('uniq_facility_kiosk_code')) {
            if ($isSqlite) {
                $this->addSql('DROP INDEX uniq_facility_kiosk_code');
            } else {
                $this->addSql('DROP INDEX uniq_facility_kiosk_code ON facility');
            }
        }

        if ($table->hasColumn('kiosk_code')) {
            $this->addSql('ALTER TABLE facility DROP COLUMN kiosk_code');
        }
    }
}
