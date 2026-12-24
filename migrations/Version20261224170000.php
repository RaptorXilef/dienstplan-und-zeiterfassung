<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 17C-3: Add explicit is_fictional_email and must_change_password flags to app_user.';
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($schema->hasTable('app_user')) {
            $userTable = $schema->getTable('app_user');
            $addedFictionalColumn = false;

            if (!$userTable->hasColumn('is_fictional_email')) {
                $addedFictionalColumn = true;
                if ($platform instanceof AbstractMySQLPlatform) {
                    $this->addSql('ALTER TABLE app_user ADD is_fictional_email TINYINT(1) DEFAULT 0 NOT NULL');
                } elseif ($platform instanceof SQLitePlatform) {
                    $this->addSql('ALTER TABLE app_user ADD COLUMN is_fictional_email BOOLEAN DEFAULT 0 NOT NULL');
                } else {
                    $this->addSql('ALTER TABLE app_user ADD is_fictional_email TINYINT(1) DEFAULT 0 NOT NULL');
                }
            }

            if (!$userTable->hasColumn('must_change_password')) {
                if ($platform instanceof AbstractMySQLPlatform) {
                    $this->addSql('ALTER TABLE app_user ADD must_change_password TINYINT(1) DEFAULT 0 NOT NULL');
                } elseif ($platform instanceof SQLitePlatform) {
                    $this->addSql('ALTER TABLE app_user ADD COLUMN must_change_password BOOLEAN DEFAULT 0 NOT NULL');
                } else {
                    $this->addSql('ALTER TABLE app_user ADD must_change_password TINYINT(1) DEFAULT 0 NOT NULL');
                }
            }

            if ($addedFictionalColumn) {
                $this->addSql("UPDATE app_user SET is_fictional_email = 1 WHERE anonymized_at IS NOT NULL OR LOWER(email) LIKE '%.local' OR LOWER(email) LIKE '%.invalid'");
            }
        }
    }

    public function down(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($schema->hasTable('app_user')) {
            $userTable = $schema->getTable('app_user');

            foreach (['must_change_password', 'is_fictional_email'] as $column) {
                if (!$userTable->hasColumn($column)) {
                    continue;
                }

                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? sprintf('ALTER TABLE app_user DROP %s', $column)
                    : sprintf('ALTER TABLE app_user DROP COLUMN %s', $column));
            }
        }
    }
}
