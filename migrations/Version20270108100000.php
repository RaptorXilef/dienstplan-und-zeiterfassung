<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 29C (S3-11): Enforce unique permanent transfer per source_staff_id on staff_transfers.
 */
final class Version20270108100000 extends AbstractMigration
{
    private const string INDEX_NAME = 'uniq_staff_transfers_source_staff';

    public function getDescription(): string
    {
        return 'Phase 29C (S3-11): Add unique index uniq_staff_transfers_source_staff on staff_transfers(source_staff_id).';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('staff_transfers')) {
            return;
        }

        if ($schema->getTable('staff_transfers')->hasIndex(self::INDEX_NAME)) {
            return;
        }

        $this->addSql('CREATE UNIQUE INDEX '.self::INDEX_NAME.' ON staff_transfers (source_staff_id)');
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('staff_transfers')) {
            return;
        }

        if (!$schema->getTable('staff_transfers')->hasIndex(self::INDEX_NAME)) {
            return;
        }

        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('DROP INDEX '.self::INDEX_NAME);

            return;
        }

        $this->addSql('DROP INDEX '.self::INDEX_NAME.' ON staff_transfers');
    }
}
