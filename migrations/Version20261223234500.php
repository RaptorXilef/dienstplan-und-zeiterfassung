<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223234500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 17A: Add global idle timeout bounds/defaults to system_security_settings, per-user idle timeout preferences to app_user, and optional kiosk idle timeout override to facility.';
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($schema->hasTable('system_security_settings')) {
            $settingsTable = $schema->getTable('system_security_settings');
            $settingsColumns = [
                'idle_timeout_min_seconds' => 30,
                'idle_timeout_max_seconds' => 1800,
                'idle_timeout_default_seconds' => 900,
                'kiosk_idle_timeout_default_seconds' => 60,
                'idle_warning_default_seconds' => 30,
            ];

            foreach ($settingsColumns as $column => $defaultValue) {
                if ($settingsTable->hasColumn($column)) {
                    continue;
                }

                if ($platform instanceof AbstractMySQLPlatform) {
                    $this->addSql(sprintf('ALTER TABLE system_security_settings ADD %s INT DEFAULT %d NOT NULL', $column, $defaultValue));
                } elseif ($platform instanceof SQLitePlatform) {
                    $this->addSql(sprintf('ALTER TABLE system_security_settings ADD COLUMN %s INTEGER DEFAULT %d NOT NULL', $column, $defaultValue));
                } else {
                    $this->addSql(sprintf('ALTER TABLE system_security_settings ADD %s INT DEFAULT %d NOT NULL', $column, $defaultValue));
                }
            }
        }

        if ($schema->hasTable('app_user')) {
            $userTable = $schema->getTable('app_user');
            foreach (['idle_timeout_seconds', 'idle_warning_seconds'] as $column) {
                if ($userTable->hasColumn($column)) {
                    continue;
                }

                if ($platform instanceof AbstractMySQLPlatform) {
                    $this->addSql(sprintf('ALTER TABLE app_user ADD %s INT DEFAULT NULL', $column));
                } elseif ($platform instanceof SQLitePlatform) {
                    $this->addSql(sprintf('ALTER TABLE app_user ADD COLUMN %s INTEGER DEFAULT NULL', $column));
                } else {
                    $this->addSql(sprintf('ALTER TABLE app_user ADD %s INT DEFAULT NULL', $column));
                }
            }
        }

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');
            if (!$facilityTable->hasColumn('kiosk_idle_timeout_seconds_override')) {
                if ($platform instanceof AbstractMySQLPlatform) {
                    $this->addSql('ALTER TABLE facility ADD kiosk_idle_timeout_seconds_override INT DEFAULT NULL');
                } elseif ($platform instanceof SQLitePlatform) {
                    $this->addSql('ALTER TABLE facility ADD COLUMN kiosk_idle_timeout_seconds_override INTEGER DEFAULT NULL');
                } else {
                    $this->addSql('ALTER TABLE facility ADD kiosk_idle_timeout_seconds_override INT DEFAULT NULL');
                }
            }
        }
    }

    public function down(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');
            if ($facilityTable->hasColumn('kiosk_idle_timeout_seconds_override')) {
                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? 'ALTER TABLE facility DROP kiosk_idle_timeout_seconds_override'
                    : 'ALTER TABLE facility DROP COLUMN kiosk_idle_timeout_seconds_override');
            }
        }

        if ($schema->hasTable('app_user')) {
            $userTable = $schema->getTable('app_user');
            foreach (['idle_warning_seconds', 'idle_timeout_seconds'] as $column) {
                if (!$userTable->hasColumn($column)) {
                    continue;
                }

                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? sprintf('ALTER TABLE app_user DROP %s', $column)
                    : sprintf('ALTER TABLE app_user DROP COLUMN %s', $column));
            }
        }

        if ($schema->hasTable('system_security_settings')) {
            $settingsTable = $schema->getTable('system_security_settings');
            foreach ([
                'idle_warning_default_seconds',
                'kiosk_idle_timeout_default_seconds',
                'idle_timeout_default_seconds',
                'idle_timeout_max_seconds',
                'idle_timeout_min_seconds',
            ] as $column) {
                if (!$settingsTable->hasColumn($column)) {
                    continue;
                }

                $this->addSql($platform instanceof AbstractMySQLPlatform
                    ? sprintf('ALTER TABLE system_security_settings DROP %s', $column)
                    : sprintf('ALTER TABLE system_security_settings DROP COLUMN %s', $column));
            }
        }
    }
}
