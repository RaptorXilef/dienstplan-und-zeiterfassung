<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Milestone 10C: add carrier/facility kiosk settings, user kiosk PIN and avatar columns, and kiosk_device_enrollments table.';
    }

    public function up(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('carriers') && !$schema->getTable('carriers')->hasColumn('kiosk_pin_retention_days')) {
            if ($isSqlite) {
                $this->addSql('ALTER TABLE carriers ADD COLUMN kiosk_pin_retention_days INTEGER DEFAULT 30');
            } else {
                $this->addSql('ALTER TABLE carriers ADD kiosk_pin_retention_days INT DEFAULT 30 AFTER login_domain_suffix');
            }
        }

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');
            if (!$facilityTable->hasColumn('kiosk_card_sort_order')) {
                if ($isSqlite) {
                    $this->addSql("ALTER TABLE facility ADD COLUMN kiosk_card_sort_order VARCHAR(20) DEFAULT 'alphabetical' NOT NULL");
                } else {
                    $this->addSql("ALTER TABLE facility ADD kiosk_card_sort_order VARCHAR(20) DEFAULT 'alphabetical' NOT NULL AFTER employees_can_view_team_schedule");
                }
            }

            if (!$facilityTable->hasColumn('kiosk_pin_retention_days')) {
                if ($isSqlite) {
                    $this->addSql('ALTER TABLE facility ADD COLUMN kiosk_pin_retention_days INTEGER DEFAULT 30');
                } else {
                    $this->addSql('ALTER TABLE facility ADD kiosk_pin_retention_days INT DEFAULT 30 AFTER kiosk_card_sort_order');
                }
            }
        }

        if ($schema->hasTable('app_user')) {
            $userTable = $schema->getTable('app_user');
            if (!$userTable->hasColumn('kiosk_pin_hash')) {
                if ($isSqlite) {
                    $this->addSql('ALTER TABLE app_user ADD COLUMN kiosk_pin_hash VARCHAR(255) DEFAULT NULL');
                } else {
                    $this->addSql('ALTER TABLE app_user ADD kiosk_pin_hash VARCHAR(255) DEFAULT NULL AFTER recovery_code_hashes');
                }
            }

            if (!$userTable->hasColumn('kiosk_pin_updated_at')) {
                if ($isSqlite) {
                    $this->addSql('ALTER TABLE app_user ADD COLUMN kiosk_pin_updated_at DATETIME DEFAULT NULL');
                } else {
                    $this->addSql('ALTER TABLE app_user ADD kiosk_pin_updated_at DATETIME DEFAULT NULL AFTER kiosk_pin_hash');
                }
            }

            if (!$userTable->hasColumn('avatar_filename')) {
                if ($isSqlite) {
                    $this->addSql('ALTER TABLE app_user ADD COLUMN avatar_filename VARCHAR(120) DEFAULT NULL');
                } else {
                    $this->addSql('ALTER TABLE app_user ADD avatar_filename VARCHAR(120) DEFAULT NULL AFTER kiosk_pin_updated_at');
                }
            }
        }

        if (!$schema->hasTable('kiosk_device_enrollments')) {
            if ($isSqlite) {
                $this->addSql(
                    'CREATE TABLE kiosk_device_enrollments (id VARCHAR(36) NOT NULL, device_token_hash CHAR(64) NOT NULL, facility_id CHAR(36) NOT NULL, user_id CHAR(36) NOT NULL, created_at DATETIME NOT NULL, last_used_at DATETIME DEFAULT NULL, expires_at DATETIME DEFAULT NULL, PRIMARY KEY (id))'
                );
                $this->addSql('CREATE UNIQUE INDEX uniq_kiosk_device_facility_user ON kiosk_device_enrollments (device_token_hash, facility_id, user_id)');
                $this->addSql('CREATE INDEX idx_kiosk_device_facility ON kiosk_device_enrollments (device_token_hash, facility_id)');
                $this->addSql('CREATE INDEX idx_kiosk_device_user ON kiosk_device_enrollments (user_id)');
            } else {
                $this->addSql(
                    'CREATE TABLE kiosk_device_enrollments (id VARCHAR(36) NOT NULL, device_token_hash CHAR(64) NOT NULL, facility_id CHAR(36) NOT NULL, user_id CHAR(36) NOT NULL, created_at DATETIME NOT NULL, last_used_at DATETIME DEFAULT NULL, expires_at DATETIME DEFAULT NULL, UNIQUE INDEX uniq_kiosk_device_facility_user (device_token_hash, facility_id, user_id), INDEX idx_kiosk_device_facility (device_token_hash, facility_id), INDEX idx_kiosk_device_user (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
                );
            }
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('kiosk_device_enrollments')) {
            $this->addSql('DROP TABLE kiosk_device_enrollments');
        }

        if ($schema->hasTable('app_user')) {
            $userTable = $schema->getTable('app_user');
            if ($userTable->hasColumn('avatar_filename')) {
                $this->addSql('ALTER TABLE app_user DROP COLUMN avatar_filename');
            }
            if ($userTable->hasColumn('kiosk_pin_updated_at')) {
                $this->addSql('ALTER TABLE app_user DROP COLUMN kiosk_pin_updated_at');
            }
            if ($userTable->hasColumn('kiosk_pin_hash')) {
                $this->addSql('ALTER TABLE app_user DROP COLUMN kiosk_pin_hash');
            }
        }

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');
            if ($facilityTable->hasColumn('kiosk_pin_retention_days')) {
                $this->addSql('ALTER TABLE facility DROP COLUMN kiosk_pin_retention_days');
            }
            if ($facilityTable->hasColumn('kiosk_card_sort_order')) {
                $this->addSql('ALTER TABLE facility DROP COLUMN kiosk_card_sort_order');
            }
        }

        if ($schema->hasTable('carriers') && $schema->getTable('carriers')->hasColumn('kiosk_pin_retention_days')) {
            $this->addSql('ALTER TABLE carriers DROP COLUMN kiosk_pin_retention_days');
        }
    }
}
