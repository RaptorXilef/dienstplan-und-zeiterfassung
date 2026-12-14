<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214020000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add extended staff master data columns (short_name, birth_date, entry_date, exit_date, counts_as_qualified_specialist, additional_leave_days, extended_profile_json) to staff_members.';
    }

    public function up(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('ALTER TABLE staff_members ADD COLUMN short_name VARCHAR(32) DEFAULT NULL');
            $this->addSql('ALTER TABLE staff_members ADD COLUMN birth_date DATE DEFAULT NULL');
            $this->addSql('ALTER TABLE staff_members ADD COLUMN entry_date DATE DEFAULT NULL');
            $this->addSql('ALTER TABLE staff_members ADD COLUMN exit_date DATE DEFAULT NULL');
            $this->addSql('ALTER TABLE staff_members ADD COLUMN counts_as_qualified_specialist BOOLEAN DEFAULT NULL');
            $this->addSql('ALTER TABLE staff_members ADD COLUMN additional_leave_days DOUBLE PRECISION NOT NULL DEFAULT 0');
            $this->addSql('ALTER TABLE staff_members ADD COLUMN extended_profile_json CLOB DEFAULT NULL');

            return;
        }

        $this->addSql(<<<'SQL'
            ALTER TABLE staff_members
                ADD short_name VARCHAR(32) DEFAULT NULL,
                ADD birth_date DATE DEFAULT NULL,
                ADD entry_date DATE DEFAULT NULL,
                ADD exit_date DATE DEFAULT NULL,
                ADD counts_as_qualified_specialist TINYINT(1) DEFAULT NULL,
                ADD additional_leave_days DOUBLE PRECISION NOT NULL DEFAULT 0,
                ADD extended_profile_json JSON DEFAULT NULL
        SQL);
    }

    public function down(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('ALTER TABLE staff_members DROP COLUMN extended_profile_json');
            $this->addSql('ALTER TABLE staff_members DROP COLUMN additional_leave_days');
            $this->addSql('ALTER TABLE staff_members DROP COLUMN counts_as_qualified_specialist');
            $this->addSql('ALTER TABLE staff_members DROP COLUMN exit_date');
            $this->addSql('ALTER TABLE staff_members DROP COLUMN entry_date');
            $this->addSql('ALTER TABLE staff_members DROP COLUMN birth_date');
            $this->addSql('ALTER TABLE staff_members DROP COLUMN short_name');

            return;
        }

        $this->addSql(<<<'SQL'
            ALTER TABLE staff_members
                DROP extended_profile_json,
                DROP additional_leave_days,
                DROP counts_as_qualified_specialist,
                DROP exit_date,
                DROP entry_date,
                DROP birth_date,
                DROP short_name
        SQL);
    }
}
