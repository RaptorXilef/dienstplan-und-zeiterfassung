<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270106100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 28C-2 (H-05): add unique index uniq_ts_sig_month_revision on timesheet_signatures (facility_id, staff_id, year, month, revision).';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('timesheet_signatures') || $schema->getTable('timesheet_signatures')->hasIndex('uniq_ts_sig_month_revision')) {
            return;
        }

        $this->addSql('CREATE UNIQUE INDEX uniq_ts_sig_month_revision ON timesheet_signatures (facility_id, staff_id, year, month, revision)');
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('timesheet_signatures') || !$schema->getTable('timesheet_signatures')->hasIndex('uniq_ts_sig_month_revision')) {
            return;
        }

        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('DROP INDEX uniq_ts_sig_month_revision');
        } else {
            $this->addSql('DROP INDEX uniq_ts_sig_month_revision ON timesheet_signatures');
        }
    }
}
