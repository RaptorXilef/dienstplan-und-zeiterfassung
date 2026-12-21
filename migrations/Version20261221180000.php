<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 16B: Add user work-location preference columns to app_user
 * and create remote_work_requests table (with encrypted reason/decision_reason CLOB/LONGTEXT).
 */
final class Version20261221180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 16B: Add app_user work-location preferences and remote_work_requests table';
    }

    public function up(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('app_user')) {
            $userTable = $schema->getTable('app_user');
            if (!$userTable->hasColumn('preferred_work_location')) {
                if ($isSqlite) {
                    $this->addSql('ALTER TABLE app_user ADD COLUMN preferred_work_location VARCHAR(16) DEFAULT NULL');
                } else {
                    $this->addSql('ALTER TABLE app_user ADD preferred_work_location VARCHAR(16) DEFAULT NULL');
                }
            }
            if (!$userTable->hasColumn('kiosk_allow_remote_toggle')) {
                if ($isSqlite) {
                    $this->addSql('ALTER TABLE app_user ADD COLUMN kiosk_allow_remote_toggle BOOLEAN DEFAULT 0 NOT NULL');
                } else {
                    $this->addSql('ALTER TABLE app_user ADD kiosk_allow_remote_toggle TINYINT(1) DEFAULT 0 NOT NULL');
                }
            }
        }

        if (!$schema->hasTable('remote_work_requests')) {
            if ($isSqlite) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE remote_work_requests (
                        id VARCHAR(36) NOT NULL,
                        facility_id VARCHAR(36) NOT NULL,
                        staff_id VARCHAR(36) NOT NULL,
                        requested_by_user_id VARCHAR(36) NOT NULL,
                        status VARCHAR(24) NOT NULL,
                        reason CLOB DEFAULT NULL,
                        decided_by_user_id VARCHAR(36) DEFAULT NULL,
                        decided_by_display_name VARCHAR(160) DEFAULT NULL,
                        decision_reason CLOB DEFAULT NULL,
                        decided_at DATETIME DEFAULT NULL,
                        created_at DATETIME NOT NULL,
                        PRIMARY KEY (id)
                    )
                SQL);
                $this->addSql('CREATE INDEX idx_remote_work_req_facility_status ON remote_work_requests (facility_id, status)');
                $this->addSql('CREATE INDEX idx_remote_work_req_facility_staff ON remote_work_requests (facility_id, staff_id)');
            } else {
                $this->addSql(<<<'SQL'
                    CREATE TABLE remote_work_requests (
                        id VARCHAR(36) NOT NULL,
                        facility_id VARCHAR(36) NOT NULL,
                        staff_id VARCHAR(36) NOT NULL,
                        requested_by_user_id VARCHAR(36) NOT NULL,
                        status VARCHAR(24) NOT NULL,
                        reason LONGTEXT DEFAULT NULL,
                        decided_by_user_id VARCHAR(36) DEFAULT NULL,
                        decided_by_display_name VARCHAR(160) DEFAULT NULL,
                        decision_reason LONGTEXT DEFAULT NULL,
                        decided_at DATETIME DEFAULT NULL,
                        created_at DATETIME NOT NULL,
                        INDEX idx_remote_work_req_facility_status (facility_id, status),
                        INDEX idx_remote_work_req_facility_staff (facility_id, staff_id),
                        PRIMARY KEY (id)
                    ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
                SQL);
            }
        }
    }

    public function down(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('remote_work_requests')) {
            $this->addSql('DROP TABLE remote_work_requests');
        }

        if ($schema->hasTable('app_user')) {
            $userTable = $schema->getTable('app_user');
            if ($userTable->hasColumn('kiosk_allow_remote_toggle')) {
                if ($isSqlite) {
                    $this->addSql('ALTER TABLE app_user DROP COLUMN kiosk_allow_remote_toggle');
                } else {
                    $this->addSql('ALTER TABLE app_user DROP kiosk_allow_remote_toggle');
                }
            }
            if ($userTable->hasColumn('preferred_work_location')) {
                if ($isSqlite) {
                    $this->addSql('ALTER TABLE app_user DROP COLUMN preferred_work_location');
                } else {
                    $this->addSql('ALTER TABLE app_user DROP preferred_work_location');
                }
            }
        }
    }
}
